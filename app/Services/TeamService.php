<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database\Database;
use App\Core\Exceptions\ForbiddenException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;

/** Workspace members, invitations and roles. Seat limits come from the plan (team.max_members, workspaces.max). */
final class TeamService
{
    public const ROLES = ['admin', 'editor', 'viewer'];

    public function __construct(
        private Database $db,
        private AuthorizationService $authz,
        private EntitlementService $entitlements,
        private WorkspaceService $workspaces,
        private NotificationService $notifications,
        private AuditLogger $audit,
    ) {
    }

    public function members(int $workspaceId): array
    {
        return $this->db->fetchAll(
            "SELECT u.uuid, u.name, u.email, wm.role, wm.joined_at FROM workspace_members wm JOIN users u ON u.id = wm.user_id
              WHERE wm.workspace_id = ? ORDER BY FIELD(wm.role, 'owner', 'admin', 'editor', 'viewer'), u.name",
            [$workspaceId]
        );
    }

    public function invitations(int $workspaceId): array
    {
        return $this->db->fetchAll(
            'SELECT i.id, i.email, i.role, i.expires_at, i.created_at, u.name AS invited_by FROM workspace_invitations i
               JOIN users u ON u.id = i.invited_by WHERE i.workspace_id = ? AND i.accepted_at IS NULL AND i.expires_at > ? ORDER BY i.id DESC',
            [$workspaceId, now()]
        );
    }

