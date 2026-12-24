<?php

declare(strict_types=1);

namespace App\Services\Templates;

use App\Core\Database\Database;
use App\Core\Exceptions\ForbiddenException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Uuid;
use App\Services\AuditLogger;
use App\Services\AuthorizationService;
use App\Services\Editor\DocumentService;
use App\Services\EntitlementService;
use App\Services\ProjectService;

/**
 * Data-driven template marketplace: listing/search, versioned template documents,
 * favourites, "use template" (copy into a new project, optionally applying a brand kit)
 * and administration (create/update/publish/archive) without code changes.
 */
final class TemplateService
{
    public const TYPES = ['design', 'video', 'presentation', 'advertisement'];
    public const SORTS = ['featured', 'popular', 'recent'];

    public function __construct(
        private Database $db,
        private DocumentService $documents,
        private ProjectService $projects,
        private EntitlementService $entitlements,
        private AuthorizationService $authz,
        private AuditLogger $audit,
        private BrandKitService $brandKits,
    ) {
    }

    public function categories(): array
    {
        return $this->db->fetchAll(
            "SELECT c.id, c.name, c.slug, c.icon, COUNT(t.id) AS template_count
             FROM template_categories c
             LEFT JOIN templates t ON t.category_id = c.id AND t.status = 'published' AND t.deleted_at IS NULL
             WHERE c.is_active = 1 GROUP BY c.id ORDER BY c.sort_order, c.name"
        );
    }

    /**
     * @param array{q?: string, category?: string, type?: string, sort?: string, price?: string, favourites?: bool} $filters
     */
    public function browse(array $user, int $workspaceId, array $filters, int $page = 1, int $perPage = 24): array
    {
        $where = ["t.status = 'published'", 't.deleted_at IS NULL', '(t.workspace_id IS NULL OR t.workspace_id = ?)'];
        $params = [$workspaceId];
        if (($q = trim((string) ($filters['q'] ?? ''))) !== '') {
            $where[] = '(t.title LIKE ? OR t.description LIKE ? OR JSON_SEARCH(t.tags, \'one\', ?) IS NOT NULL)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($params, $like, $like, $q);
        }
        if (!empty($filters['category'])) {
            $where[] = 'c.slug = ?';
            $params[] = (string) $filters['category'];
        }
        if (in_array($filters['type'] ?? null, self::TYPES, true)) {
            $where[] = 't.type = ?';
            $params[] = $filters['type'];
        }
        if (($filters['price'] ?? '') === 'free') {
            $where[] = 't.is_premium = 0';
        } elseif (($filters['price'] ?? '') === 'premium') {
            $where[] = 't.is_premium = 1';
        }
        if (!empty($filters['favourites'])) {
            $where[] = 'f.user_id IS NOT NULL';
        }
        $order = match ($filters['sort'] ?? 'featured') {
            'popular' => 't.usage_count DESC, t.favourite_count DESC',
            'recent' => 't.published_at DESC',
            default => 't.is_featured DESC, t.usage_count DESC, t.published_at DESC',
        };
        $from = "FROM templates t
                 LEFT JOIN template_categories c ON c.id = t.category_id
                 LEFT JOIN favourites f ON f.entity_type = 'template' AND f.entity_id = t.id AND f.user_id = ?
                 WHERE " . implode(' AND ', $where);
        $params = [(int) $user['id'], ...$params];
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) {$from}", $params);
        $perPage = max(1, min(60, $perPage));
        $offset = (max(1, $page) - 1) * $perPage;
        $rows = $this->db->fetchAll(
            "SELECT t.*, c.name AS category_name, c.slug AS category_slug, (f.user_id IS NOT NULL) AS is_favourite {$from}
             ORDER BY {$order} LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        $canPremium = (bool) $this->entitlements->value($workspaceId, 'templates.premium', false);
        return [
            'data' => array_map(fn ($t) => $this->present($t) + ['locked' => (bool) $t['is_premium'] && !$canPremium], $rows),
            'meta' => ['page' => max(1, $page), 'per_page' => $perPage, 'total' => $total, 'pages' => (int) ceil($total / $perPage)],
        ];
    }

    public function findByUuid(string $uuid): array
    {
        $t = $this->db->fetch(
            'SELECT t.*, c.name AS category_name, c.slug AS category_slug FROM templates t LEFT JOIN template_categories c ON c.id = t.category_id WHERE t.uuid = ? AND t.deleted_at IS NULL',
            [$uuid]
        );
        if ($t === null) {
            throw new NotFoundException('Template not found.');
        }
        return $t;
    }

