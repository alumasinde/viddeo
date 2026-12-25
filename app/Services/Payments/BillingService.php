<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Core\Database\Database;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Uuid;
use App\Services\AuditLogger;
use App\Services\AuthorizationService;
use App\Services\EntitlementService;
use App\Services\NotificationService;
use App\Services\SettingsService;

/**
 * Plans, checkout, payment confirmation and the subscription lifecycle. Prices, limits and
 * enabled providers are data (subscription_plans, plan_features, system_settings).
 */
final class BillingService
{
    public function __construct(
        private Database $db,
        private AuthorizationService $authz,
        private EntitlementService $entitlements,
        private GatewayRegistry $gateways,
        private SettingsService $settings,
        private NotificationService $notifications,
        private AuditLogger $audit,
    ) {
    }

    /** Public, active plans with their resolved feature values. */
    public function plans(): array
    {
        $plans = $this->db->fetchAll('SELECT * FROM subscription_plans WHERE is_active = 1 AND is_public = 1 ORDER BY sort_order, id');
        $features = $this->db->fetchAll('SELECT `key`, name, value_type, unit, group_name, default_value FROM features ORDER BY sort_order');
        foreach ($plans as &$p) {
            $values = [];
            foreach ($this->db->fetchAll('SELECT feature_key, value FROM plan_features WHERE plan_id = ?', [$p['id']]) as $row) {
                $values[$row['feature_key']] = json_decode((string) $row['value'], true);
            }
            $p['features'] = [];
            foreach ($features as $f) {
                $p['features'][$f['key']] = $values[$f['key']] ?? json_decode((string) $f['default_value'], true);
            }
            $p['highlights'] = json_decode((string) ($p['highlights'] ?? ''), true) ?: [];
        }
        return $plans;
    }

    public function featureCatalog(): array
    {
        return $this->db->fetchAll('SELECT `key`, name, value_type, unit, group_name FROM features ORDER BY sort_order');
    }

    public function currentSubscription(int $workspaceId): ?array
    {
        return $this->db->fetch(
            "SELECT s.*, sp.slug AS plan_slug, sp.name AS plan_name, sp.price_monthly, sp.price_yearly, sp.currency
               FROM subscriptions s JOIN subscription_plans sp ON sp.id = s.plan_id
              WHERE s.workspace_id = ? AND s.status IN ('active','trialing','past_due') ORDER BY s.id DESC LIMIT 1",
            [$workspaceId]
        );
    }

