<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database\Database;
use App\Core\Exceptions\ForbiddenException;
use App\Core\Exceptions\NotFoundException;

/**
 * Role/permission checks and resource-level access decisions.
 * Workspace roles: owner > admin > editor > viewer.
 */
final class AuthorizationService
{
    private const RANK = ['viewer' => 1, 'editor' => 2, 'admin' => 3, 'owner' => 4];
    private array $permissionCache = [];
    private array $memberCache = [];

    public function __construct(private Database $db)
    {
    }

    public function userHasPermission(array $user, string $permission): bool
    {
        $roleId = (int) $user['role_id'];
        if (!isset($this->permissionCache[$roleId])) {
            $rows = $this->db->fetchAll(
                'SELECT p.slug FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?',
                [$roleId]
            );
            $this->permissionCache[$roleId] = array_column($rows, 'slug');
        }
        return in_array($permission, $this->permissionCache[$roleId], true);
    }

    public function forgetMembership(int $userId, int $workspaceId): void
    {
        unset($this->memberCache[$userId . ':' . $workspaceId]);
    }

    public function workspaceRole(int $userId, int $workspaceId): ?string
    {
        $key = $userId . ':' . $workspaceId;
        if (!array_key_exists($key, $this->memberCache)) {
            $this->memberCache[$key] = $this->db->fetchValue(
                'SELECT wm.role FROM workspace_members wm JOIN workspaces w ON w.id = wm.workspace_id AND w.deleted_at IS NULL WHERE wm.user_id = ? AND wm.workspace_id = ?',
                [$userId, $workspaceId]
            ) ?: null;
        }
        return $this->memberCache[$key];
    }

    public function requireWorkspaceRole(int $userId, int $workspaceId, string $minimum = 'viewer'): string
    {
        $role = $this->workspaceRole($userId, $workspaceId);
        if ($role === null) {
            throw new NotFoundException();
        }
        if (self::RANK[$role] < self::RANK[$minimum]) {
            throw new ForbiddenException();
        }
        return $role;
    }

    /**
     * Effective access level for a project: 'owner', 'editor', 'viewer' or null.
     * Combines workspace membership with per-project collaborators.
     */
    public function projectAccess(int $userId, array $project): ?string
    {
        if ((int) $project['owner_id'] === $userId) {
            return 'owner';
        }
        $levels = [];
        $wsRole = $this->workspaceRole($userId, (int) $project['workspace_id']);
        if ($wsRole !== null && ($project['visibility'] !== 'private' || in_array($wsRole, ['owner', 'admin'], true))) {
            $levels[] = in_array($wsRole, ['owner', 'admin', 'editor'], true) ? 'editor' : 'viewer';
        }
        $collab = $this->db->fetchValue('SELECT role FROM project_collaborators WHERE project_id = ? AND user_id = ?', [$project['id'], $userId]);
        if ($collab) {
            $levels[] = $collab === 'editor' ? 'editor' : 'viewer';
        }
        if (in_array('editor', $levels, true)) {
            return 'editor';
        }
        return $levels === [] ? null : 'viewer';
    }

    public function requireProjectAccess(int $userId, array $project, string $minimum = 'viewer'): string
    {
        $access = $this->projectAccess($userId, $project);
        if ($access === null) {
            throw new NotFoundException();
        }
        $rank = ['viewer' => 1, 'editor' => 2, 'owner' => 3];
        if ($rank[$access] < $rank[$minimum]) {
            throw new ForbiddenException('You do not have permission to modify this project.');
        }
        return $access;
    }
}
