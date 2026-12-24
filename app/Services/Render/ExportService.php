<?php

declare(strict_types=1);

namespace App\Services\Render;

use App\Core\Database\Database;
use App\Core\Exceptions\ForbiddenException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Queue\Queue;
use App\Core\Support\Uuid;
use App\Jobs\RenderVideoJob;
use App\Services\AuthorizationService;
use App\Services\EntitlementService;
use App\Services\ProjectService;

/** Creates, tracks and serves exports. Rendering itself happens in RenderVideoJob. */
final class ExportService
{
    public const VIDEO_FORMATS = ['mp4', 'webm'];
    public const RESOLUTIONS = [480, 720, 1080, 1440, 2160];

    public function __construct(
        private Database $db,
        private Queue $queue,
        private EntitlementService $entitlements,
        private ProjectService $projects,
        private AuthorizationService $authz,
    ) {
    }

    /** @param array{format: string, resolution: int, fps?: int, quality?: string} $settings */
    public function createVideoExport(array $project, array $user, array $settings): array
    {
        if (ProjectService::editorType($project['type']) !== 'video') {
            throw ValidationException::withMessage('format', 'Only video projects can be exported as video.');
        }
        $wsId = (int) $project['workspace_id'];
        $format = (string) $settings['format'];
        if (!in_array($format, self::VIDEO_FORMATS, true)) {
            throw ValidationException::withMessage('format', 'Unsupported video format.');
        }
        $allowed = (array) $this->entitlements->value($wsId, 'exports.formats', ['png', 'jpg', 'mp4']);
        if (!in_array($format, $allowed, true)) {
            throw new ForbiddenException(strtoupper($format) . ' export is not included in your plan.');
        }
        $resolution = (int) $settings['resolution'];
        if (!in_array($resolution, self::RESOLUTIONS, true)) {
            throw ValidationException::withMessage('resolution', 'Unsupported resolution.');
        }
        $maxHeight = (int) $this->entitlements->value($wsId, 'exports.max_height', 720);
        if ($maxHeight > 0 && $resolution > $maxHeight) {
            throw new ForbiddenException("Your plan allows exports up to {$maxHeight}p.");
        }
        $used = $this->entitlements->usedThisPeriod($wsId, 'exports');
        $this->entitlements->requireWithin($wsId, 'exports.monthly', $used, 1, 'You have reached your monthly export limit.');

        $doc = $this->projects->openDocument($project, $user);
        $duration = (int) ($doc['timeline']['duration_ms'] ?? 0);
        if ($duration <= 0 || ($doc['timeline']['clips'] ?? []) === []) {
            throw ValidationException::withMessage('document', 'Add at least one clip to the timeline before exporting.');
        }
        $maxSeconds = (int) $this->entitlements->value($wsId, 'video.max_duration_seconds', 0);
        if ($maxSeconds > 0 && $duration > $maxSeconds * 1000) {
            throw new ForbiddenException("Your plan allows videos up to {$maxSeconds} seconds.");
        }
        $fps = in_array((int) ($settings['fps'] ?? 30), [24, 25, 30, 50, 60], true) ? (int) ($settings['fps'] ?? 30) : 30;
        $quality = in_array($settings['quality'] ?? 'standard', ['draft', 'standard', 'high'], true) ? $settings['quality'] ?? 'standard' : 'standard';
        $watermark = $this->entitlements->enabled($wsId, 'exports.watermark');
        $priority = (int) $this->entitlements->value($wsId, 'render.priority', 100);
        $now = now();

        return $this->db->transaction(function () use ($project, $user, $format, $resolution, $fps, $quality, $watermark, $doc, $duration, $priority, $now, $wsId) {
            $uuid = Uuid::v7();
            $exportId = $this->db->insert('exports', [
                'uuid' => $uuid, 'project_id' => $project['id'], 'workspace_id' => $wsId, 'user_id' => $user['id'],
                'kind' => 'video', 'format' => $format,
                'settings' => json_encode(['resolution' => $resolution, 'fps' => $fps, 'quality' => $quality, 'width' => (int) $doc['canvas']['width'], 'height' => (int) $doc['canvas']['height']]),
                'status' => 'queued', 'watermarked' => $watermark ? 1 : 0, 'created_at' => $now, 'updated_at' => $now,
                'file_name' => $this->fileName($project['title'], $format),
            ]);
            $renderId = $this->db->insert('rendering_jobs', [
                'uuid' => Uuid::v7(), 'export_id' => $exportId, 'renderer' => 'video_ffmpeg', 'status' => 'queued',
                'plan' => json_encode(['document' => $doc]), 'duration_ms' => $duration, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $jobId = $this->queue->push(RenderVideoJob::class, ['rendering_job_id' => $renderId], 'render', 0, $priority, 3);
            $this->db->update('rendering_jobs', ['job_id' => $jobId], ['id' => $renderId]);
            $this->entitlements->record($wsId, (int) $user['id'], 'exports', 1, 'export', $exportId);
            return $this->find($uuid);
        });
    }

    public function find(string $uuid): array
    {
        $row = $this->db->fetch(
            'SELECT e.*, p.uuid AS project_uuid, p.title AS project_title, r.status AS render_status, r.id AS rendering_job_id
               FROM exports e JOIN projects p ON p.id = e.project_id LEFT JOIN rendering_jobs r ON r.export_id = e.id
              WHERE e.uuid = ? ORDER BY r.id DESC LIMIT 1',
            [$uuid]
        );
        if ($row === null) {
            throw new NotFoundException('Export not found.');
        }
        return $row;
    }

    public function findForUser(string $uuid, array $user): array
    {
        $export = $this->find($uuid);
        $project = $this->projects->findById((int) $export['project_id']);
        $this->authz->requireProjectAccess((int) $user['id'], $project, 'viewer');
        return $export;
    }

    public function listForUser(array $user, int $workspaceId, ?string $projectUuid = null, int $limit = 50): array
    {
        $sql = 'SELECT e.*, p.uuid AS project_uuid, p.title AS project_title FROM exports e JOIN projects p ON p.id = e.project_id
                 WHERE e.workspace_id = ? AND e.user_id = ?';
        $params = [$workspaceId, $user['id']];
        if ($projectUuid !== null) {
            $sql .= ' AND p.uuid = ?';
            $params[] = $projectUuid;
        }
        $sql .= ' ORDER BY e.id DESC LIMIT ' . max(1, min(200, $limit));
        return array_map([$this, 'present'], $this->db->fetchAll($sql, $params));
    }

    public function cancel(array $export, array $user): void
    {
        if (!in_array($export['status'], ['queued', 'processing'], true)) {
            return;
        }
        $job = $this->db->fetch('SELECT job_id FROM rendering_jobs WHERE export_id = ? ORDER BY id DESC LIMIT 1', [$export['id']]);
        if ($job && $job['job_id']) {
            $this->queue->cancel((int) $job['job_id']);
        }
        $this->db->update('exports', ['status' => 'cancelled', 'updated_at' => now()], ['id' => $export['id']]);
        $this->db->query("UPDATE rendering_jobs SET status = 'cancelled', updated_at = ? WHERE export_id = ? AND status NOT IN ('completed','failed')", [now(), $export['id']]);
    }

    public function retry(array $export, array $user): array
    {
        if ($export['status'] !== 'failed') {
            throw ValidationException::withMessage('export', 'Only failed exports can be retried.');
        }
        $prev = $this->db->fetch('SELECT * FROM rendering_jobs WHERE export_id = ? ORDER BY id DESC LIMIT 1', [$export['id']]);
        $now = now();
        $renderId = $this->db->insert('rendering_jobs', [
            'uuid' => Uuid::v7(), 'export_id' => $export['id'], 'renderer' => 'video_ffmpeg', 'status' => 'queued', 'attempt' => ((int) ($prev['attempt'] ?? 0)) + 1,
            'plan' => $prev['plan'], 'duration_ms' => $prev['duration_ms'], 'created_at' => $now, 'updated_at' => $now,
        ]);
        $jobId = $this->queue->push(RenderVideoJob::class, ['rendering_job_id' => $renderId], 'render', 0, 100, 3);
        $this->db->update('rendering_jobs', ['job_id' => $jobId], ['id' => $renderId]);
        $this->db->update('exports', ['status' => 'queued', 'progress' => 0, 'error_message' => null, 'stage' => null, 'updated_at' => $now], ['id' => $export['id']]);
        return $this->find($export['uuid']);
    }

    public function present(array $e): array
    {
        return [
            'uuid' => $e['uuid'], 'project_uuid' => $e['project_uuid'] ?? null, 'project_title' => $e['project_title'] ?? null,
            'kind' => $e['kind'], 'format' => $e['format'], 'settings' => json_decode((string) $e['settings'], true),
            'status' => $e['status'], 'progress' => (int) $e['progress'], 'stage' => $e['stage'], 'watermarked' => (bool) $e['watermarked'],
            'size' => $e['output_size_bytes'] !== null ? (int) $e['output_size_bytes'] : null, 'file_name' => $e['file_name'],
            'error' => $e['error_message'], 'created_at' => $e['created_at'], 'completed_at' => $e['completed_at'], 'expires_at' => $e['expires_at'],
            'download_url' => $e['status'] === 'completed' ? '/exports/' . $e['uuid'] . '/download' : null,
        ];
    }

    private function fileName(string $title, string $ext): string
    {
        $base = trim((string) preg_replace('/[^A-Za-z0-9 _-]+/', '', $title)) ?: 'export';
        return mb_substr($base, 0, 80) . '-' . date('Ymd-His') . '.' . $ext;
    }
}