    /** Current usage against the plan's limits, for the billing page. */
    public function usage(int $workspaceId): array
    {
        $e = $this->entitlements;
        $storage = (int) $this->db->fetchValue('SELECT storage_used_bytes FROM workspaces WHERE id = ?', [$workspaceId]);
        return [
            ['label' => 'Projects', 'used' => (int) $this->db->fetchValue("SELECT COUNT(*) FROM projects WHERE workspace_id = ? AND status <> 'trashed'", [$workspaceId]), 'limit' => (int) $e->value($workspaceId, 'projects.max', 0), 'unit' => ''],
            ['label' => 'Storage', 'used' => round($storage / 1048576), 'limit' => (int) $e->value($workspaceId, 'storage.max_mb', 0), 'unit' => 'MB'],
            ['label' => 'Exports this month', 'used' => $e->usedThisPeriod($workspaceId, 'exports'), 'limit' => (int) $e->value($workspaceId, 'exports.monthly', 0), 'unit' => ''],
            ['label' => 'AI requests this month', 'used' => $e->usedThisPeriod($workspaceId, 'ai.requests'), 'limit' => (int) $e->value($workspaceId, 'ai.monthly_requests', 0), 'unit' => ''],
            ['label' => 'Team members', 'used' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM workspace_members WHERE workspace_id = ?', [$workspaceId]), 'limit' => (int) $e->value($workspaceId, 'team.max_members', 1), 'unit' => ''],
        ];
    }

    public function payments(int $workspaceId, int $limit = 50): array
    {
        return $this->db->fetchAll(
            'SELECT p.uuid, p.provider, p.provider_reference, p.checkout_reference, p.amount, p.currency, p.status, p.billing_cycle,
                    p.failure_reason, p.paid_at, p.created_at, sp.name AS plan_name
               FROM payments p LEFT JOIN subscription_plans sp ON sp.id = p.plan_id
              WHERE p.workspace_id = ? ORDER BY p.id DESC LIMIT ' . max(1, min(200, $limit)),
            [$workspaceId]
        );
    }

    /** Starts paying for a plan. Only workspace owners/admins can change billing. */
    public function checkout(array $user, int $workspaceId, string $planSlug, string $cycle, string $provider, ?string $phone): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'admin');
        $plan = $this->db->fetch('SELECT * FROM subscription_plans WHERE slug = ? AND is_active = 1', [$planSlug]);
        if ($plan === null) {
            throw new NotFoundException('That plan is not available.');
        }
        if (!in_array($cycle, ['monthly', 'yearly'], true)) {
            throw new ValidationException(['billing_cycle' => ['Choose monthly or yearly billing.']]);
        }
        $amount = (float) ($cycle === 'yearly' ? $plan['price_yearly'] : $plan['price_monthly']);
        if ($amount <= 0) {
            throw new ValidationException(['plan' => ['This plan is free; cancel your current plan to move to it.']]);
        }
        $gateway = $this->gateways->get($provider);
        $recent = $this->db->fetch(
            "SELECT * FROM payments WHERE workspace_id = ? AND plan_id = ? AND provider = ? AND status = 'pending' AND created_at > ? ORDER BY id DESC LIMIT 1",
            [$workspaceId, $plan['id'], $provider, gmdate('Y-m-d H:i:s', time() - 60)]
        );
        if ($recent !== null && $provider === 'mpesa') {
            throw new ValidationException(['payment' => ['A payment request was just sent. Wait a minute before trying again.']]);
        }
        $now = now();
        $id = $this->db->insert('payments', [
            'uuid' => Uuid::v7(), 'workspace_id' => $workspaceId, 'user_id' => (int) $user['id'], 'plan_id' => (int) $plan['id'],
            'provider' => $gateway->slug(), 'amount' => $amount, 'currency' => $plan['currency'], 'status' => 'pending',
            'billing_cycle' => $cycle, 'phone' => $phone !== null ? MpesaGateway::normalizePhone($phone) : null,
            'metadata' => ['plan' => $plan['slug']], 'created_at' => $now, 'updated_at' => $now,
        ]);
        $payment = $this->findPayment($id);
        try {
            $started = $gateway->start($payment, [
                'phone' => $phone, 'account_reference' => 'VID' . $workspaceId,
                'description' => $plan['name'] . ' ' . $cycle,
            ]);
        } catch (PaymentException $e) {
            $this->db->update('payments', ['status' => 'failed', 'failure_reason' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now()], ['id' => $id]);
            throw new ValidationException(['payment' => [$e->getMessage()]]);
        }
        $this->db->update('payments', ['checkout_reference' => $started['checkout_reference'], 'updated_at' => now()], ['id' => $id]);
        $this->audit->log('billing.checkout', (int) $user['id'], 'payment', $id, [], ['plan' => $plan['slug'], 'cycle' => $cycle, 'provider' => $provider], $workspaceId);
        return ['payment' => $this->present($this->findPayment($id)), 'message' => $started['message']];
    }

    /** Payment status for the owning workspace; asks the provider when a callback is late. */
    public function paymentStatus(int $workspaceId, string $uuid): array
    {
        $payment = $this->db->fetch('SELECT * FROM payments WHERE uuid = ? AND workspace_id = ?', [$uuid, $workspaceId]);
        if ($payment === null) {
            throw new NotFoundException();
        }
        if ($payment['status'] === 'pending' && strtotime($payment['created_at'] . ' UTC') < time() - 20) {
            $gw = $this->gateways->make($payment['provider']);
            $result = $gw?->query($payment);
            if ($result !== null) {
                $this->applyResult($payment, $result);
                $payment = $this->findPayment((int) $payment['id']);
            }
        }
        return $this->present($payment);
    }

    /** Entry point for provider webhooks. Always records the raw event; returns the outcome. */
    public function handleCallback(string $provider, array $payload, string $ip): string
    {
        $gw = $this->gateways->make($provider);
        $result = $gw?->parseCallback($payload);
        $payment = $result !== null ? $this->db->fetch('SELECT * FROM payments WHERE provider = ? AND checkout_reference = ?', [$provider, $result['checkout_reference']]) : null;
        $outcome = $result === null ? 'unrecognised' : ($payment === null ? 'unknown_payment' : $this->applyResult($payment, $result));
        $this->db->insert('payment_events', [
            'provider' => $provider, 'event_type' => 'callback', 'reference' => $result['checkout_reference'] ?? null,
            'payment_id' => $payment['id'] ?? null, 'payload' => $payload, 'outcome' => $outcome, 'ip_address' => $ip, 'created_at' => now(),
        ]);
        return $outcome;
    }

    /** Administrator confirmation for manual payments (bank transfer, invoice). */
    public function confirmManually(array $admin, string $uuid, string $reference): array
    {
        $payment = $this->db->fetch('SELECT * FROM payments WHERE uuid = ?', [$uuid]);
        if ($payment === null) {
            throw new NotFoundException();
        }
        $this->complete((int) $payment['id'], $reference !== '' ? $reference : null, null);
        $this->audit->log('billing.payment.confirmed', (int) $admin['id'], 'payment', (int) $payment['id'], ['status' => $payment['status']], ['status' => 'completed', 'reference' => $reference], (int) $payment['workspace_id']);
        return $this->present($this->findPayment((int) $payment['id']));
    }

    public function cancel(array $user, int $workspaceId, bool $resume = false): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'admin');
        $sub = $this->currentSubscription($workspaceId);
        if ($sub === null || $sub['current_period_end'] === null) {
            throw new ValidationException(['subscription' => ['There is no paid plan to cancel.']]);
        }
        $this->db->update('subscriptions', [
            'cancel_at_period_end' => $resume ? 0 : 1, 'cancelled_at' => $resume ? null : now(), 'updated_at' => now(),
        ], ['id' => $sub['id']]);
        $this->audit->log($resume ? 'billing.resumed' : 'billing.cancelled', (int) $user['id'], 'subscription', (int) $sub['id'], [], [], $workspaceId);
        return (array) $this->currentSubscription($workspaceId);
    }

    /**
     * Marks a payment completed and activates (or extends) the subscription. Idempotent: callbacks
     * and status queries may both report the same payment.
     */
    public function complete(int $paymentId, ?string $providerReference, ?float $paidAmount): bool
    {
        $activated = $this->db->transaction(function () use ($paymentId, $providerReference, $paidAmount) {
            $p = $this->db->fetch('SELECT * FROM payments WHERE id = ? FOR UPDATE', [$paymentId]);
            if ($p === null || $p['status'] === 'completed') {
                if ($p !== null && $providerReference !== null && $p['provider_reference'] === null) {
                    $this->db->update('payments', ['provider_reference' => $providerReference, 'updated_at' => now()], ['id' => $paymentId]);
                }
                return false;
            }
            if ($paidAmount !== null && $paidAmount + 0.001 < (float) $p['amount']) {
                $this->db->update('payments', ['status' => 'failed', 'failure_reason' => 'Amount paid was less than the plan price.', 'provider_reference' => $providerReference, 'updated_at' => now()], ['id' => $paymentId]);
                return false;
            }
            $ws = (int) $p['workspace_id'];
            $months = $p['billing_cycle'] === 'yearly' ? 12 : 1;
            $current = $this->db->fetch("SELECT * FROM subscriptions WHERE workspace_id = ? AND status IN ('active','trialing','past_due') ORDER BY id DESC LIMIT 1 FOR UPDATE", [$ws]);
            $now = now();
            if ($current !== null && (int) $current['plan_id'] === (int) $p['plan_id'] && $current['current_period_end'] !== null) {
                $from = max(time(), strtotime($current['current_period_end'] . ' UTC'));
                $this->db->update('subscriptions', [
                    'status' => 'active', 'billing_cycle' => $p['billing_cycle'], 'current_period_end' => gmdate('Y-m-d H:i:s', strtotime("+{$months} months", $from)),
                    'cancel_at_period_end' => 0, 'cancelled_at' => null, 'provider' => $p['provider'], 'updated_at' => $now,
                ], ['id' => $current['id']]);
                $subId = (int) $current['id'];
            } else {
                if ($current !== null) {
                    $this->db->update('subscriptions', ['status' => 'cancelled', 'cancelled_at' => $now, 'updated_at' => $now], ['id' => $current['id']]);
                }
                $subId = $this->db->insert('subscriptions', [
                    'uuid' => Uuid::v7(), 'workspace_id' => $ws, 'plan_id' => (int) $p['plan_id'], 'status' => 'active',
                    'billing_cycle' => $p['billing_cycle'], 'current_period_start' => $now,
                    'current_period_end' => gmdate('Y-m-d H:i:s', strtotime("+{$months} months")), 'provider' => $p['provider'],
                    'provider_reference' => $providerReference, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $this->db->update('payments', ['status' => 'completed', 'provider_reference' => $providerReference, 'subscription_id' => $subId, 'paid_at' => $now, 'failure_reason' => null, 'updated_at' => $now], ['id' => $paymentId]);
            return true;
        });
        if ($activated) {
            $p = $this->findPayment($paymentId);
            $this->entitlements->forget((int) $p['workspace_id']);
            $plan = (string) $this->db->fetchValue('SELECT name FROM subscription_plans WHERE id = ?', [$p['plan_id']]);
            if ($p['user_id'] !== null) {
                $this->notifications->notify((int) $p['user_id'], 'billing.paid', "You're on the {$plan} plan", sprintf('Payment of %s %s received. Thank you!', $p['currency'], number_format((float) $p['amount'])), '/billing');
            }
        }
        return $activated;
    }

    /** Scheduler: renewals due, grace periods and stale checkouts. */
    public function runLifecycle(): array
    {
        $now = now();
        $grace = (int) $this->settings->get('billing.grace_days', 3);
        $pastDue = $this->db->query("UPDATE subscriptions SET status = 'past_due', updated_at = ? WHERE status = 'active' AND cancel_at_period_end = 0 AND current_period_end IS NOT NULL AND current_period_end < ?", [$now, $now])->rowCount();
        $expired = $this->db->query("UPDATE subscriptions SET status = 'expired', updated_at = ? WHERE (status = 'past_due' AND current_period_end < ?) OR (status IN ('active','past_due') AND cancel_at_period_end = 1 AND current_period_end < ?)", [$now, gmdate('Y-m-d H:i:s', time() - $grace * 86400), $now])->rowCount();
        foreach ($this->db->fetchAll("SELECT * FROM payments WHERE status = 'pending' AND provider <> 'manual' AND created_at < ?", [gmdate('Y-m-d H:i:s', time() - 60)]) as $p) {
            $result = $this->gateways->make($p['provider'])?->query($p);
            if ($result !== null) {
                $this->applyResult($p, $result);
            } elseif (strtotime($p['created_at'] . ' UTC') < time() - 1800) {
                $this->db->update('payments', ['status' => 'failed', 'failure_reason' => 'The payment was not confirmed in time.', 'updated_at' => $now], ['id' => $p['id']]);
            }
        }
        return ['past_due' => $pastDue, 'expired' => $expired];
    }

    private function applyResult(array $payment, array $result): string
    {
        if ($result['status'] === 'completed') {
            $this->complete((int) $payment['id'], $result['provider_reference'], $result['amount']);
            return 'completed';
        }
        if ($payment['status'] === 'pending') {
            $this->db->update('payments', ['status' => $result['status'], 'failure_reason' => mb_substr((string) $result['reason'], 0, 500), 'updated_at' => now()], ['id' => $payment['id']]);
        }
        return $result['status'];
    }

    private function findPayment(int $id): array
    {
        return (array) $this->db->fetch('SELECT * FROM payments WHERE id = ?', [$id]);
    }

    private function present(array $p): array
    {
        return [
            'uuid' => $p['uuid'], 'provider' => $p['provider'], 'status' => $p['status'], 'amount' => (float) $p['amount'],
            'currency' => $p['currency'], 'billing_cycle' => $p['billing_cycle'], 'reference' => $p['provider_reference'] ?? $p['checkout_reference'],
            'failure_reason' => $p['failure_reason'], 'paid_at' => $p['paid_at'], 'created_at' => $p['created_at'],
        ];
    }
}
