<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database\Database;
use App\Core\Exceptions\EntitlementException;
use App\Core\Exceptions\ForbiddenException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Crypto;
use App\Core\Support\Uuid;

/** Share links, per-project collaborators, comments and the activity feed. */
final class CollaborationService
{
    public const LINK_PERMISSIONS = ['view', 'comment', 'duplicate'];
    public const COLLAB_ROLES = ['viewer', 'commenter', 'editor'];

    public function __construct(
        private Database $db,
        private Crypto $crypto,
        private AuthorizationService $authz,
        private EntitlementService $entitlements,
        private NotificationService $notifications,
        private AuditLogger $audit,
    ) {
    }

    // ---- Sharing -------------------------------------------------------

    public function sharing(array $project): array
    {
        $links = array_map(fn ($l) => [
            'uuid' => $l['uuid'], 'permission' => $l['permission'], 'url' => url('/s/' . $this->crypto->decrypt($l['token_encrypted'])),
            'expires_at' => $l['expires_at'], 'view_count' => (int) $l['view_count'], 'has_password' => $l['password_hash'] !== null,
        ], $this->db->fetchAll('SELECT * FROM shared_links WHERE project_id = ? AND is_active = 1 ORDER BY id DESC', [$project['id']]));
        $collaborators = $this->db->fetchAll('SELECT u.uuid, u.name, u.email, pc.role FROM project_collaborators pc JOIN users u ON u.id = pc.user_id WHERE pc.project_id = ? ORDER BY pc.id', [$project['id']]);
        return ['visibility' => $project['visibility'], 'links' => $links, 'collaborators' => $collaborators];
    }

    public function createLink(array $project, array $user, string $permission, ?int $expiresDays, ?string $password): array
    {
        $this->requireManager($project, $user);
        if (!in_array($permission, self::LINK_PERMISSIONS, true)) {
            throw ValidationException::withMessage('permission', 'Choose view, comment or duplicate.');
        }
        $token = bin2hex(random_bytes(20));
        $this->db->insert('shared_links', [
            'uuid' => Uuid::v7(), 'project_id' => $project['id'], 'token_hash' => hash('sha256', $token), 'token_encrypted' => $this->crypto->encrypt($token),
            'permission' => $permission, 'password_hash' => $password ? password_hash($password, PASSWORD_DEFAULT) : null,
            'expires_at' => $expiresDays ? gmdate('Y-m-d H:i:s', time() + $expiresDays * 86400) : null, 'created_by' => $user['id'], 'created_at' => now(),
        ]);
        $this->activity($project, (int) $user['id'], 'project.shared', "Created a {$permission} link");
        return ['url' => url('/s/' . $token), 'permission' => $permission];
    }

    public function revokeLink(array $project, array $user, string $linkUuid): void
    {
        $this->requireManager($project, $user);
        $this->db->update('shared_links', ['is_active' => 0], ['uuid' => $linkUuid, 'project_id' => $project['id']]);
    }

    /** Resolves a public share token. Returns [link, project]. */
    public function resolveLink(string $token): array
    {
        $link = $this->db->fetch('SELECT * FROM shared_links WHERE token_hash = ? AND is_active = 1', [hash('sha256', $token)]);
        if ($link === null || ($link['expires_at'] !== null && strtotime($link['expires_at'] . ' UTC') < time())) {
            throw new NotFoundException('This link has expired or was turned off.');
        }
        $project = $this->db->fetch("SELECT * FROM projects WHERE id = ? AND status <> 'trashed'", [$link['project_id']]);
        if ($project === null) {
            throw new NotFoundException();
        }
        return [$link, $project];
    }

    public function recordView(array $link): void
    {
        $this->db->query('UPDATE shared_links SET view_count = view_count + 1, last_accessed_at = ? WHERE id = ?', [now(), $link['id']]);
    }

