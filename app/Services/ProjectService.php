<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database\Database;
use App\Core\Exceptions\ConflictException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Uuid;
use App\Services\Editor\DocumentService;

/**
 * Project lifecycle and reliable document persistence.
 * Saves use optimistic concurrency on projects.revision; automatic version
 * snapshots are taken at most every N minutes plus on every manual save.
 */
final class ProjectService
{
    public const TYPES = ['design', 'video', 'presentation', 'advertisement'];

    public function __construct(
        private Database $db,
        private DocumentService $documents,
        private AuthorizationService $authz,
        private EntitlementService $entitlements,
        private SettingsService $settings,
        private AuditLogger $audit,
    ) {
    }

    public static function editorType(string $projectType): string
    {
        return $projectType === 'video' ? 'video' : 'design';
    }

    public function create(array $user, int $workspaceId, string $type, string $title, ?string $preset, ?int $width = null, ?int $height = null, ?array $document = null, ?int $templateId = null): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'editor');
        if (!in_array($type, self::TYPES, true)) {
            throw ValidationException::withMessage('type', 'Unknown project type.');
        }
        $count = (int) $this->db->fetchValue("SELECT COUNT(*) FROM projects WHERE workspace_id = ? AND status <> 'trashed'", [$workspaceId]);
        $this->entitlements->requireWithin($workspaceId, 'projects.max', $count, 1, 'You have reached the project limit of your plan.');

        $presets = (array) config('editor.presets', []);
        if ($preset !== null && isset($presets[$preset])) {
            [, , $width, $height] = $presets[$preset];
        } else {
            $preset = 'custom';
            if ($width === null || $height === null || $width < 16 || $height < 16 || $width > 8192 || $height > 8192) {
                throw ValidationException::withMessage('width', 'Custom dimensions must be between 16 and 8192 pixels.');
            }
        }
        $editorType = self::editorType($type);
        $fps = 30.0;
        if ($document !== null) {
            $document = $this->documents->sanitize($document, $editorType)['document'];
            $document['canvas']['width'] = $width = (int) $document['canvas']['width'];
            $document['canvas']['height'] = $height = (int) $document['canvas']['height'];
        } else {
            $document = $this->documents->blank($editorType, (int) $width, (int) $height, $fps);
        }

        return $this->db->transaction(function () use ($user, $workspaceId, $type, $title, $preset, $width, $height, $document, $fps, $templateId) {
            $now = now();
            $id = $this->db->insert('projects', [
                'uuid' => Uuid::v7(), 'workspace_id' => $workspaceId, 'owner_id' => $user['id'], 'type' => $type,
                'title' => mb_substr(trim($title) ?: 'Untitled ' . $type, 0, 200), 'format_preset' => $preset,
                'width' => $width, 'height' => $height, 'fps' => $type === 'video' ? $fps : null,
                'duration_ms' => (int) ($document['duration_ms'] ?? 0), 'schema_version' => $this->documents->currentVersion(),
                'document' => $document, 'revision' => 1, 'visibility' => 'private', 'status' => 'active',
                'template_id' => $templateId, 'last_edited_by' => $user['id'], 'last_opened_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->syncPages($id, $document);
            $this->snapshot($id, 1, $document, 'manual', 'Created', (int) $user['id']);
            $this->activity($workspaceId, $id, (int) $user['id'], 'project.created', 'Created "' . $title . '"');
            $this->audit->log('project.created', (int) $user['id'], 'project', $id, [], ['type' => $type], $workspaceId);
            return $this->findById($id);
        });
    }

    public function findById(int $id): array
    {
        $p = $this->db->fetch('SELECT * FROM projects WHERE id = ?', [$id]);
        if ($p === null) {
            throw new NotFoundException();
        }
        return $p;
    }

    /** Loads a project by UUID and enforces access. Returns project + 'access'. */
    public function findForUser(string $uuid, array $user, string $minimum = 'viewer'): array
    {
        if (!Uuid::isValid($uuid)) {
            throw new NotFoundException();
        }
        $p = $this->db->fetch('SELECT * FROM projects WHERE uuid = ?', [$uuid]);
        if ($p === null) {
            throw new NotFoundException();
        }
        $p['access'] = $this->authz->requireProjectAccess((int) $user['id'], $p, $minimum);
        return $p;
    }

    /** @return array{items: list<array>, total: int} */
    public function list(array $user, int $workspaceId, array $filters, int $page = 1, int $perPage = 24): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId);
        $where = ['p.workspace_id = :ws', "(p.visibility <> 'private' OR p.owner_id = :uid OR EXISTS (SELECT 1 FROM project_collaborators pc WHERE pc.project_id = p.id AND pc.user_id = :uid2))"];
        $params = ['ws' => $workspaceId, 'uid' => $user['id'], 'uid2' => $user['id'], 'fuid' => $user['id']];
        $status = $filters['status'] ?? 'active';
        $where[] = 'p.status = :status';
        $params['status'] = in_array($status, ['active', 'archived', 'trashed'], true) ? $status : 'active';
        if (!empty($filters['type']) && in_array($filters['type'], self::TYPES, true)) {
            $where[] = 'p.type = :type';
            $params['type'] = $filters['type'];
        }
        if (!empty($filters['q'])) {
            $where[] = 'p.title LIKE :q';
            $params['q'] = '%' . addcslashes((string) $filters['q'], '%_\\') . '%';
        }
        if (!empty($filters['favourites'])) {
            $where[] = "EXISTS (SELECT 1 FROM favourites f2 WHERE f2.user_id = :fuid2 AND f2.entity_type = 'project' AND f2.entity_id = p.id)";
            $params['fuid2'] = $user['id'];
        }
        if (!empty($filters['shared'])) {
            $where[] = 'p.owner_id <> :suid';
            $params['suid'] = $user['id'];
        }
        $sort = match ($filters['sort'] ?? 'updated') {
            'title' => 'p.title ASC',
            'created' => 'p.created_at DESC',
            default => 'p.updated_at DESC',
        };
        $sqlWhere = implode(' AND ', $where);
        $countParams = $params;
        unset($countParams['fuid']);
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM projects p WHERE {$sqlWhere}", $countParams);
        $offset = max(0, ($page - 1) * $perPage);
        $items = $this->db->fetchAll(
            "SELECT p.id, p.uuid, p.type, p.title, p.format_preset, p.width, p.height, p.duration_ms, p.thumbnail_path, p.visibility, p.status,
                    p.owner_id, p.updated_at, p.created_at, u.name AS owner_name,
                    EXISTS (SELECT 1 FROM favourites f WHERE f.user_id = :fuid AND f.entity_type = 'project' AND f.entity_id = p.id) AS is_favourite
               FROM projects p JOIN users u ON u.id = p.owner_id
              WHERE {$sqlWhere} ORDER BY {$sort} LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        return ['items' => $items, 'total' => $total];
    }

    /**
     * Persists a document with optimistic concurrency.
     *
     * @return array{revision:int, saved_at:string, version_created:bool}
     */
    public function saveDocument(array $project, array $user, array $document, int $baseRevision, bool $manual = false, ?string $label = null): array
    {
        if ($project['access'] === 'viewer') {
            throw new \App\Core\Exceptions\ForbiddenException();
        }
        $editorType = self::editorType($project['type']);
        $result = $this->documents->sanitize($document, $editorType);
        $doc = $result['document'];
        $this->verifyAssets((int) $project['workspace_id'], $result['asset_ids']);

        return $this->db->transaction(function () use ($project, $user, $doc, $baseRevision, $manual, $label) {
            $current = $this->db->fetch('SELECT revision FROM projects WHERE id = ? FOR UPDATE', [$project['id']]);
            if ((int) $current['revision'] !== $baseRevision) {
                throw new ConflictException('This project was changed in another tab or by a collaborator. Reload to get the latest version.');
            }
            $revision = $baseRevision + 1;
            $now = now();
            $this->db->update('projects', [
                'document' => $doc, 'revision' => $revision, 'schema_version' => $doc['version'],
                'width' => $doc['canvas']['width'], 'height' => $doc['canvas']['height'],
                'duration_ms' => (int) ($doc['duration_ms'] ?? 0), 'last_edited_by' => $user['id'], 'updated_at' => $now,
            ], ['id' => $project['id']]);
            $this->syncPages((int) $project['id'], $doc);
            $this->syncProjectAssets((int) $project['id'], (int) $project['workspace_id'], array_keys($doc['assets']));

            $versionCreated = false;
            $minutes = (int) $this->settings->get('editor.version_snapshot_minutes', 10);
            $last = $this->db->fetchValue('SELECT MAX(created_at) FROM project_versions WHERE project_id = ?', [$project['id']]);
            if ($manual || $last === null || strtotime($last . ' UTC') < time() - $minutes * 60) {
                $this->snapshot((int) $project['id'], $revision, $doc, $manual ? 'manual' : 'autosave', $label, (int) $user['id']);
                $versionCreated = true;
            }
            return ['revision' => $revision, 'saved_at' => $now, 'version_created' => $versionCreated];
        });
    }

    public function update(array $project, array $user, array $data): array
    {
        $allowed = array_intersect_key($data, array_flip(['title', 'description', 'visibility', 'brand_kit_id']));
        if (isset($allowed['visibility']) && !in_array($allowed['visibility'], ['private', 'workspace', 'public'], true)) {
            throw ValidationException::withMessage('visibility', 'Invalid visibility.');
        }
        if (isset($allowed['visibility']) && $project['access'] !== 'owner') {
            throw new \App\Core\Exceptions\ForbiddenException('Only the owner can change visibility.');
        }
        if ($allowed === []) {
            return $project;
        }
        $allowed['updated_at'] = now();
        $this->db->update('projects', $allowed, ['id' => $project['id']]);
        $this->audit->log('project.updated', (int) $user['id'], 'project', (int) $project['id'], array_intersect_key($project, $allowed), $allowed, (int) $project['workspace_id']);
        return $this->findById((int) $project['id']) + ['access' => $project['access']];
    }

    public function duplicate(array $project, array $user, ?int $targetWorkspaceId = null): array
    {
        $ws = $targetWorkspaceId ?? (int) $project['workspace_id'];
        $doc = json_decode((string) $project['document'], true);
        $copy = $this->create($user, $ws, $project['type'], $project['title'] . ' (copy)', $project['format_preset'] === 'custom' ? null : $project['format_preset'], (int) $project['width'], (int) $project['height'], $doc);
        if ($project['thumbnail_path']) {
            $this->db->update('projects', ['thumbnail_path' => $project['thumbnail_path']], ['id' => $copy['id']]);
        }
        return $copy;
    }

    public function trash(array $project, array $user): void
    {
        $this->requireOwnerOrWorkspaceAdmin($project, $user);
        $this->db->update('projects', ['status' => 'trashed', 'trashed_at' => now(), 'updated_at' => now()], ['id' => $project['id']]);
        $this->audit->log('project.trashed', (int) $user['id'], 'project', (int) $project['id'], [], [], (int) $project['workspace_id']);
    }

    public function restore(array $project, array $user): void
    {
        $this->requireOwnerOrWorkspaceAdmin($project, $user);
        $this->db->update('projects', ['status' => 'active', 'trashed_at' => null, 'updated_at' => now()], ['id' => $project['id']]);
        $this->audit->log('project.restored', (int) $user['id'], 'project', (int) $project['id'], [], [], (int) $project['workspace_id']);
    }

    public function destroy(array $project, array $user): void
    {
        $this->requireOwnerOrWorkspaceAdmin($project, $user);
        if ($project['status'] !== 'trashed') {
            throw ValidationException::withMessage('project', 'Move the project to trash before deleting it permanently.');
        }
        $this->db->transaction(function () use ($project) {
            $this->db->query("DELETE FROM favourites WHERE entity_type = 'project' AND entity_id = ?", [$project['id']]);
            $this->db->delete('projects', ['id' => $project['id']]);
        });
        $this->audit->log('project.deleted', (int) $user['id'], 'project', (int) $project['id'], ['title' => $project['title']], [], (int) $project['workspace_id']);
    }

    public function toggleFavourite(array $project, array $user): bool
    {
        $exists = $this->db->fetchValue("SELECT 1 FROM favourites WHERE user_id = ? AND entity_type = 'project' AND entity_id = ?", [$user['id'], $project['id']]);
        if ($exists) {
            $this->db->query("DELETE FROM favourites WHERE user_id = ? AND entity_type = 'project' AND entity_id = ?", [$user['id'], $project['id']]);
            return false;
        }
        $this->db->insert('favourites', ['user_id' => $user['id'], 'entity_type' => 'project', 'entity_id' => $project['id'], 'created_at' => now()]);
        return true;
    }

    public function versions(array $project): array
    {
        return $this->db->fetchAll(
            'SELECT v.id, v.version_number, v.revision, v.reason, v.label, v.size_bytes, v.created_at, u.name AS author
               FROM project_versions v LEFT JOIN users u ON u.id = v.created_by WHERE v.project_id = ? ORDER BY v.version_number DESC LIMIT 100',
            [$project['id']]
        );
    }

    public function restoreVersion(array $project, array $user, int $versionId): array
    {
        $v = $this->db->fetch('SELECT * FROM project_versions WHERE id = ? AND project_id = ?', [$versionId, $project['id']]);
        if ($v === null) {
            throw new NotFoundException();
        }
        $doc = $this->documents->upgrade(json_decode((string) $v['document'], true));
        $this->snapshot((int) $project['id'], (int) $project['revision'], json_decode((string) $project['document'], true), 'pre_migration', 'Before restoring v' . $v['version_number'], (int) $user['id']);
        $res = $this->saveDocument($project, $user, $doc, (int) $project['revision'], false);
        $this->snapshot((int) $project['id'], $res['revision'], $doc, 'restore', 'Restored v' . $v['version_number'], (int) $user['id']);
        return $res;
    }

    /** Opens a project for editing: upgrades legacy documents transparently. */
    public function openDocument(array $project, array $user): array
    {
        $doc = json_decode((string) $project['document'], true) ?: $this->documents->blank(self::editorType($project['type']), (int) $project['width'], (int) $project['height']);
        if ((int) ($doc['version'] ?? 1) < $this->documents->currentVersion()) {
            $this->snapshot((int) $project['id'], (int) $project['revision'], $doc, 'pre_migration', 'Before format upgrade', (int) $user['id']);
            $doc = $this->documents->upgrade($doc);
        }
        $this->db->update('projects', ['last_opened_at' => now()], ['id' => $project['id']]);
        return $doc;
    }

    public function setThumbnail(int $projectId, string $path): void
    {
        $this->db->update('projects', ['thumbnail_path' => $path], ['id' => $projectId]);
    }

    public function recent(array $user, int $workspaceId, int $limit = 8): array
    {
        return $this->list($user, $workspaceId, ['sort' => 'updated'], 1, $limit)['items'];
    }

    private function requireOwnerOrWorkspaceAdmin(array $project, array $user): void
    {
        if ((int) $project['owner_id'] === (int) $user['id']) {
            return;
        }
        $this->authz->requireWorkspaceRole((int) $user['id'], (int) $project['workspace_id'], 'admin');
    }

    /** Ensures every referenced asset belongs to the project's workspace (or the shared library). */
    private function verifyAssets(int $workspaceId, array $uuids): void
    {
        if ($uuids === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($uuids), '?'));
        $found = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM media_assets WHERE uuid IN ({$placeholders}) AND deleted_at IS NULL AND (workspace_id = ? OR source = 'library')",
            [...$uuids, $workspaceId]
        );
        $found += (int) $this->db->fetchValue("SELECT COUNT(*) FROM audio_assets WHERE uuid IN ({$placeholders}) AND is_active = 1", $uuids);
        if ($found < count($uuids)) {
            throw ValidationException::withMessage('document', 'The document references media that is not available in this workspace.');
        }
    }

    private function syncProjectAssets(int $projectId, int $workspaceId, array $uuids): void
    {
        $this->db->delete('project_assets', ['project_id' => $projectId]);
        if ($uuids === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($uuids), '?'));
        $this->db->query(
            "INSERT IGNORE INTO project_assets (project_id, media_asset_id, added_at) SELECT ?, id, ? FROM media_assets WHERE uuid IN ({$placeholders}) AND (workspace_id = ? OR source = 'library')",
            [$projectId, now(), ...$uuids, $workspaceId]
        );
    }

    private function syncPages(int $projectId, array $doc): void
    {
        if (!isset($doc['pages'])) {
            return;
        }
        $keep = [];
        foreach ($doc['pages'] as $i => $page) {
            $keep[] = $page['id'];
            $this->db->query(
                'INSERT INTO project_pages (project_id, page_key, position, name, content, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE position = VALUES(position), name = VALUES(name), content = VALUES(content), updated_at = VALUES(updated_at)',
                [$projectId, $page['id'], $i, $page['name'], json_encode($page), now(), now()]
            );
        }
        $placeholders = implode(',', array_fill(0, count($keep), '?'));
        $this->db->query("DELETE FROM project_pages WHERE project_id = ? AND page_key NOT IN ({$placeholders})", [$projectId, ...$keep]);
    }

    private function snapshot(int $projectId, int $revision, array $doc, string $reason, ?string $label, int $userId): void
    {
        $json = json_encode($doc);
        $next = (int) $this->db->fetchValue('SELECT COALESCE(MAX(version_number), 0) + 1 FROM project_versions WHERE project_id = ?', [$projectId]);
        $this->db->insert('project_versions', [
            'project_id' => $projectId, 'version_number' => $next, 'revision' => $revision, 'schema_version' => (int) ($doc['version'] ?? 1),
            'reason' => $reason, 'label' => $label, 'document' => $json, 'size_bytes' => strlen((string) $json), 'created_by' => $userId, 'created_at' => now(),
        ]);
    }

    private function activity(int $workspaceId, ?int $projectId, int $userId, string $verb, string $summary): void
    {
        $this->db->insert('activities', ['workspace_id' => $workspaceId, 'project_id' => $projectId, 'user_id' => $userId, 'verb' => $verb, 'summary' => mb_substr($summary, 0, 500), 'created_at' => now()]);
    }
}
