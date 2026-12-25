<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Database;
use App\Core\Exceptions\EntitlementException;
use App\Core\Exceptions\HttpException;
use App\Services\Ai\AiService;
use App\Services\Ai\ProviderRegistry;
use App\Services\AuthService;
use App\Services\EntitlementService;
use App\Services\WorkspaceService;
use PHPUnit\Framework\TestCase;

final class AiServiceTest extends TestCase
{
    private Database $db;
    private array $user;
    private int $ws;

    protected function setUp(): void
    {
        $this->db = app(Database::class);
        $this->assertStringEndsWith('_test', (string) config('database.database'));
        $this->user = app(AuthService::class)->register('AI Tester', 'ai-' . bin2hex(random_bytes(4)) . '@example.test', 'correct-horse-battery');
        $this->ws = (int) app(WorkspaceService::class)->current($this->user)['id'];
    }

    protected function tearDown(): void
    {
        $this->db->query("DELETE FROM ai_providers WHERE slug = 'broken-test'");
        $this->db->query('DELETE FROM workspaces WHERE owner_id = ?', [$this->user['id']]);
        $this->db->query('DELETE FROM users WHERE id = ?', [$this->user['id']]);
    }

    private function upgrade(string $plan = 'business'): void
    {
        $this->db->query('UPDATE subscriptions SET plan_id = (SELECT id FROM subscription_plans WHERE slug = ?) WHERE workspace_id = ?', [$plan, $this->ws]);
        app(EntitlementService::class)->forget($this->ws);
    }

    public function testFreePlanIsDenied(): void
    {
        $this->expectException(EntitlementException::class);
        app(AiService::class)->generate($this->user, $this->ws, 'headline', 'Car hire in Nairobi');
    }

    public function testGenerateLogsRequestAndUsage(): void
    {
        $this->upgrade();
        $res = app(AiService::class)->generate($this->user, $this->ws, 'storyboard', 'Promo for a Nairobi car hire company promoting a Nissan X-Trail', ['duration_s' => 15]);
        $this->assertSame('completed', $res['status']);
        $this->assertNotEmpty($res['output']['scenes']);
        $this->assertEqualsWithDelta(15, array_sum(array_column($res['output']['scenes'], 'duration_s')), 0.5);
        $this->assertSame(1, app(EntitlementService::class)->usedThisPeriod($this->ws, 'ai.requests'));
        $row = $this->db->fetch('SELECT status, provider_id, tokens_out FROM ai_requests WHERE uuid = ?', [$res['uuid']]);
        $this->assertSame('completed', $row['status']);
        $this->assertNotNull($row['provider_id']);
    }

    public function testFallsBackWhenPreferredProviderFails(): void
    {
        $this->upgrade();
        app(ProviderRegistry::class)->configure('broken-test', ['driver' => 'openai_compatible', 'name' => 'Broken', 'capabilities' => ['text'], 'api_key' => 'x', 'base_url' => 'http://127.0.0.1:9/v1', 'priority' => 0, 'enabled' => true]);
        $res = app(AiService::class)->generate($this->user, $this->ws, 'headline', 'Weekend SUV deals');
        $this->assertSame('completed', $res['status']);
        $this->assertSame('mock', $this->db->fetchValue('SELECT p.slug FROM ai_requests r JOIN ai_providers p ON p.id = r.provider_id WHERE r.uuid = ?', [$res['uuid']]));
    }

    public function testMonthlyLimitIsEnforced(): void
    {
        $this->upgrade('creator');
        $limit = (int) app(EntitlementService::class)->value($this->ws, 'ai.monthly_requests');
        app(EntitlementService::class)->record($this->ws, (int) $this->user['id'], 'ai.requests', $limit);
        $this->expectException(EntitlementException::class);
        app(AiService::class)->generate($this->user, $this->ws, 'cta', 'Book a car');
    }

    public function testMediaWithoutProviderIsUnavailable(): void
    {
        $this->upgrade();
        try {
            app(AiService::class)->queueMedia($this->user, $this->ws, 'image', ['prompt' => 'A white SUV on a Nairobi street']);
            $this->fail('expected 503');
        } catch (HttpException $e) {
            $this->assertSame(503, $e->status());
        }
    }

    public function testProviderKeysAreEncryptedAndNeverPresented(): void
    {
        $p = app(ProviderRegistry::class)->configure('broken-test', ['driver' => 'openai', 'name' => 'T', 'api_key' => 'sk-secret-value']);
        $this->assertTrue($p['has_key']);
        $this->assertStringNotContainsString('sk-secret-value', json_encode($p));
        $this->assertStringNotContainsString('sk-secret-value', (string) $this->db->fetchValue("SELECT config_encrypted FROM ai_providers WHERE slug = 'broken-test'"));
    }

    public function testWorkspaceSwitchTurnsAiOff(): void
    {
        $this->upgrade();
        $uuid = (string) $this->db->fetchValue('SELECT uuid FROM workspaces WHERE id = ?', [$this->ws]);
        app(WorkspaceService::class)->updateSettings($this->user, $uuid, ['ai_enabled' => false]);
        $this->assertFalse(app(AiService::class)->available($this->ws));
        try {
            app(AiService::class)->generate($this->user, $this->ws, 'headline', 'Weekend SUV deals');
            $this->fail('expected 403');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->status());
        }
        app(WorkspaceService::class)->updateSettings($this->user, $uuid, ['ai_enabled' => true]);
        $this->assertTrue(app(AiService::class)->available($this->ws));
    }

    public function testOfflineSpeechEnginesRoundTrip(): void
    {
        $driver = \App\Services\Ai\Drivers\LocalDriver::fromConfig((array) config('services.ai.local', []));
        if ($driver === null || !$driver->supports('voice') || !$driver->supports('captions')) {
            $this->markTestSkipped('Offline speech engines are not installed (scripts/install-local-ai.sh).');
        }
        $voice = $driver->voice('Call Nairobi Drive today.');
        $this->assertSame('audio/mpeg', $voice['mime']);
        $file = base_path('storage/temporary/ai/test-' . bin2hex(random_bytes(4)) . '.mp3');
        file_put_contents($file, $voice['bytes']);
        try {
            $cues = $driver->transcribe($file, ['language' => 'en'])['cues'];
        } finally {
            @unlink($file);
        }
        $this->assertNotEmpty($cues);
        $this->assertStringContainsStringIgnoringCase('nairobi', implode(' ', array_column($cues, 'text')));
    }
}
