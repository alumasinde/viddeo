<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Core\Database\Database;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Queue\Queue;
use App\Core\Storage\StorageManager;
use App\Core\Support\Uuid;
use App\Jobs\ProcessMediaJob;
use App\Services\AuditLogger;
use App\Services\AuthorizationService;
use App\Services\EntitlementService;
use App\Services\WorkspaceService;

/**
 * Secure media ingestion: direct and chunked/resumable uploads, server-side
 * MIME detection (client MIME/extension never trusted), size + quota
 * enforcement, randomised storage names and background processing.
 */
final class MediaService
{
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/svg+xml' => 'svg',
        'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov', 'video/x-matroska' => 'mkv', 'video/x-msvideo' => 'avi',
        'audio/mpeg' => 'mp3', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/ogg' => 'ogg', 'audio/webm' => 'weba', 'audio/aac' => 'aac',
        'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a', 'audio/flac' => 'flac',
        'font/ttf' => 'ttf', 'font/otf' => 'otf', 'font/woff' => 'woff', 'font/woff2' => 'woff2', 'application/font-sfnt' => 'ttf',
        'application/x-font-ttf' => 'ttf', 'application/vnd.ms-opentype' => 'otf',
    ];

    public function __construct(
        private Database $db,
        private StorageManager $storage,
        private Queue $queue,
        private AuthorizationService $authz,
        private EntitlementService $entitlements,
        private WorkspaceService $workspaces,
        private AuditLogger $audit,
    ) {
    }

    /** Direct (single request) upload of a PHP $_FILES entry. */
    public function upload(array $user, int $workspaceId, array $file, ?string $folderUuid = null, string $source = 'upload'): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'editor');
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw ValidationException::withMessage('file', $this->uploadErrorMessage((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE)));
        }
        if (!is_uploaded_file($file['tmp_name']) && PHP_SAPI !== 'cli') {
            throw ValidationException::withMessage('file', 'Invalid upload.');
        }
        $tmp = $this->storage->temporary()->localPath('incoming/' . Uuid::v7());
        @mkdir(dirname($tmp), 0775, true);
        if (PHP_SAPI === 'cli' ? !copy($file['tmp_name'], $tmp) : !move_uploaded_file($file['tmp_name'], $tmp)) {
            throw new \RuntimeException('Could not store upload.');
        }
        return $this->ingest($user, $workspaceId, $tmp, (string) ($file['name'] ?? 'upload'), $folderUuid, $source);
    }

    public function startChunked(array $user, int $workspaceId, string $name, int $totalBytes, ?string $folderUuid = null): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'editor');
        $this->assertSizeAllowed($workspaceId, $totalBytes);
        $chunk = (int) config('storage.uploads.chunk_size', 5242880);
        $uuid = Uuid::v7();
        $folderId = $folderUuid ? $this->folderId($workspaceId, $folderUuid) : null;
        $this->db->insert('upload_sessions', [
            'uuid' => $uuid, 'user_id' => $user['id'], 'workspace_id' => $workspaceId, 'folder_id' => $folderId,
            'original_name' => $this->cleanName($name), 'declared_mime' => null, 'total_bytes' => $totalBytes, 'chunk_size' => $chunk,
            'total_chunks' => max(1, (int) ceil($totalBytes / $chunk)), 'received_chunks' => [], 'received_bytes' => 0,
            'temp_path' => 'chunks/' . $uuid, 'status' => 'uploading',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600 * (int) config('storage.uploads.session_ttl_hours', 24)),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return $this->uploadStatus($user, $uuid);
    }

    public function uploadStatus(array $user, string $uuid): array
    {
        $s = $this->session($user, $uuid);
        return [
            'upload_id' => $s['uuid'], 'chunk_size' => (int) $s['chunk_size'], 'total_chunks' => (int) $s['total_chunks'],
            'received_chunks' => array_map('intval', json_decode((string) $s['received_chunks'], true) ?: []),
            'received_bytes' => (int) $s['received_bytes'], 'status' => $s['status'],
        ];
    }

    /** Stores one chunk. Idempotent per index so clients can safely retry. */
    public function putChunk(array $user, string $uuid, int $index, string $data): array
    {
        $s = $this->session($user, $uuid);
        if ($s['status'] !== 'uploading') {
            throw ValidationException::withMessage('upload', 'Upload is not in progress.');
        }
        if ($index < 0 || $index >= (int) $s['total_chunks']) {
            throw ValidationException::withMessage('chunk', 'Invalid chunk index.');
        }
        $expected = $index === (int) $s['total_chunks'] - 1 ? (int) $s['total_bytes'] - $index * (int) $s['chunk_size'] : (int) $s['chunk_size'];
        if (strlen($data) !== $expected) {
            throw ValidationException::withMessage('chunk', 'Chunk size mismatch.');
        }
        $tmp = $this->storage->temporary();
        $tmp->put($s['temp_path'] . '/' . $index . '.part', $data);
        $this->db->transaction(function () use ($s, $index, $expected) {
            $row = $this->db->fetch('SELECT received_chunks, received_bytes FROM upload_sessions WHERE id = ? FOR UPDATE', [$s['id']]);
            $received = json_decode((string) $row['received_chunks'], true) ?: [];
            if (!in_array($index, $received, true)) {
                $received[] = $index;
                sort($received);
                $this->db->update('upload_sessions', ['received_chunks' => $received, 'received_bytes' => (int) $row['received_bytes'] + $expected, 'updated_at' => now()], ['id' => $s['id']]);
            }
        });
        return $this->uploadStatus($user, $uuid);
    }

    public function completeChunked(array $user, string $uuid): array
    {
        $s = $this->session($user, $uuid);
        $received = json_decode((string) $s['received_chunks'], true) ?: [];
        if (count($received) !== (int) $s['total_chunks']) {
            throw ValidationException::withMessage('upload', 'Upload is incomplete.');
        }
        $tmp = $this->storage->temporary();
        $target = $tmp->localPath('incoming/' . Uuid::v7());
        @mkdir(dirname($target), 0775, true);
        $out = fopen($target, 'wb');
        for ($i = 0; $i < (int) $s['total_chunks']; $i++) {
            $in = fopen($tmp->localPath($s['temp_path'] . '/' . $i . '.part'), 'rb');
            stream_copy_to_stream($in, $out);
            fclose($in);
        }
        fclose($out);
        $tmp->deleteDirectory($s['temp_path']);
        $folderUuid = $s['folder_id'] ? $this->db->fetchValue('SELECT uuid FROM media_folders WHERE id = ?', [$s['folder_id']]) : null;
        try {
            $asset = $this->ingest($user, (int) $s['workspace_id'], $target, $s['original_name'], $folderUuid ?: null);
            $this->db->update('upload_sessions', ['status' => 'completed', 'media_asset_id' => $asset['id'], 'updated_at' => now()], ['id' => $s['id']]);
            return $asset;
        } catch (\Throwable $e) {
            $this->db->update('upload_sessions', ['status' => 'failed', 'updated_at' => now()], ['id' => $s['id']]);
            throw $e;
        }
    }

    /** Validates a local temporary file and turns it into a media asset. */
    public function ingest(array $user, int $workspaceId, string $localFile, string $originalName, ?string $folderUuid = null, string $source = 'upload'): array
    {
        try {
            $size = (int) filesize($localFile);
            $this->assertSizeAllowed($workspaceId, $size);
            $mime = $this->detectMime($localFile);
            $kind = $this->kindFor($mime);
            if ($kind === null) {
                throw ValidationException::withMessage('file', 'This file type is not supported.');
            }
            if ($mime === 'image/svg+xml') {
                $this->assertSafeSvg($localFile);
            }
            $folderId = $folderUuid ? $this->folderId($workspaceId, $folderUuid) : null;
            $ext = self::EXTENSIONS[$mime];
            $uuid = Uuid::v7();
            $wsUuid = (string) $this->db->fetchValue('SELECT uuid FROM workspaces WHERE id = ?', [$workspaceId]);
            $path = sprintf('%s/%s/%s.%s', $wsUuid, gmdate('Y/m'), $uuid, $ext);
            $checksum = hash_file('sha256', $localFile);
            $dims = $kind === 'image' && $mime !== 'image/svg+xml' ? @getimagesize($localFile) : false;
            $this->storage->disk('uploads')->putFile($path, $localFile, true);
            $id = $this->db->insert('media_assets', [
                'uuid' => $uuid, 'workspace_id' => $workspaceId, 'folder_id' => $folderId, 'uploaded_by' => $user['id'], 'kind' => $kind,
                'source' => $source, 'original_name' => $this->cleanName($originalName), 'storage_disk' => 'uploads', 'storage_path' => $path,
                'mime_type' => $mime, 'extension' => $ext, 'size_bytes' => $size, 'checksum_sha256' => $checksum,
                'width' => $dims ? $dims[0] : null, 'height' => $dims ? $dims[1] : null, 'status' => 'processing', 'tags' => [],
                'is_shared' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->workspaces->adjustStorage($workspaceId, $size);
            $this->entitlements->record($workspaceId, (int) $user['id'], 'storage.upload_bytes', $size, 'media_asset', $id);
            $this->queue->push(ProcessMediaJob::class, ['media_asset_id' => $id], 'media', 0, 50);
            $this->audit->log('media.uploaded', (int) $user['id'], 'media_asset', $id, [], ['kind' => $kind, 'size' => $size], $workspaceId);
            return $this->db->fetch('SELECT * FROM media_assets WHERE id = ?', [$id]);
        } finally {
            if (is_file($localFile)) {
                @unlink($localFile);
            }
        }
    }

    public function list(array $user, int $workspaceId, array $filters, int $page = 1, int $perPage = 40): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId);
        $where = ['m.workspace_id = :ws', 'm.deleted_at IS NULL'];
        $params = ['ws' => $workspaceId];
        if (!empty($filters['kind']) && in_array($filters['kind'], ['image', 'video', 'audio', 'font', 'document'], true)) {
            $where[] = 'm.kind = :kind';
            $params['kind'] = $filters['kind'];
        }
        if (!empty($filters['q'])) {
            $where[] = 'm.original_name LIKE :q';
            $params['q'] = '%' . addcslashes((string) $filters['q'], '%_\\') . '%';
        }
        if (!empty($filters['folder'])) {
            $where[] = 'm.folder_id = :folder';
            $params['folder'] = $this->folderId($workspaceId, (string) $filters['folder']);
        }
        $sql = implode(' AND ', $where);
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM media_assets m WHERE {$sql}", $params);
        $offset = max(0, ($page - 1) * $perPage);
        $items = $this->db->fetchAll(
            "SELECT m.uuid, m.kind, m.original_name, m.mime_type, m.size_bytes, m.width, m.height, m.duration_ms, m.status, m.processing_error,
                    m.thumbnail_path IS NOT NULL AS has_thumbnail, m.proxy_path IS NOT NULL AS has_proxy, m.waveform_path IS NOT NULL AS has_waveform, m.created_at
               FROM media_assets m WHERE {$sql} ORDER BY m.id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        return ['items' => array_map([$this, 'present'], $items), 'total' => $total];
    }

    public function present(array $m): array
    {
        $base = '/media/' . $m['uuid'];
        return [
            'uuid' => $m['uuid'], 'kind' => $m['kind'], 'name' => $m['original_name'], 'mime' => $m['mime_type'], 'size' => (int) $m['size_bytes'],
            'width' => $m['width'] !== null ? (int) $m['width'] : null, 'height' => $m['height'] !== null ? (int) $m['height'] : null,
            'duration_ms' => $m['duration_ms'] !== null ? (int) $m['duration_ms'] : null, 'status' => $m['status'],
            'error' => $m['processing_error'] ?? null, 'created_at' => $m['created_at'],
            'url' => $base . '/file',
            'thumbnail_url' => !empty($m['has_thumbnail'] ?? $m['thumbnail_path'] ?? null) ? $base . '/thumbnail' : ($m['kind'] === 'image' ? $base . '/file' : null),
            'preview_url' => !empty($m['has_proxy'] ?? $m['proxy_path'] ?? null) ? $base . '/proxy' : $base . '/file',
            'waveform_url' => !empty($m['has_waveform'] ?? $m['waveform_path'] ?? null) ? $base . '/waveform' : null,
        ];
    }

    /** Finds an asset the user may read (workspace member or platform library). */
    public function findForUser(string $uuid, array $user): array
    {
        if (!Uuid::isValid($uuid)) {
            throw new NotFoundException();
        }
        $m = $this->db->fetch('SELECT * FROM media_assets WHERE uuid = ? AND deleted_at IS NULL', [$uuid]);
        if ($m === null) {
            throw new NotFoundException();
        }
        if ($m['source'] !== 'library' && ($m['workspace_id'] === null || $this->authz->workspaceRole((int) $user['id'], (int) $m['workspace_id']) === null)) {
            // Also allow collaborators of a project that uses the asset.
            $viaProject = $this->db->fetchValue(
                'SELECT 1 FROM project_assets pa JOIN project_collaborators pc ON pc.project_id = pa.project_id WHERE pa.media_asset_id = ? AND pc.user_id = ? LIMIT 1',
                [$m['id'], $user['id']]
            );
            if (!$viaProject) {
                throw new NotFoundException();
            }
        }
        return $m;
    }

    public function rename(array $asset, array $user, string $name): void
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], (int) $asset['workspace_id'], 'editor');
        $this->db->update('media_assets', ['original_name' => $this->cleanName($name), 'updated_at' => now()], ['id' => $asset['id']]);
    }

    public function delete(array $asset, array $user): void
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], (int) $asset['workspace_id'], 'editor');
        $this->db->transaction(function () use ($asset) {
            $this->db->update('media_assets', ['deleted_at' => now(), 'updated_at' => now()], ['id' => $asset['id']]);
            $this->workspaces->adjustStorage((int) $asset['workspace_id'], -(int) $asset['size_bytes']);
        });
        $this->audit->log('media.deleted', (int) $user['id'], 'media_asset', (int) $asset['id'], ['name' => $asset['original_name']], [], (int) $asset['workspace_id']);
    }

    public function createFolder(array $user, int $workspaceId, string $name, ?string $parentUuid = null): array
    {
        $this->authz->requireWorkspaceRole((int) $user['id'], $workspaceId, 'editor');
        $uuid = Uuid::v7();
        $this->db->insert('media_folders', [
            'uuid' => $uuid, 'workspace_id' => $workspaceId, 'parent_id' => $parentUuid ? $this->folderId($workspaceId, $parentUuid) : null,
            'name' => $this->cleanName($name, 120), 'created_by' => $user['id'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        return ['uuid' => $uuid, 'name' => $this->cleanName($name, 120)];
    }

    public function folders(int $workspaceId): array
    {
        return $this->db->fetchAll('SELECT uuid, name FROM media_folders WHERE workspace_id = ? ORDER BY name', [$workspaceId]);
    }

    public function detectMime(string $file): string
    {
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file);
        // libmagic reports some formats generically; refine by signature.
        if (in_array($mime, ['application/octet-stream', 'text/plain', 'text/xml', 'application/xml'], true)) {
            $head = (string) file_get_contents($file, false, null, 0, 1024);
            if (stripos($head, '<svg') !== false) {
                return 'image/svg+xml';
            }
            if (str_starts_with($head, 'wOF2')) {
                return 'font/woff2';
            }
            if (str_starts_with($head, 'wOFF')) {
                return 'font/woff';
            }
            if (str_starts_with($head, 'OTTO')) {
                return 'font/otf';
            }
            if (str_starts_with($head, "\x00\x01\x00\x00")) {
                return 'font/ttf';
            }
        }
        return match ($mime) {
            'audio/x-wav', 'audio/wave', 'audio/vnd.wave' => 'audio/wav',
            'audio/mp3', 'audio/x-mp3', 'audio/mpeg3' => 'audio/mpeg',
            'audio/x-flac' => 'audio/flac',
            'video/x-m4v' => 'video/mp4',
            'image/svg' => 'image/svg+xml',
            default => $mime,
        };
    }

    public function kindFor(string $mime): ?string
    {
        foreach ((array) config('storage.uploads.allowed', []) as $kind => $mimes) {
            if (in_array($mime, $mimes, true) && isset(self::EXTENSIONS[$mime])) {
                return $kind;
            }
        }
        return null;
    }

    private function assertSizeAllowed(int $workspaceId, int $bytes): void
    {
        if ($bytes <= 0) {
            throw ValidationException::withMessage('file', 'The file is empty.');
        }
        $absolute = (int) config('storage.uploads.absolute_max_bytes');
        $planMax = (int) $this->entitlements->value($workspaceId, 'upload.max_file_mb', 100) * 1024 * 1024;
        if ($bytes > $absolute || ($planMax > 0 && $bytes > $planMax)) {
            throw new \App\Core\Exceptions\EntitlementException('This file exceeds the maximum upload size of your plan (' . format_bytes(min($absolute, $planMax)) . ').', 'upload.max_file_mb');
        }
        $used = (int) $this->db->fetchValue('SELECT storage_used_bytes FROM workspaces WHERE id = ?', [$workspaceId]);
        $quotaMb = (int) $this->entitlements->value($workspaceId, 'storage.max_mb', 0);
        if ($quotaMb >= 0 && $used + $bytes > $quotaMb * 1024 * 1024) {
            throw new \App\Core\Exceptions\EntitlementException('Not enough storage left. Delete files or upgrade your plan.', 'storage.max_mb');
        }
    }

    private function assertSafeSvg(string $file): void
    {
        $svg = (string) file_get_contents($file);
        if (preg_match('/<script|<foreignObject|\son[a-z]+\s*=|javascript:|<!ENTITY|xlink:href\s*=\s*["\'](?!#)|href\s*=\s*["\'](?!#|data:image)/i', $svg)) {
            throw ValidationException::withMessage('file', 'This SVG contains scripts or external references and was rejected.');
        }
    }

    private function session(array $user, string $uuid): array
    {
        $s = Uuid::isValid($uuid) ? $this->db->fetch('SELECT * FROM upload_sessions WHERE uuid = ? AND user_id = ?', [$uuid, $user['id']]) : null;
        if ($s === null || strtotime($s['expires_at'] . ' UTC') < time()) {
            throw new NotFoundException('Upload session not found or expired.');
        }
        return $s;
    }

    private function folderId(int $workspaceId, string $uuid): int
    {
        $id = Uuid::isValid($uuid) ? $this->db->fetchValue('SELECT id FROM media_folders WHERE uuid = ? AND workspace_id = ?', [$uuid, $workspaceId]) : null;
        if (!$id) {
            throw ValidationException::withMessage('folder', 'Folder not found.');
        }
        return (int) $id;
    }

    private function cleanName(string $name, int $max = 255): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[\x00-\x1F\x7F<>:"|?*]/u', '', $name);
        return mb_substr(trim($name) ?: 'file', 0, $max);
    }

    private function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is too large for a single upload.',
            UPLOAD_ERR_PARTIAL => 'The upload was interrupted.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            default => 'Upload failed.',
        };
    }
}