    public function setVisibility(array $project, array $user, string $visibility): void
    {
        $this->requireManager($project, $user);
        if (!in_array($visibility, ['private', 'workspace', 'public'], true)) {
            throw ValidationException::withMessage('visibility', 'Invalid visibility.');
        }
        $this->db->update('projects', ['visibility' => $visibility, 'updated_at' => now()], ['id' => $project['id']]);
    }

    public function addCollaborator(array $project, array $user, string $email, string $role): array
    {
        $this->requireManager($project, $user);
        if (!in_array($role, self::COLLAB_ROLES, true)) {
            throw ValidationException::withMessage('role', 'Choose viewer, commenter or editor.');
        }
        $target = $this->db->fetch('SELECT id, uuid, name, email FROM users WHERE email = ? AND deleted_at IS NULL', [mb_strtolower(trim($email))]);
        if ($target === null) {
            throw ValidationException::withMessage('email', 'No Viddeo account uses that email. Ask them to sign up first, or send a share link.');
        }
        if ((int) $target['id'] === (int) $project['owner_id']) {
            throw ValidationException::withMessage('email', 'That person owns this project.');
        }
        $this->db->query(
            'INSERT INTO project_collaborators (project_id, user_id, role, invited_by, created_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE role = VALUES(role)',
            [$project['id'], $target['id'], $role, $user['id'], now()]
        );
        $this->notifications->notify((int) $target['id'], 'project.shared', "{$user['name']} shared \"{$project['title']}\" with you", "You can {$this->verb($role)} it.", '/projects/' . $project['uuid'] . '/edit');
        $this->activity($project, (int) $user['id'], 'project.collaborator_added', "Added {$target['name']} as {$role}");
        return ['uuid' => $target['uuid'], 'name' => $target['name'], 'email' => $target['email'], 'role' => $role];
    }

    public function removeCollaborator(array $project, array $user, string $userUuid): void
    {
        $target = $this->db->fetchValue('SELECT id FROM users WHERE uuid = ?', [$userUuid]);
        if ((int) $target !== (int) $user['id']) {
            $this->requireManager($project, $user);
        }
        $this->db->query('DELETE FROM project_collaborators WHERE project_id = ? AND user_id = ?', [$project['id'], (int) $target]);
    }

    public function sharedWithMe(int $userId, int $limit = 50): array
    {
        return $this->db->fetchAll(
            'SELECT p.uuid, p.title, p.type, pc.role, u.name AS owner_name, p.updated_at FROM project_collaborators pc
               JOIN projects p ON p.id = pc.project_id AND p.status <> ? JOIN users u ON u.id = p.owner_id
              WHERE pc.user_id = ? ORDER BY p.updated_at DESC LIMIT ' . max(1, $limit),
            ['trashed', $userId]
        );
    }

    // ---- Comments ------------------------------------------------------

    public function comments(array $project): array
    {
        return array_map(fn ($c) => $c + ['anchor' => $c['anchor'] ? json_decode($c['anchor'], true) : null], $this->db->fetchAll(
            'SELECT c.uuid, c.body, c.page_key, c.element_key, c.time_ms, c.anchor, c.resolved_at, c.created_at, u.uuid AS user_uuid, u.name AS user_name, p.uuid AS parent_uuid
               FROM project_comments c JOIN users u ON u.id = c.user_id LEFT JOIN project_comments p ON p.id = c.parent_id
              WHERE c.project_id = ? AND c.deleted_at IS NULL ORDER BY c.created_at, c.id',
            [$project['id']]
        ));
    }

