<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Database\Database;
use App\Core\Queue\FailableJob;
use App\Core\Queue\Job;
use App\Core\Queue\JobContext;
use App\Core\Storage\StorageManager;
use App\Core\Support\Uuid;
use App\Services\Media\FFmpeg;
use App\Services\NotificationService;
use Throwable;

/** Extracts metadata, thumbnails, preview proxies and waveforms for an uploaded asset. */
final class ProcessMediaJob implements Job, FailableJob
{
    public function __construct(private Database $db, private StorageManager $storage, private FFmpeg $ffmpeg, private NotificationService $notifications)
    {
    }

    public function handle(array $payload, JobContext $context): void
    {
        $asset = $this->db->fetch('SELECT * FROM media_assets WHERE id = ?', [(int) $payload['media_asset_id']]);
        if ($asset === null || $asset['deleted_at'] !== null) {
            return;
        }
        $source = $this->storage->disk($asset['storage_disk'])->localPath($asset['storage_path']);
        $previews = $this->storage->disk('previews');
        $tmp = $this->storage->temporary();
        $work = 'media/' . Uuid::v7();
        $update = ['status' => 'ready', 'processing_error' => null, 'updated_at' => now()];
        $meta = ['media_asset_id' => $asset['id'], 'extracted_at' => now()];
        $thumbWidth = (int) config('services.ffmpeg.thumbnail_width', 480);
        $base = dirname($asset['storage_path']) . '/' . $asset['uuid'];

        try {
            if (in_array($asset['kind'], ['video', 'audio'], true) || ($asset['kind'] === 'image' && $asset['mime_type'] === 'image/gif')) {
                $probe = $this->ffmpeg->probe($source);
                $s = FFmpeg::summarize($probe);
                $meta += [
                    'probe' => $probe, 'container' => $s['container'] ? mb_substr($s['container'], 0, 50) : null, 'video_codec' => $s['video_codec'],
                    'audio_codec' => $s['audio_codec'], 'bitrate' => $s['bitrate'], 'frame_rate' => $s['frame_rate'], 'sample_rate' => $s['sample_rate'],
                    'channels' => $s['channels'], 'has_audio' => $s['has_audio'] ? 1 : 0, 'has_video' => $s['has_video'] ? 1 : 0,
                    'rotation' => $s['rotation'], 'color_space' => $s['color_space'],
                ];
                $update['duration_ms'] = $s['duration_ms'];
                if ($s['width']) {
                    $update['width'] = $s['width'];
                    $update['height'] = $s['height'];
                }
                if ($asset['kind'] === 'video' && !$s['has_video']) {
                    throw new \RuntimeException('The file contains no video stream.');
                }
                if ($asset['kind'] === 'audio' && !$s['has_audio']) {
                    throw new \RuntimeException('The file contains no audio stream.');
                }
                $context->heartbeat();

                if ($asset['kind'] === 'video') {
                    $thumbTmp = $tmp->localPath($work . '/thumb.jpg');
                    @mkdir(dirname($thumbTmp), 0775, true);
                    $this->ffmpeg->thumbnail($source, $thumbTmp, min(1.0, $s['duration_ms'] / 2000), $thumbWidth);
                    $previews->putFile($base . '/thumb.jpg', $thumbTmp);
                    $update['thumbnail_path'] = $base . '/thumb.jpg';
                    $context->heartbeat();

                    $proxyHeight = (int) config('services.ffmpeg.proxy_height', 540);
                    $needsProxy = ($s['height'] ?? 0) > $proxyHeight * 1.5 || !in_array($s['video_codec'], ['h264', 'vp8', 'vp9', 'av1'], true)
                        || !in_array($asset['mime_type'], ['video/mp4', 'video/webm'], true);
                    if ($needsProxy) {
                        $proxyTmp = $tmp->localPath($work . '/proxy.mp4');
                        $this->ffmpeg->proxy($source, $proxyTmp, $proxyHeight);
                        $previews->putFile($base . '/proxy.mp4', $proxyTmp);
                        $update['proxy_path'] = $base . '/proxy.mp4';
                    }
                    $context->heartbeat();
                }
                if ($s['has_audio']) {
                    $peaks = $this->ffmpeg->waveform($source, 50);
                    $previews->put($base . '/waveform.json', (string) json_encode(['peaks_per_second' => 50, 'peaks' => $peaks]));
                    $update['waveform_path'] = $base . '/waveform.json';
                }
            } elseif ($asset['kind'] === 'image' && $asset['mime_type'] !== 'image/svg+xml') {
                $exif = function_exists('exif_read_data') && $asset['mime_type'] === 'image/jpeg' ? @exif_read_data($source) : false;
                if (is_array($exif)) {
                    $meta['exif'] = array_intersect_key($exif, array_flip(['Make', 'Model', 'DateTimeOriginal', 'Orientation', 'ExposureTime', 'FNumber', 'ISOSpeedRatings']));
                }
                if ((int) $asset['width'] > $thumbWidth * 1.5) {
                    $thumbTmp = $tmp->localPath($work . '/thumb.jpg');
                    @mkdir(dirname($thumbTmp), 0775, true);
                    $this->ffmpeg->imageThumbnail($source, $thumbTmp, $thumbWidth);
                    $previews->putFile($base . '/thumb.jpg', $thumbTmp);
                    $update['thumbnail_path'] = $base . '/thumb.jpg';
                }
            }
        } finally {
            $tmp->deleteDirectory($work);
        }

        $this->db->transaction(function () use ($asset, $update, $meta) {
            $this->db->update('media_assets', $update, ['id' => $asset['id']]);
            $this->db->query('DELETE FROM media_metadata WHERE media_asset_id = ?', [$asset['id']]);
            $this->db->insert('media_metadata', $meta);
            if ($asset['kind'] === 'font') {
                $this->registerFont($asset);
            }
        });
    }

    public function failed(array $payload, Throwable $e): void
    {
        $asset = $this->db->fetch('SELECT id, uploaded_by, original_name FROM media_assets WHERE id = ?', [(int) $payload['media_asset_id']]);
        if ($asset === null) {
            return;
        }
        $this->db->update('media_assets', ['status' => 'failed', 'processing_error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now()], ['id' => $asset['id']]);
        if ($asset['uploaded_by']) {
            $this->notifications->notify((int) $asset['uploaded_by'], 'media.failed', 'Could not process ' . $asset['original_name'], 'The file may be corrupted or in an unsupported format.', '/media');
        }
    }

    private function registerFont(array $asset): void
    {
        $family = pathinfo($asset['original_name'], PATHINFO_FILENAME);
        $family = trim((string) preg_replace('/[-_](regular|bold|italic|light|medium|semibold|black|thin)$/i', '', $family)) ?: 'Custom font';
        $this->db->query(
            'INSERT INTO fonts (uuid, workspace_id, family, style, weight, source, media_asset_id, category, license, created_at, updated_at)
             VALUES (?, ?, ?, ?, 400, ?, ?, ?, ?, ?, ?)',
            [Uuid::v7(), $asset['workspace_id'], mb_substr($family, 0, 100), 'normal', 'upload', $asset['id'], 'custom', 'user-provided', now(), now()]
        );
    }
}