    /** @return array{url: string, email: string, role: string} */
    public function invite(array $user, int $workspaceId, string $email, string $role): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'admin');
        $email = mb_strtolower(trim($email));
        if (!in_array($role, self::ROLES, true)) {
            throw ValidationException::withMessage('role', 'Choose admin, editor or viewer.');
        }
        if ($this->db->fetchValue('SELECT 1 FROM workspace_members wm JOIN users u ON u.id = wm.user_id WHERE wm.workspace_id = ? AND u.email = ?', [$workspaceId, $email])) {
            throw ValidationException::withMessage('email', 'That person is already a member.');
        }
        $seats = count($this->members($workspaceId)) + (int) $this->db->fetchValue('SELECT COUNT(*) FROM workspace_invitations WHERE workspace_id = ? AND accepted_at IS NULL AND expires_at > ? AND email <> ?', [$workspaceId, now(), $email]);
        $this->entitlements->requireWithin($workspaceId, 'team.max_members', $seats, 1, 'Your plan has no free team seats. Upgrade to invite more people.');
        $token = bin2hex(random_bytes(24));
        $this->db->query('DELETE FROM workspace_invitations WHERE workspace_id = ? AND email = ? AND accepted_at IS NULL', [$workspaceId, $email]);
        $id = $this->db->insert('workspace_invitations', [
            'workspace_id' => $workspaceId, 'email' => $email, 'role' => $role, 'token_hash' => hash('sha256', $token),
            'invited_by' => (int) $user['id'], 'expires_at' => gmdate('Y-m-d H:i:s', time() + 7 * 86400), 'created_at' => now(),
        ]);
        $url = url('/invitations/' . $token);
        $existing = $this->db->fetchValue('SELECT id FROM users WHERE email = ? AND deleted_at IS NULL', [$email]);
        $ws = $this->workspaces->find($workspaceId);
        if ($existing) {
            $this->notifications->notify((int) $existing, 'team.invited', "{$user['name']} invited you to {$ws['name']}", "Join as {$role}.", '/invitations/' . $token);
        }
        $this->audit->log('team.invited', (int) $user['id'], 'workspace_invitation', $id, [], ['email' => $email, 'role' => $role], $workspaceId);
        return ['url' => $url, 'email' => $email, 'role' => $role];
    }

    public function findInvitation(string $token): array
    {
        $inv = $this->db->fetch(
            'SELECT i.*, w.name AS workspace_name, w.uuid AS workspace_uuid, u.name AS inviter_name FROM workspace_invitations i
               JOIN workspaces w ON w.id = i.workspace_id AND w.deleted_at IS NULL JOIN users u ON u.id = i.invited_by WHERE i.token_hash = ?',
            [hash('sha256', $token)]
        );
        if ($inv === null || $inv['accepted_at'] !== null || strtotime($inv['expires_at'] . ' UTC') < time()) {
            throw new NotFoundException('This invitation has expired or was already used.');
        }
        return $inv;
    }

    /** The signed-in user's email must match the invited address. */
    public function accept(array $user, string $token): array
    {
        $inv = $this->findInvitation($token);
        if (mb_strtolower((string) $user['email']) !== mb_strtolower((string) $inv['email'])) {
            throw new ForbiddenException("This invitation was sent to {$inv['email']}. Sign in with that email to accept it.");
        }
        $this->db->transaction(function () use ($user, $inv) {
            $this->db->query('INSERT IGNORE INTO workspace_members (workspace_id, user_id, role, invited_by, joined_at) VALUES (?, ?, ?, ?, ?)', [$inv['workspace_id'], $user['id'], $inv['role'], $inv['invited_by'], now()]);
            $this->db->update('workspace_invitations', ['accepted_at' => now()], ['id' => $inv['id']]);
            $this->db->update('users', ['current_workspace_id' => $inv['workspace_id']], ['id' => $user['id']]);
        });
        $this->notifications->notify((int) $inv['invited_by'], 'team.joined', "{$user['name']} joined {$inv['workspace_name']}", '', '/team');
        $this->authz->forgetMembership((int) $user['id'], (int) $inv['workspace_id']);
        $this->audit->log('team.joined', (int) $user['id'], 'workspace', (int) $inv['workspace_id'], [], ['role' => $inv['role']], (int) $inv['workspace_id']);
        return $inv;
    }

    public function revokeInvitation(array $user, int $workspaceId, int $invitationId): void
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'admin');
        $this->db->query('DELETE FROM workspace_invitations WHERE id = ? AND workspace_id = ? AND accepted_at IS NULL', [$invitationId, $workspaceId]);
    }

    public function changeRole(array $user, int $workspaceId, string $memberUuid, string $role): void
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'admin');
        if (!in_array($role, self::ROLES, true)) {
            throw ValidationException::withMessage('role', 'Choose admin, editor or viewer.');
        }
        $member = $this->member($workspaceId, $memberUuid);
        if ($member['role'] === 'owner') {
            throw new ForbiddenException("The workspace owner's role cannot be changed.");
        }
        $this->db->update('workspace_members', ['role' => $role], ['workspace_id' => $workspaceId, 'user_id' => $member['user_id']]);
        $this->authz->forgetMembership((int) $member['user_id'], $workspaceId);
        $this->audit->log('team.role_changed', (int) $user['id'], 'user', (int) $member['user_id'], ['role' => $member['role']], ['role' => $role], $workspaceId);
    }

    /** Admins remove members; any member can remove themselves (leave). The owner cannot be removed. */
    public function remove(array $user, int $workspaceId, string $memberUuid): void
    {
        $member = $this->member($workspaceId, $memberUuid);
        if ((int) $member['user_id'] !== (int) $user['id']) {
            $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'admin');
        }
        if ($member['role'] === 'owner') {
            throw new ForbiddenException('The workspace owner cannot be removed.');
        }
        $this->db->transaction(function () use ($workspaceId, $member) {
            $this->db->delete('workspace_members', ['workspace_id' => $workspaceId, 'user_id' => $member['user_id']]);
            $this->db->query('UPDATE users SET current_workspace_id = NULL WHERE id = ? AND current_workspace_id = ?', [$member['user_id'], $workspaceId]);
        });
        $this->authz->forgetMembership((int) $member['user_id'], $workspaceId);
        $this->audit->log('team.removed', (int) $user['id'], 'user', (int) $member['user_id'], ['role' => $member['role']], [], $workspaceId);
    }

    /** Creates a team workspace, limited by workspaces.max on the user's current plan. */
    public function createWorkspace(array $user, int $currentWorkspaceId, string $name): array
    {
        $owned = (int) $this->db->fetchValue('SELECT COUNT(*) FROM workspaces WHERE owner_id = ? AND is_personal = 0 AND deleted_at IS NULL', [$user['id']]);
        $this->entitlements->requireWithin($currentWorkspaceId, 'workspaces.max', $owned, 1, 'Your plan does not include more team workspaces. Upgrade to create one.');
        $ws = $this->workspaces->create((int) $user['id'], $name, false);
        $this->db->update('users', ['current_workspace_id' => $ws['id']], ['id' => $user['id']]);
        $this->audit->log('workspace.created', (int) $user['id'], 'workspace', (int) $ws['id'], [], ['name' => $name], (int) $ws['id']);
        return $ws;
    }

    private function member(int $workspaceId, string $uuid): array
    {
        $m = $this->db->fetch('SELECT wm.*, u.uuid FROM workspace_members wm JOIN users u ON u.id = wm.user_id WHERE wm.workspace_id = ? AND u.uuid = ?', [$workspaceId, $uuid]);
        if ($m === null) {
            throw new NotFoundException();
        }
        return $m;
    }
}
