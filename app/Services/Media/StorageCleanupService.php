<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Core\Database\Database;
use App\Core\Storage\StorageManager;
use App\Core\Support\Logger;

/**
 * Applies retention policies: temporary render/upload files, expired upload
 * sessions, expired exports, soft-deleted media and trashed projects.
 */
final class StorageCleanupService
{
    public function __construct(private Database $db, private StorageManager $storage, private Logger $logger)
    {
    }

    /** @return array<string,int> */
    public function run(): array
    {
        $r = (array) config('storage.retention', []);
        $report = [];

        $cutoff = time() - 3600 * (int) ($r['temporary_hours'] ?? 24);
        $tmp = $this->storage->temporary();
        $removed = 0;
        foreach ($tmp->files('', true) as $file) {
            if (!str_ends_with($file, '.gitkeep') && $tmp->lastModified($file) < $cutoff) {
                $tmp->delete($file);
                $removed++;
            }
        }
        $report['temporary_files_removed'] = $removed;

        $stale = $this->db->fetchAll("SELECT id, temp_path FROM upload_sessions WHERE (status = 'uploading' AND expires_at < ?) OR (status IN ('completed','failed') AND updated_at < ?)", [now(), gmdate('Y-m-d H:i:s', time() - 86400)]);
        foreach ($stale as $s) {
            $tmp->deleteDirectory($s['temp_path']);
            $this->db->query("UPDATE upload_sessions SET status = IF(status = 'uploading', 'expired', status) WHERE id = ?", [$s['id']]);
        }
        $report['upload_sessions_expired'] = count($stale);

        $exports = $this->db->fetchAll("SELECT id, output_disk, output_path, workspace_id FROM exports WHERE status = 'completed' AND expires_at IS NOT NULL AND expires_at < ?", [now()]);
        foreach ($exports as $e) {
            if ($e['output_path']) {
                $this->storage->disk($e['output_disk'] ?: 'exports')->delete($e['output_path']);
            }
            $this->db->update('exports', ['status' => 'expired', 'updated_at' => now()], ['id' => $e['id']]);
        }
        $report['exports_expired'] = count($exports);

        $trashCutoff = gmdate('Y-m-d H:i:s', time() - 86400 * (int) ($r['trash_days'] ?? 30));
        $media = $this->db->fetchAll('SELECT id, storage_disk, storage_path, thumbnail_path, proxy_path, waveform_path FROM media_assets WHERE deleted_at IS NOT NULL AND deleted_at < ? LIMIT 500', [$trashCutoff]);
        foreach ($media as $m) {
            $inUse = $this->db->fetchValue('SELECT 1 FROM project_assets WHERE media_asset_id = ? LIMIT 1', [$m['id']]);
            if ($inUse) {
                continue;
            }
            $this->storage->disk($m['storage_disk'])->delete($m['storage_path']);
            foreach (['thumbnail_path', 'proxy_path', 'waveform_path'] as $k) {
                if ($m[$k]) {
                    $this->storage->disk('previews')->delete($m[$k]);
                }
            }
            $this->db->delete('media_assets', ['id' => $m['id']]);
        }
        $report['media_purged'] = count($media);

        $projects = $this->db->fetchAll("SELECT id FROM projects WHERE status = 'trashed' AND trashed_at < ? LIMIT 500", [$trashCutoff]);
        foreach ($projects as $p) {
            $this->db->query("DELETE FROM favourites WHERE entity_type = 'project' AND entity_id = ?", [$p['id']]);
            $this->db->delete('projects', ['id' => $p['id']]);
        }
        $report['projects_purged'] = count($projects);

        $report['rate_limits_pruned'] = $this->db->query('DELETE FROM rate_limits WHERE expires_at < ?', [now()])->rowCount();
        $report['sessions_pruned'] = $this->db->query('DELETE FROM user_sessions WHERE last_activity < ?', [time() - 86400 * 30])->rowCount();
        $this->logger->channel('cleanup')->info('Storage cleanup', $report);
        return $report;
    }
}
