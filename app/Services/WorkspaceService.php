<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database\Database;
use App\Core\Exceptions\NotFoundException;
use App\Core\Support\Uuid;

final class WorkspaceService
{
    public function __construct(private Database $db, private AuthorizationService $authz, private EntitlementService $entitlements)
    {
    }

    /** Creates a workspace owned by $userId and subscribes it to the default plan. */
    public function create(int $userId, string $name, bool $personal = false): array
    {
        return $this->db->transaction(function () use ($userId, $name, $personal) {
            $now = now();
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'workspace';
            $slug = mb_substr($slug, 0, 120) . '-' . substr(Uuid::token(4), 0, 6);
            $id = $this->db->insert('workspaces', [
                'uuid' => Uuid::v7(), 'owner_id' => $userId, 'name' => mb_substr($name, 0, 120), 'slug' => strtolower($slug),
                'is_personal' => $personal ? 1 : 0, 'settings' => [], 'storage_used_bytes' => 0, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->db->insert('workspace_members', ['workspace_id' => $id, 'user_id' => $userId, 'role' => 'owner', 'joined_at' => $now]);
            $planId = (int) $this->db->fetchValue('SELECT id FROM subscription_plans WHERE is_default = 1 ORDER BY id LIMIT 1');
            if ($planId > 0) {
                $this->db->insert('subscriptions', [
                    'uuid' => Uuid::v7(), 'workspace_id' => $id, 'plan_id' => $planId, 'status' => 'active', 'billing_cycle' => 'lifetime',
                    'current_period_start' => $now, 'current_period_end' => null, 'provider' => 'system', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            return $this->find($id);
        });
    }

    /** Owners and admins change workspace preferences such as turning AI tools on or off. */
    public function updateSettings(array $user, string $uuid, array $changes): array
    {
        $ws = $this->db->fetch('SELECT * FROM workspaces WHERE uuid = ? AND deleted_at IS NULL', [$uuid]);
        if ($ws === null) {
            throw new NotFoundException();
        }
        $this->authz->requireWorkspaceRole((int) $user['id'], (int) $ws['id'], 'admin');
        $settings = json_decode((string) ($ws['settings'] ?? ''), true) ?: [];
        if (array_key_exists('ai_enabled', $changes)) {
            $settings['ai_enabled'] = filter_var($changes['ai_enabled'], FILTER_VALIDATE_BOOL);
        }
        $this->db->update('workspaces', ['settings' => $settings, 'updated_at' => now()], ['id' => $ws['id']]);
        app(\App\Services\AuditLogger::class)->log('workspace.settings.updated', (int) $user['id'], 'workspace', (int) $ws['id'], [], $changes);
        return $settings;
    }

    public function find(int $id): array
    {
        $ws = $this->db->fetch('SELECT * FROM workspaces WHERE id = ? AND deleted_at IS NULL', [$id]);
        if ($ws === null) {
            throw new NotFoundException();
        }
        return $ws;
    }

    public function forUser(int $userId): array
    {
        return $this->db->fetchAll(
            'SELECT w.id, w.uuid, w.name, w.slug, w.is_personal, w.storage_used_bytes, wm.role FROM workspace_members wm
               JOIN workspaces w ON w.id = wm.workspace_id AND w.deleted_at IS NULL WHERE wm.user_id = ? ORDER BY w.is_personal DESC, w.name',
            [$userId]
        );
    }

    /** Current workspace for a user, falling back to their first membership. */
    public function current(array $user): array
    {
        $id = (int) ($user['current_workspace_id'] ?? 0);
        if ($id > 0 && $this->authz->workspaceRole((int) $user['id'], $id) !== null) {
            return $this->find($id) + ['role' => $this->authz->workspaceRole((int) $user['id'], $id)];
        }
        $first = $this->forUser((int) $user['id'])[0] ?? null;
        if ($first === null) {
            $ws = $this->create((int) $user['id'], $user['name'] . "'s workspace", true);
            $first = $ws + ['role' => 'owner'];
        }
        $this->db->update('users', ['current_workspace_id' => $first['id']], ['id' => $user['id']]);
        return $this->find((int) $first['id']) + ['role' => $first['role']];
    }

    public function switchTo(array $user, string $uuid): array
    {
        $ws = $this->db->fetch('SELECT id FROM workspaces WHERE uuid = ? AND deleted_at IS NULL', [$uuid]);
        if ($ws === null) {
            throw new NotFoundException();
        }
        $this->authz->requireWorkspaceRole((int) $user['id'], (int) $ws['id']);
        $this->db->update('users', ['current_workspace_id' => $ws['id']], ['id' => $user['id']]);
        return $this->find((int) $ws['id']);
    }

    public function adjustStorage(int $workspaceId, int $deltaBytes): void
    {
        $this->db->query(
            'UPDATE workspaces SET storage_used_bytes = GREATEST(0, CAST(storage_used_bytes AS SIGNED) + ?) WHERE id = ?',
            [$deltaBytes, $workspaceId]
        );
    }

    /** @return array{used:int, quota:int, percent:float, breakdown:array<string,int>} */
    public function storageSummary(int $workspaceId): array
    {
        $used = (int) $this->db->fetchValue('SELECT storage_used_bytes FROM workspaces WHERE id = ?', [$workspaceId]);
        $quotaMb = (int) $this->entitlements->value($workspaceId, 'storage.max_mb', 0);
        $quota = $quotaMb < 0 ? PHP_INT_MAX : $quotaMb * 1024 * 1024;
        $breakdown = [];
        foreach ($this->db->fetchAll('SELECT kind, COALESCE(SUM(size_bytes),0) AS bytes FROM media_assets WHERE workspace_id = ? AND deleted_at IS NULL GROUP BY kind', [$workspaceId]) as $r) {
            $breakdown[$r['kind']] = (int) $r['bytes'];
        }
        $breakdown['exports'] = (int) $this->db->fetchValue("SELECT COALESCE(SUM(output_size_bytes),0) FROM exports WHERE workspace_id = ? AND status = 'completed'", [$workspaceId]);
        return ['used' => $used, 'quota' => $quota, 'percent' => $quota > 0 ? min(100, round($used / $quota * 100, 1)) : 0.0, 'breakdown' => $breakdown];
    }
}