    /** A template a user may see: published marketplace/own-workspace templates, or any template for managers. */
    public function findVisible(string $uuid, array $user, int $workspaceId): array
    {
        $t = $this->findByUuid($uuid);
        $manager = $this->authz->userHasPermission($user, 'templates.manage');
        $ownWorkspace = $t['workspace_id'] !== null && $this->authz->workspaceRole((int) $user['id'], (int) $t['workspace_id']) !== null;
        if (!$manager && !$ownWorkspace && ($t['status'] !== 'published' || ($t['workspace_id'] !== null && (int) $t['workspace_id'] !== $workspaceId))) {
            throw new NotFoundException('Template not found.');
        }
        return $t;
    }

    public function document(array $template, ?int $versionId = null): array
    {
        $sql = $versionId !== null
            ? 'SELECT document FROM template_versions WHERE template_id = ? AND id = ?'
            : 'SELECT document FROM template_versions WHERE template_id = ? AND id = (SELECT current_version_id FROM templates WHERE id = ?)';
        $raw = $this->db->fetchValue($sql, [$template['id'], $versionId ?? $template['id']]);
        if ($raw === null || $raw === false) {
            throw new NotFoundException('Template has no published version.');
        }
        return $this->documents->upgrade(json_decode((string) $raw, true));
    }

    /** Creates a new project from the template's current version, optionally applying a brand kit. */
    public function use(array $template, array $user, int $workspaceId, ?string $title = null, ?string $brandKitUuid = null): array
    {
        if ((bool) $template['is_premium']) {
            $this->entitlements->requireEnabled($workspaceId, 'templates.premium', 'Premium templates require a paid plan.');
        }
        $doc = $this->document($template);
        $kit = null;
        if ($brandKitUuid !== null && $brandKitUuid !== '') {
            $kit = $this->brandKits->findForUser($brandKitUuid, $user);
            if ((int) $kit['workspace_id'] !== $workspaceId) {
                throw new ForbiddenException('That brand kit belongs to another workspace.');
            }
            $doc = $this->brandKits->apply($doc, $kit);
        }
        $projectType = $template['type'] === 'video' ? 'video' : $template['type'];
        $project = $this->projects->create(
            $user, $workspaceId, $projectType, $title ?: $template['title'], $template['format_preset'],
            (int) $template['width'], (int) $template['height'], $doc, (int) $template['id']
        );
        if ($kit !== null) {
            $this->db->update('projects', ['brand_kit_id' => $kit['id']], ['id' => $project['id']]);
        }
        $this->db->query('UPDATE templates SET usage_count = usage_count + 1 WHERE id = ?', [$template['id']]);
        $this->entitlements->record($workspaceId, (int) $user['id'], 'templates.used', 1, 'template', (int) $template['id']);
        return $project;
    }

    public function toggleFavourite(array $template, array $user): bool
    {
        return $this->db->transaction(function () use ($template, $user) {
            $key = ['user_id' => $user['id'], 'entity_type' => 'template', 'entity_id' => $template['id']];
            if ($this->db->fetchValue("SELECT 1 FROM favourites WHERE user_id = ? AND entity_type = 'template' AND entity_id = ?", [$user['id'], $template['id']])) {
                $this->db->delete('favourites', $key);
                $this->db->query('UPDATE templates SET favourite_count = GREATEST(favourite_count, 1) - 1 WHERE id = ?', [$template['id']]);
                return false;
            }
            $this->db->insert('favourites', $key + ['created_at' => now()]);
            $this->db->query('UPDATE templates SET favourite_count = favourite_count + 1 WHERE id = ?', [$template['id']]);
            return true;
        });
    }