    /** Anyone who can open the project (or holds a comment link) can comment, if the workspace plan allows it. */
    public function addComment(array $project, array $user, string $body, array $context = []): array
    {
        if (!$this->entitlements->value((int) $project['workspace_id'], 'collaboration.comments', false)) {
            throw new EntitlementException('Comments are not included in this workspace\'s plan.');
        }
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 5000) {
            throw ValidationException::withMessage('body', 'Write a comment (up to 5000 characters).');
        }
        $parentId = null;
        if (!empty($context['parent'])) {
            $parentId = $this->db->fetchValue('SELECT id FROM project_comments WHERE uuid = ? AND project_id = ? AND deleted_at IS NULL', [$context['parent'], $project['id']]);
            if (!$parentId) {
                throw new NotFoundException();
            }
        }
        $uuid = Uuid::v7();
        $this->db->insert('project_comments', [
            'uuid' => $uuid, 'project_id' => $project['id'], 'user_id' => $user['id'], 'parent_id' => $parentId ?: null,
            'page_key' => isset($context['page_key']) ? mb_substr((string) $context['page_key'], 0, 40) : null,
            'element_key' => isset($context['element_key']) ? mb_substr((string) $context['element_key'], 0, 40) : null,
            'time_ms' => isset($context['time_ms']) ? max(0, (int) $context['time_ms']) : null,
            'anchor' => isset($context['anchor']['x'], $context['anchor']['y']) ? ['x' => (float) $context['anchor']['x'], 'y' => (float) $context['anchor']['y']] : null,
            'body' => $body, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ((int) $project['owner_id'] !== (int) $user['id']) {
            $this->notifications->notify((int) $project['owner_id'], 'project.comment', "{$user['name']} commented on \"{$project['title']}\"", mb_substr($body, 0, 140), '/projects/' . $project['uuid'] . '/edit');
        }
        $this->activity($project, (int) $user['id'], 'project.commented', 'Commented: ' . mb_substr($body, 0, 80));
        return ['uuid' => $uuid];
    }

    public function resolveComment(array $project, array $user, string $uuid, bool $resolved): void
    {
        $c = $this->comment($project, $uuid);
        $this->db->update('project_comments', ['resolved_at' => $resolved ? now() : null, 'resolved_by' => $resolved ? $user['id'] : null, 'updated_at' => now()], ['id' => $c['id']]);
    }

    public function deleteComment(array $project, array $user, string $uuid): void
    {
        $c = $this->comment($project, $uuid);
        if ((int) $c['user_id'] !== (int) $user['id'] && !in_array($project['access'] ?? null, ['owner', 'editor'], true)) {
            throw new ForbiddenException('You can only delete your own comments.');
        }
        $this->db->update('project_comments', ['deleted_at' => now()], ['id' => $c['id']]);
    }

    public function activityFeed(array $project, int $limit = 50): array
    {
        return $this->db->fetchAll(
            'SELECT a.verb, a.summary, a.created_at, u.name AS user_name FROM activities a LEFT JOIN users u ON u.id = a.user_id
              WHERE a.project_id = ? ORDER BY a.id DESC LIMIT ' . max(1, $limit),
            [$project['id']]
        );
    }

    private function comment(array $project, string $uuid): array
    {
        $c = $this->db->fetch('SELECT * FROM project_comments WHERE uuid = ? AND project_id = ? AND deleted_at IS NULL', [$uuid, $project['id']]);
        if ($c === null) {
            throw new NotFoundException();
        }
        return $c;
    }

    private function requireManager(array $project, array $user): void
    {
        $access = $project['access'] ?? $this->authz->projectAccess((int) $user['id'], $project);
        if (!in_array($access, ['owner', 'editor'], true)) {
            throw new ForbiddenException('Only the owner or editors can change sharing.');
        }
    }

    private function activity(array $project, int $userId, string $verb, string $summary): void
    {
        $this->db->insert('activities', ['workspace_id' => $project['workspace_id'], 'project_id' => $project['id'], 'user_id' => $userId, 'verb' => $verb, 'summary' => mb_substr($summary, 0, 500), 'created_at' => now()]);
    }

    private function verb(string $role): string
    {
        return ['viewer' => 'view', 'commenter' => 'view and comment on', 'editor' => 'edit'][$role];
    }
}
