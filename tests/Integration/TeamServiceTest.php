<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Database;
use App\Core\Exceptions\EntitlementException;
use App\Core\Exceptions\ForbiddenException;
use App\Core\Exceptions\HttpException;
use App\Services\AuthService;
use App\Services\AuthorizationService;
use App\Services\EntitlementService;
use App\Services\TeamService;
use App\Services\WorkspaceService;
use PHPUnit\Framework\TestCase;

final class TeamServiceTest extends TestCase
{
    private Database $db;
    private array $owner;
    private array $guest;
    private int $ws;

    protected function setUp(): void
    {
        $this->db = app(Database::class);
        $this->assertStringEndsWith('_test', (string) config('database.database'));
        $auth = app(AuthService::class);
        $this->owner = $auth->register('Owner', 'own-' . bin2hex(random_bytes(4)) . '@example.test', 'correct-horse-battery');
        $this->guest = $auth->register('Guest', 'gst-' . bin2hex(random_bytes(4)) . '@example.test', 'correct-horse-battery');
        $this->ws = (int) app(WorkspaceService::class)->current($this->owner)['id'];
    }

    protected function tearDown(): void
    {
        foreach ([$this->guest, $this->owner] as $u) {
            $this->db->query('UPDATE users SET current_workspace_id = NULL WHERE id = ?', [$u['id']]);
        }
        foreach ([$this->owner, $this->guest] as $u) {
            $this->db->query('DELETE FROM workspaces WHERE owner_id = ?', [$u['id']]);
            $this->db->query('DELETE FROM users WHERE id = ?', [$u['id']]);
        }
    }

    private function upgrade(string $plan): void
    {
        $this->db->query('UPDATE subscriptions SET plan_id = (SELECT id FROM subscription_plans WHERE slug = ?) WHERE workspace_id = ?', [$plan, $this->ws]);
        app(EntitlementService::class)->forget($this->ws);
    }

    private function token(array $invite): string
    {
        return basename($invite['url']);
    }

    public function testFreePlanHasNoSeats(): void
    {
        $this->expectException(EntitlementException::class);
        app(TeamService::class)->invite($this->owner, $this->ws, $this->guest['email'], 'editor');
    }

    public function testInviteAcceptRoleChangeAndRemove(): void
    {
        $this->upgrade('business');
        $team = app(TeamService::class);
        $inv = $team->invite($this->owner, $this->ws, strtoupper($this->guest['email']), 'viewer');
        $this->assertCount(1, $team->invitations($this->ws));
        $this->assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'team.invited'", [$this->guest['id']]));
        $team->accept($this->guest, $this->token($inv));
        $authz = app(AuthorizationService::class);
        $this->assertSame('viewer', $authz->workspaceRole((int) $this->guest['id'], $this->ws));
        $this->assertCount(0, $team->invitations($this->ws));
        try {
            $team->accept($this->guest, $this->token($inv));
            $this->fail('token reused');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->status());
        }
        try {
            $team->invite($this->guest, $this->ws, 'x@example.test', 'admin');
            $this->fail('viewer invited');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->status());
        }
        $team->changeRole($this->owner, $this->ws, $this->guest['uuid'], 'editor');
        $this->assertSame('editor', $authz->workspaceRole((int) $this->guest['id'], $this->ws));
        try {
            $team->remove($this->guest, $this->ws, $this->owner['uuid']);
            $this->fail('owner removed');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->status());
        }
        $team->remove($this->guest, $this->ws, $this->guest['uuid']);
        $this->assertNull($authz->workspaceRole((int) $this->guest['id'], $this->ws));
    }

    public function testInvitationIsBoundToEmail(): void
    {
        $this->upgrade('business');
        $inv = app(TeamService::class)->invite($this->owner, $this->ws, 'someone-else@example.test', 'editor');
        $this->expectException(ForbiddenException::class);
        app(TeamService::class)->accept($this->guest, $this->token($inv));
    }

    public function testTeamWorkspacesFollowPlan(): void
    {
        $team = app(TeamService::class);
        try {
            $team->createWorkspace($this->owner, $this->ws, 'Client A');
            $this->fail('free plan created team workspace');
        } catch (EntitlementException) {
        }
        $this->upgrade('agency');
        $ws = $team->createWorkspace($this->owner, $this->ws, 'Client A');
        $this->assertSame('owner', app(AuthorizationService::class)->workspaceRole((int) $this->owner['id'], (int) $ws['id']));
    }
}