    /**
     * Saves a project as a template. Marketplace templates (workspace NULL) require templates.manage;
     * otherwise the template is private to the project's workspace.
     */
    public function createFromProject(array $project, array $user, array $data): array
    {
        $marketplace = !empty($data['marketplace']);
        if ($marketplace && !$this->authz->userHasPermission($user, 'templates.manage')) {
            throw new ForbiddenException('Only template managers can publish to the marketplace.');
        }
        $doc = $this->documents->sanitize(json_decode((string) $project['document'], true), ProjectService::editorType($project['type']))['document'];
        $type = in_array($project['type'], self::TYPES, true) ? $project['type'] : 'design';
        return $this->db->transaction(function () use ($project, $user, $data, $marketplace, $doc, $type) {
            $now = now();
            $title = mb_substr(trim((string) ($data['title'] ?? '')) ?: $project['title'], 0, 200);
            $id = $this->db->insert('templates', [
                'uuid' => Uuid::v7(), 'category_id' => $this->categoryId($data['category'] ?? null),
                'workspace_id' => $marketplace ? null : $project['workspace_id'], 'type' => $type,
                'title' => $title, 'slug' => $this->uniqueSlug($title), 'description' => $data['description'] ?? null,
                'format_preset' => $project['format_preset'], 'width' => $project['width'], 'height' => $project['height'],
                'duration_ms' => $project['duration_ms'] ?: null, 'tags' => $this->tags($data['tags'] ?? []),
                'is_premium' => $marketplace && !empty($data['is_premium']) ? 1 : 0, 'is_featured' => 0,
                'status' => $marketplace ? 'draft' : 'published', 'thumbnail_path' => $project['thumbnail_path'] ?? null,
                'created_by' => $user['id'], 'published_at' => $marketplace ? null : $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->addVersion($id, $doc, (int) $user['id'], 'Created from project');
            $this->audit->log('template.created', (int) $user['id'], 'template', $id, [], ['marketplace' => $marketplace], $marketplace ? null : (int) $project['workspace_id']);
            return $this->db->fetch('SELECT * FROM templates WHERE id = ?', [$id]);
        });
    }

    /** Publishes a new version of an existing template from a project document. */
    public function newVersionFromProject(array $template, array $project, array $user, ?string $changelog): array
    {
        $this->requireManage($template, $user);
        $doc = $this->documents->sanitize(json_decode((string) $project['document'], true), ProjectService::editorType($project['type']))['document'];
        $versionId = $this->db->transaction(function () use ($template, $doc, $user, $changelog, $project) {
            $id = $this->addVersion((int) $template['id'], $doc, (int) $user['id'], $changelog);
            $this->db->update('templates', ['width' => $project['width'], 'height' => $project['height'], 'thumbnail_path' => $project['thumbnail_path'] ?? $template['thumbnail_path'], 'updated_at' => now()], ['id' => $template['id']]);
            return $id;
        });
        $this->audit->log('template.version_created', (int) $user['id'], 'template', (int) $template['id'], [], ['version_id' => $versionId]);
        return $this->findByUuid($template['uuid']);
    }

    public function update(array $template, array $user, array $data): array
    {
        $this->requireManage($template, $user);
        $fields = [];
        foreach (['title', 'description'] as $f) {
            if (array_key_exists($f, $data)) {
                $fields[$f] = $data[$f] === null ? null : mb_substr(trim((string) $data[$f]), 0, $f === 'title' ? 200 : 5000);
            }
        }
        if (array_key_exists('category', $data)) {
            $fields['category_id'] = $this->categoryId($data['category']);
        }
        if (array_key_exists('tags', $data)) {
            $fields['tags'] = $this->tags($data['tags']);
        }
        foreach (['is_premium', 'is_featured'] as $f) {
            if (array_key_exists($f, $data)) {
                if ($template['workspace_id'] !== null) {
                    throw new ForbiddenException('Only marketplace templates can be premium or featured.');
                }
                $fields[$f] = (bool) $data[$f] ? 1 : 0;
            }
        }
        if (array_key_exists('status', $data)) {
            if (!in_array($data['status'], ['draft', 'published', 'archived'], true)) {
                throw ValidationException::withMessage('status', 'Invalid status.');
            }
            $fields['status'] = $data['status'];
            if ($data['status'] === 'published' && $template['published_at'] === null) {
                $fields['published_at'] = now();
            }
        }
        if ($fields !== []) {
            $fields['updated_at'] = now();
            $this->db->update('templates', $fields, ['id' => $template['id']]);
            $this->audit->log('template.updated', (int) $user['id'], 'template', (int) $template['id'], [], array_keys($fields));
        }
        return $this->findByUuid($template['uuid']);
    }

    public function delete(array $template, array $user): void
    {
        $this->requireManage($template, $user);
        $this->db->update('templates', ['deleted_at' => now(), 'status' => 'archived'], ['id' => $template['id']]);
        $this->audit->log('template.deleted', (int) $user['id'], 'template', (int) $template['id']);
    }

    public function versions(array $template): array
    {
        return $this->db->fetchAll(
            'SELECT v.id, v.version_number, v.schema_version, v.changelog, v.created_at, u.name AS author, (v.id = ?) AS is_current
             FROM template_versions v LEFT JOIN users u ON u.id = v.created_by WHERE v.template_id = ? ORDER BY v.version_number DESC',
            [$template['current_version_id'], $template['id']]
        );
    }

    public function rollback(array $template, array $user, int $versionId): array
    {
        $this->requireManage($template, $user);
        if (!$this->db->fetchValue('SELECT 1 FROM template_versions WHERE id = ? AND template_id = ?', [$versionId, $template['id']])) {
            throw new NotFoundException('Version not found.');
        }
        $this->db->update('templates', ['current_version_id' => $versionId, 'updated_at' => now()], ['id' => $template['id']]);
        $this->audit->log('template.rollback', (int) $user['id'], 'template', (int) $template['id'], [], ['version_id' => $versionId]);
        return $this->findByUuid($template['uuid']);
    }

    /** Admin listing (all statuses). */
    public function adminList(array $filters = []): array
    {
        $where = ['t.deleted_at IS NULL'];
        $params = [];
        if (in_array($filters['status'] ?? null, ['draft', 'published', 'archived'], true)) {
            $where[] = 't.status = ?';
            $params[] = $filters['status'];
        }
        if (!empty($filters['scope']) && $filters['scope'] === 'marketplace') {
            $where[] = 't.workspace_id IS NULL';
        }
        $rows = $this->db->fetchAll(
            'SELECT t.*, c.name AS category_name, c.slug AS category_slug, w.name AS workspace_name FROM templates t
             LEFT JOIN template_categories c ON c.id = t.category_id LEFT JOIN workspaces w ON w.id = t.workspace_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY t.updated_at DESC LIMIT 200',
            $params
        );
        return array_map(fn ($t) => $this->present($t) + ['workspace_name' => $t['workspace_name']], $rows);
    }

    public function canManage(array $template, array $user): bool
    {
        if ($this->authz->userHasPermission($user, 'templates.manage')) {
            return true;
        }
        if ($template['workspace_id'] === null) {
            return false;
        }
        $role = $this->authz->workspaceRole((int) $user['id'], (int) $template['workspace_id']);
        return in_array($role, ['owner', 'admin'], true) || ($role === 'editor' && (int) $template['created_by'] === (int) $user['id']);
    }

    public function present(array $t): array
    {
        return [
            'uuid' => $t['uuid'], 'type' => $t['type'], 'title' => $t['title'], 'slug' => $t['slug'], 'description' => $t['description'],
            'category' => $t['category_slug'] ?? null, 'category_name' => $t['category_name'] ?? null,
            'width' => (int) $t['width'], 'height' => (int) $t['height'], 'duration_ms' => $t['duration_ms'] !== null ? (int) $t['duration_ms'] : null,
            'format_preset' => $t['format_preset'], 'tags' => is_string($t['tags']) ? (json_decode($t['tags'], true) ?: []) : ($t['tags'] ?? []),
            'is_premium' => (bool) $t['is_premium'], 'is_featured' => (bool) $t['is_featured'], 'status' => $t['status'],
            'scope' => $t['workspace_id'] === null ? 'marketplace' : 'workspace',
            'usage_count' => (int) $t['usage_count'], 'favourite_count' => (int) $t['favourite_count'],
            'is_favourite' => (bool) ($t['is_favourite'] ?? false),
            'thumbnail_url' => $t['thumbnail_path'] ? '/templates/' . $t['uuid'] . '/thumbnail' : null,
            'published_at' => $t['published_at'], 'updated_at' => $t['updated_at'],
        ];
    }

    private function requireManage(array $template, array $user): void
    {
        if (!$this->canManage($template, $user)) {
            throw new ForbiddenException('You cannot manage this template.');
        }
    }

    private function addVersion(int $templateId, array $doc, int $userId, ?string $changelog): int
    {
        $next = (int) $this->db->fetchValue('SELECT COALESCE(MAX(version_number), 0) + 1 FROM template_versions WHERE template_id = ?', [$templateId]);
        $id = $this->db->insert('template_versions', [
            'template_id' => $templateId, 'version_number' => $next, 'schema_version' => $this->documents->currentVersion(),
            'document' => $doc, 'changelog' => $changelog !== null ? mb_substr($changelog, 0, 500) : null, 'created_by' => $userId, 'created_at' => now(),
        ]);
        $this->db->update('templates', ['current_version_id' => $id, 'duration_ms' => isset($doc['duration_ms']) ? (int) $doc['duration_ms'] : null], ['id' => $templateId]);
        return $id;
    }

    private function categoryId(mixed $slug): ?int
    {
        if ($slug === null || $slug === '') {
            return null;
        }
        $id = $this->db->fetchValue('SELECT id FROM template_categories WHERE slug = ? AND is_active = 1', [(string) $slug]);
        if (!$id) {
            throw ValidationException::withMessage('category', 'Unknown category.');
        }
        return (int) $id;
    }

    private function tags(mixed $tags): array
    {
        $tags = is_string($tags) ? explode(',', $tags) : (array) $tags;
        return array_values(array_slice(array_unique(array_filter(array_map(fn ($t) => mb_strtolower(mb_substr(trim((string) $t), 0, 40)), $tags))), 0, 20));
    }

    private function uniqueSlug(string $title): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($title)), '-') ?: 'template';
        $base = substr($base, 0, 200);
        $slug = $base;
        for ($i = 2; $this->db->fetchValue('SELECT 1 FROM templates WHERE slug = ?', [$slug]); $i++) {
            $slug = $base . '-' . $i;
        }
        return $slug;
    }
}
