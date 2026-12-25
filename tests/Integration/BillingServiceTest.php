<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Database;
use App\Core\Exceptions\HttpException;
use App\Core\Support\Uuid;
use App\Services\AuthService;
use App\Services\EntitlementService;
use App\Services\Payments\BillingService;
use App\Services\Payments\MpesaGateway;
use App\Services\WorkspaceService;
use PHPUnit\Framework\TestCase;

final class BillingServiceTest extends TestCase
{
    private Database $db;
    private array $user;
    private int $ws;

    protected function setUp(): void
    {
        $this->db = app(Database::class);
        $this->assertStringEndsWith('_test', (string) config('database.database'));
        $this->user = app(AuthService::class)->register('Billing Tester', 'bill-' . bin2hex(random_bytes(4)) . '@example.test', 'correct-horse-battery');
        $this->ws = (int) app(WorkspaceService::class)->current($this->user)['id'];
    }

    protected function tearDown(): void
    {
        $this->db->query('DELETE FROM workspaces WHERE owner_id = ?', [$this->user['id']]);
        $this->db->query('DELETE FROM users WHERE id = ?', [$this->user['id']]);
    }

    private function mpesaPayment(string $plan, float $amount, string $cycle = 'monthly'): array
    {
        $ref = 'ws_CO_TEST_' . bin2hex(random_bytes(6));
        $this->db->insert('payments', [
            'uuid' => Uuid::v7(), 'workspace_id' => $this->ws, 'user_id' => $this->user['id'],
            'plan_id' => (int) $this->db->fetchValue('SELECT id FROM subscription_plans WHERE slug = ?', [$plan]),
            'provider' => 'mpesa', 'checkout_reference' => $ref, 'amount' => $amount, 'currency' => 'KES', 'status' => 'pending',
            'billing_cycle' => $cycle, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return (array) $this->db->fetch('SELECT * FROM payments WHERE checkout_reference = ?', [$ref]);
    }

    private function stk(string $ref, int $code, float $amount = 0, string $receipt = 'QAB12CD34E'): array
    {
        $cb = ['MerchantRequestID' => 'm1', 'CheckoutRequestID' => $ref, 'ResultCode' => $code, 'ResultDesc' => $code ? 'Request cancelled by user' : 'OK'];
        if ($code === 0) {
            $cb['CallbackMetadata'] = ['Item' => [['Name' => 'Amount', 'Value' => $amount], ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt], ['Name' => 'PhoneNumber', 'Value' => 254712345678]]];
        }
        return ['Body' => ['stkCallback' => $cb]];
    }

    private function planSlug(): string
    {
        app(EntitlementService::class)->forget($this->ws);
        return (string) app(EntitlementService::class)->plan($this->ws)['slug'];
    }

    public function testPhoneNormalisation(): void
    {
        $this->assertSame('254712345678', MpesaGateway::normalizePhone('0712 345 678'));
        $this->assertSame('254112345678', MpesaGateway::normalizePhone('+254 112 345678'));
        $this->assertSame('254712345678', MpesaGateway::normalizePhone('712345678'));
        $this->assertNull(MpesaGateway::normalizePhone('0812345678'));
        $this->assertNull(MpesaGateway::normalizePhone('12345'));
    }

    public function testSuccessfulCallbackActivatesPlanOnceOnly(): void
    {
        $p = $this->mpesaPayment('creator', 999);
        $billing = app(BillingService::class);
        $this->assertSame('completed', $billing->handleCallback('mpesa', $this->stk($p['checkout_reference'], 0, 999), '127.0.0.1'));
        $this->assertSame('creator', $this->planSlug());
        $row = $this->db->fetch('SELECT status, provider_reference, subscription_id FROM payments WHERE id = ?', [$p['id']]);
        $this->assertSame(['completed', 'QAB12CD34E'], [$row['status'], $row['provider_reference']]);
        $end = $this->db->fetchValue('SELECT current_period_end FROM subscriptions WHERE id = ?', [$row['subscription_id']]);
        // A duplicate callback must not extend the subscription again.
        $billing->handleCallback('mpesa', $this->stk($p['checkout_reference'], 0, 999), '127.0.0.1');
        $this->assertSame($end, $this->db->fetchValue('SELECT current_period_end FROM subscriptions WHERE id = ?', [$row['subscription_id']]));
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM subscriptions WHERE workspace_id = ? AND status = 'active'", [$this->ws]));
        $this->assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM payment_events WHERE payment_id = ?', [$p['id']]));
    }

    public function testRenewalExtendsFromPeriodEnd(): void
    {
        $billing = app(BillingService::class);
        $a = $this->mpesaPayment('creator', 999);
        $billing->complete((int) $a['id'], 'R1', 999);
        $sub = $billing->currentSubscription($this->ws);
        $b = $this->mpesaPayment('creator', 999);
        $billing->complete((int) $b['id'], 'R2', 999);
        $after = $billing->currentSubscription($this->ws);
        $this->assertSame($sub['id'], $after['id']);
        $this->assertSame(gmdate('Y-m-d', strtotime('+1 month', strtotime($sub['current_period_end'] . ' UTC'))), substr($after['current_period_end'], 0, 10));
    }

    public function testCancelledAndUnderpaidCallbacksDoNotUpgrade(): void
    {
        $billing = app(BillingService::class);
        $a = $this->mpesaPayment('business', 2999);
        $this->assertSame('cancelled', $billing->handleCallback('mpesa', $this->stk($a['checkout_reference'], 1032), '127.0.0.1'));
        $b = $this->mpesaPayment('business', 2999);
        $billing->handleCallback('mpesa', $this->stk($b['checkout_reference'], 0, 10), '127.0.0.1');
        $this->assertSame('failed', $this->db->fetchValue('SELECT status FROM payments WHERE id = ?', [$b['id']]));
        $this->assertSame('free', $this->planSlug());
        $this->assertSame('unknown_payment', $billing->handleCallback('mpesa', $this->stk('ws_CO_nope', 0, 1), '127.0.0.1'));
    }

    public function testManualCheckoutAndCancelLifecycle(): void
    {
        $billing = app(BillingService::class);
        $res = $billing->checkout($this->user, $this->ws, 'creator', 'yearly', 'manual', null);
        $this->assertSame('pending', $res['payment']['status']);
        $this->assertSame(9990.0, $res['payment']['amount']);
        $billing->confirmManually($this->user, $res['payment']['uuid'], 'BANK-001');
        $this->assertSame('creator', $this->planSlug());
        $billing->cancel($this->user, $this->ws);
        $this->db->query('UPDATE subscriptions SET current_period_end = ? WHERE workspace_id = ? AND status = ?', [gmdate('Y-m-d H:i:s', time() - 60), $this->ws, 'active']);
        $billing->runLifecycle();
        $this->assertSame('free', $this->planSlug());
    }

    public function testOnlyWorkspaceAdminsCanCheckout(): void
    {
        $other = app(AuthService::class)->register('Viewer', 'view-' . bin2hex(random_bytes(4)) . '@example.test', 'correct-horse-battery');
        $this->db->insert('workspace_members', ['workspace_id' => $this->ws, 'user_id' => $other['id'], 'role' => 'editor', 'joined_at' => now()]);
        try {
            app(BillingService::class)->checkout($other, $this->ws, 'creator', 'monthly', 'manual', null);
            $this->fail('expected 403');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->status());
        } finally {
            $this->db->query('DELETE FROM workspaces WHERE owner_id = ?', [$other['id']]);
            $this->db->query('DELETE FROM users WHERE id = ?', [$other['id']]);
        }
    }
}
