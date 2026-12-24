<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Database\Database;
use App\Core\Queue\FailableJob;
use App\Core\Queue\Job;
use App\Core\Queue\JobCancelledException;
use App\Core\Queue\JobContext;
use App\Core\Storage\StorageManager;
use App\Services\Media\FFmpeg;
use App\Services\NotificationService;
use RuntimeException;
use Throwable;

/**
 * Renders a frozen, sanitized video document to MP4/WebM with a single FFmpeg
 * filter graph. Only server-built arguments reach FFmpeg; every asset is
 * resolved by UUID within the export's workspace.
 */
final class RenderVideoJob implements Job, FailableJob
{
    private const FALLBACK_FONT = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
    private const FALLBACK_BOLD = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';

    private int $renderId = 0;
    private string $workDir = '';

    public function __construct(private Database $db, private StorageManager $storage, private FFmpeg $ffmpeg, private NotificationService $notifications)
    {
    }

    public function handle(array $payload, JobContext $context): void
    {
        $this->renderId = (int) $payload['rendering_job_id'];
        $render = $this->db->fetch('SELECT * FROM rendering_jobs WHERE id = ?', [$this->renderId]) ?? throw new RuntimeException('Rendering job missing.');
        $export = $this->db->fetch('SELECT * FROM exports WHERE id = ?', [$render['export_id']]) ?? throw new RuntimeException('Export missing.');
        if (in_array($export['status'], ['cancelled', 'completed'], true)) {
            return;
        }
        $settings = json_decode((string) $export['settings'], true);
        $doc = json_decode((string) $render['plan'], true)['document'];
        $now = now();
        $this->workDir = 'render/' . $render['uuid'];
        $tmp = $this->storage->disk('temporary');
        $tmp->put($this->workDir . '/.keep', '');
        $workPath = dirname($tmp->localPath($this->workDir . '/.keep'));
        $this->db->update('rendering_jobs', ['status' => 'preparing', 'worker_id' => $context->workerId, 'work_dir' => $this->workDir, 'started_at' => $now, 'updated_at' => $now, 'attempt' => $context->attempt], ['id' => $this->renderId]);
        $this->db->update('exports', ['status' => 'processing', 'stage' => 'preparing', 'started_at' => $now, 'updated_at' => $now], ['id' => $export['id']]);
        $this->log('info', 'preparing', 'Render started', ['attempt' => $context->attempt]);

        try {
            [$args, $durationS, $summary] = $this->buildCommand($doc, $settings, (int) $export['workspace_id'], (bool) $export['watermarked'], $export['format'], $workPath);
            $out = $workPath . '/output.' . $export['format'];
            $args[] = $out;
            $this->db->update('rendering_jobs', ['status' => 'rendering', 'plan' => json_encode(['document' => $doc, 'summary' => $summary]), 'frames_total' => (int) ceil($durationS * $settings['fps']), 'updated_at' => now()], ['id' => $this->renderId]);
            $this->db->update('exports', ['stage' => 'rendering', 'updated_at' => now()], ['id' => $export['id']]);
            $last = 0;
            $this->ffmpeg->run($args, max(600, (int) ($durationS * 20)), function (float $sec) use ($durationS, $export, $context, &$last, $settings) {
                $pct = (int) min(99, floor($sec / max(0.1, $durationS) * 100));
                if ($pct > $last) {
                    $last = $pct;
                    $this->db->update('exports', ['progress' => $pct, 'updated_at' => now()], ['id' => $export['id']]);
                    $this->db->update('rendering_jobs', ['progress' => $pct, 'frames_done' => (int) ($sec * $settings['fps']), 'updated_at' => now()], ['id' => $this->renderId]);
                    $context->heartbeat();
                }
            }, fn () => $context->isCancelled() || $this->db->fetchValue('SELECT status FROM exports WHERE id = ?', [$export['id']]) === 'cancelled');

            if (!is_file($out) || filesize($out) === 0) {
                throw new RuntimeException('FFmpeg produced no output.');
            }
            $this->db->update('rendering_jobs', ['status' => 'finalising', 'updated_at' => now()], ['id' => $this->renderId]);
            $path = 'workspaces/' . $export['workspace_id'] . '/' . $export['uuid'] . '.' . $export['format'];
            $size = (int) filesize($out);
            $this->storage->disk('exports')->putFile($path, $out, true);
            $days = (int) config('storage.retention.exports_days', 30);
            $done = now();
            $this->db->update('exports', [
                'status' => 'completed', 'progress' => 100, 'stage' => null, 'output_disk' => 'exports', 'output_path' => $path, 'output_size_bytes' => $size,
                'completed_at' => $done, 'expires_at' => gmdate('Y-m-d H:i:s', time() + $days * 86400), 'updated_at' => $done,
            ], ['id' => $export['id']]);
            $this->db->update('rendering_jobs', ['status' => 'completed', 'progress' => 100, 'finished_at' => $done, 'updated_at' => $done, 'cpu_seconds' => round(getrusage(1)['ru_utime.tv_sec'] ?? 0, 2)], ['id' => $this->renderId]);
            $this->db->query('UPDATE workspaces SET storage_used_bytes = storage_used_bytes + ? WHERE id = ?', [$size, $export['workspace_id']]);
            $this->log('info', 'completed', 'Render completed', ['bytes' => $size]);
            $this->notifications->notify((int) $export['user_id'], 'export.completed', 'Your export is ready', $export['file_name'] . ' finished rendering.', '/exports');
        } catch (JobCancelledException $e) {
            $this->db->update('rendering_jobs', ['status' => 'cancelled', 'finished_at' => now(), 'updated_at' => now()], ['id' => $this->renderId]);
            $this->log('warning', 'cancelled', 'Render cancelled');
            throw $e;
        } catch (Throwable $e) {
            $this->log('error', 'rendering', mb_substr($e->getMessage(), 0, 1900));
            $this->db->update('exports', ['stage' => 'retrying', 'error_message' => mb_substr($e->getMessage(), 0, 1000), 'updated_at' => now()], ['id' => $export['id']]);
            throw $e;
        } finally {
            $tmp->deleteDirectory($this->workDir);
        }
    }

    public function failed(array $payload, Throwable $e): void
    {
        $render = $this->db->fetch('SELECT * FROM rendering_jobs WHERE id = ?', [(int) $payload['rendering_job_id']]);
        if ($render === null) {
            return;
        }
        $this->db->update('rendering_jobs', ['status' => 'failed', 'error_message' => mb_substr($e->getMessage(), 0, 5000), 'finished_at' => now(), 'updated_at' => now()], ['id' => $render['id']]);
        $export = $this->db->fetch('SELECT * FROM exports WHERE id = ?', [$render['export_id']]);
        if ($export && $export['status'] !== 'cancelled') {
            $this->db->update('exports', ['status' => 'failed', 'stage' => null, 'error_message' => 'Rendering failed. You can retry the export.', 'updated_at' => now()], ['id' => $export['id']]);
            $this->notifications->notify((int) $export['user_id'], 'export.failed', 'Export failed', $export['file_name'] . ' could not be rendered.', '/exports');
        }
    }

    /** @return array{0: list<string>, 1: float, 2: array} */
    public function buildCommand(array $doc, array $settings, int $workspaceId, bool $watermark, string $format, string $workPath): array
    {
        $fps = (int) $settings['fps'];
        $cw = (int) $doc['canvas']['width'];
        $ch = (int) $doc['canvas']['height'];
        $target = (int) $settings['resolution'];
        $scale = min($cw, $ch) > 0 ? $target / min($cw, $ch) : 1;
        $W = max(2, (int) (round($cw * $scale / 2) * 2));
        $H = max(2, (int) (round($ch * $scale / 2) * 2));
        $tl = $doc;
        $D = max(0.1, $tl['duration_ms'] / 1000);
        $tracks = [];
        foreach ($tl['tracks'] as $i => $t) {
            $tracks[$t['id']] = $t + ['order' => $i];
        }
        $assets = $this->resolveAssets($tl['clips'], $workspaceId);

        $inputs = [];
        $filters = [];
        $audio = [];
        $f = fn (float $v) => rtrim(rtrim(sprintf('%.4F', $v), '0'), '.');
        $bg = $this->ffColor($doc['canvas']['background'] ?? '#000000');
        $filters[] = "color=c={$bg}:s={$W}x{$H}:r={$fps}:d={$f($D)},format=yuva420p[base0]";
        $last = 'base0';
        $n = 0;
        $inputCount = 0;
        $addInput = function (array $args) use (&$inputs, &$inputCount): int {
            array_push($inputs, ...$args);
            return $inputCount++;
        };

        // Tracks listed first are drawn on top, so composite in reverse order.
        $clips = $tl['clips'];
        usort($clips, fn ($a, $b) => [-($tracks[$a['track_id']]['order'] ?? 0), $a['start_ms']] <=> [-($tracks[$b['track_id']]['order'] ?? 0), $b['start_ms']]);
        foreach ($clips as $c) {
            $track = $tracks[$c['track_id']] ?? null;
            if ($track === null) {
                continue;
            }
            $start = $c['start_ms'] / 1000;
            $dur = $c['duration_ms'] / 1000;
            if ($start >= $D) {
                continue;
            }
            $dur = min($dur, $D - $start);
            $speed = (float) ($c['speed'] ?? 1);
            $kind = $c['kind'];
            $asset = isset($c['asset']) ? ($assets[$c['asset']] ?? null) : null;
            $videoInput = null;

            // ---- audio ----
            $trackAudible = !($track['muted'] ?? false);
            if ($trackAudible && (($kind === 'audio' && $asset) || ($kind === 'video' && $asset && $asset['has_audio']))) {
                $idx = $videoInput = $addInput(['-ss', $f($c['in_ms'] / 1000), '-t', $f($dur * $speed), '-i', $asset['path']]);
                $chain = "[{$idx}:a]asetpts=PTS-STARTPTS" . $this->atempo($speed);
                $vol = (float) ($c['volume'] ?? 1) * (float) ($track['volume'] ?? 1);
                $chain .= ",volume={$f($vol)}";
                if (($c['fade_in_ms'] ?? 0) > 0) {
                    $chain .= ',afade=t=in:st=0:d=' . $f($c['fade_in_ms'] / 1000);
                }
                if (($c['fade_out_ms'] ?? 0) > 0) {
                    $chain .= ',afade=t=out:st=' . $f(max(0, $dur - $c['fade_out_ms'] / 1000)) . ':d=' . $f($c['fade_out_ms'] / 1000);
                }
                $ms = (int) round($start * 1000);
                $chain .= ",adelay={$ms}|{$ms},aformat=sample_rates=48000:channel_layouts=stereo[a{$n}]";
                $filters[] = $chain;
                $audio[] = "[a{$n}]";
                if ($kind === 'audio') {
                    $n++;
                    continue;
                }
            }
            if ($kind === 'audio' || ($track['hidden'] ?? false)) {
                $n++;
                continue;
            }

            // ---- visual source ----
            $tr = $c['transform'] ?? ['x' => 0.5, 'y' => 0.5, 'scale' => 1, 'rotation' => 0, 'opacity' => 1];
            $boxW = (int) max(2, round($W * (float) $tr['scale'] / 2) * 2);
            if ($kind === 'video' || $kind === 'image') {
                if ($asset === null) {
                    $this->log('warning', 'preparing', 'Missing asset skipped', ['clip' => $c['id']]);
                    $n++;
                    continue;
                }
                if ($kind === 'image' || $asset['kind'] === 'image') {
                    $idx = $addInput(['-loop', '1', '-framerate', (string) $fps, '-t', $f($dur), '-i', $asset['path']]);
                    $chain = "[{$idx}:v]setpts=PTS-STARTPTS";
                } else {
                    $idx = $videoInput ?? $addInput(['-ss', $f($c['in_ms'] / 1000), '-t', $f($dur * $speed), '-i', $asset['path']]);
                    $chain = "[{$idx}:v]setpts=(PTS-STARTPTS)/{$f($speed)}";
                }
                $chain .= ",fps={$fps}";
                if (!empty($c['crop'])) {
                    $cr = $c['crop'];
                    $chain .= sprintf(',crop=iw*%s:ih*%s:iw*%s:ih*%s', $f(1 - $cr['left'] - $cr['right']), $f(1 - $cr['top'] - $cr['bottom']), $f($cr['left']), $f($cr['top']));
                }
                // Fit clip to the frame width scaled by transform.scale (cover-fit for full-frame base clips).
                $chain .= ",scale=w='if(gte(iw/ih,{$W}/{$H}),{$boxW},-2)':h='if(gte(iw/ih,{$W}/{$H}),-2," . (int) max(2, round($H * (float) $tr['scale'] / 2) * 2) . ")'";
            } elseif ($kind === 'color' || $kind === 'shape') {
                $chain = 'color=c=' . $this->ffColor($c['color'] ?? '#000000') . ":s={$boxW}x" . (int) max(2, round($H * (float) $tr['scale'] / 2) * 2) . ":r={$fps}:d={$f($dur)}";
            } elseif ($kind === 'text') {
                $txt = $c['text'] ?? [];
                $file = $workPath . "/text{$n}.txt";
                file_put_contents($file, (string) ($txt['content'] ?? ''));
                $fontSize = (int) max(4, round(($txt['fontSize'] ?? 64) * $scale));
                $font = (int) ($txt['fontWeight'] ?? 700) >= 600 ? self::FALLBACK_BOLD : self::FALLBACK_FONT;
                $chain = "color=c=black@0.0:s={$W}x{$H}:r={$fps}:d={$f($dur)},format=yuva420p,drawtext=fontfile={$font}:textfile='{$file}':fontsize={$fontSize}"
                    . ':fontcolor=' . $this->ffColor($txt['color'] ?? '#ffffff') . ':x=(w-text_w)/2:y=(h-text_h)/2:line_spacing=' . (int) round($fontSize * 0.2)
                    . (($txt['strokeWidth'] ?? 0) > 0 ? ':borderw=' . (int) round($txt['strokeWidth'] * $scale) . ':bordercolor=' . $this->ffColor($txt['strokeColor'] ?? '#000000') : '')
                    . (!empty($txt['background']) ? ':box=1:boxborderw=' . (int) round($fontSize * 0.3) . ':boxcolor=' . $this->ffColor($txt['background']) : '');
            } else {
                $n++;
                continue;
            }
            $chain .= ',format=yuva420p';
            $chain .= $this->colorFilters($c['filters'] ?? []);
            if (!empty($c['chroma']['enabled'])) {
                $chain .= ',chromakey=' . $this->ffColor($c['chroma']['color']) . ':' . $f($c['chroma']['similarity']) . ':' . $f($c['chroma']['blend']);
            }
            if (abs((float) $tr['rotation']) > 0.01) {
                $chain .= ',rotate=' . $f(deg2rad((float) $tr['rotation'])) . ":c=none:ow='hypot(iw,ih)':oh=ow";
            }
            if ((float) $tr['opacity'] < 1) {
                $chain .= ',colorchannelmixer=aa=' . $f((float) $tr['opacity']);
            }
            $isSlide = fn ($sp) => $sp && preg_match('/^slide/', (string) $sp['type']);
            $fadeSpec = fn ($sp) => $sp && $sp['type'] !== 'none' && !$isSlide($sp) ? (int) $sp['duration_ms'] : 0;
            $fadeIn = max((int) ($c['fade_in_ms'] ?? 0), $fadeSpec($c['transition_in'] ?? $c['animation']['in'] ?? null)) / 1000;
            $fadeOut = max((int) ($c['fade_out_ms'] ?? 0), $fadeSpec($c['transition_out'] ?? $c['animation']['out'] ?? null)) / 1000;
            if ($fadeIn > 0) {
                $chain .= ',fade=t=in:st=0:d=' . $f(min($fadeIn, $dur)) . ':alpha=1';
            }
            if ($fadeOut > 0) {
                $chain .= ',fade=t=out:st=' . $f(max(0, $dur - $fadeOut)) . ':d=' . $f(min($fadeOut, $dur)) . ':alpha=1';
            }
            $chain .= ",setpts=PTS+{$f($start)}/TB[v{$n}]";
            $filters[] = $chain;
            if ($kind === 'text' && !empty($c['text']['subtitle'])) {
                $tr['x'] = 0.5;
                $tr['y'] = 0.88;
            }
            $px = $this->kfExpr($c, 'x', (float) $tr['x'], $start);
            $py = $this->kfExpr($c, 'y', (float) $tr['y'], $start);
            [$dx, $dy] = $this->slideOffset($c, $start, $dur, $W, $H);
            $x = $kind === 'text' ? "(({$px})-0.5)*{$W}{$dx}" : "({$px})*{$W}-overlay_w/2{$dx}";
            $y = $kind === 'text' ? "(({$py})-0.5)*{$H}{$dy}" : "({$py})*{$H}-overlay_h/2{$dy}";
            $filters[] = "[{$last}][v{$n}]overlay=x='{$x}':y='{$y}':eof_action=pass:enable='between(t,{$f($start)},{$f($start + $dur)})'[base" . ($n + 1) . ']';
            $last = 'base' . ($n + 1);
            $n++;
        }

        // Burned-in subtitles.
        foreach (array_values($tl['subtitles'] ?? []) as $i => $s) {
            $file = $workPath . "/sub{$i}.txt";
            file_put_contents($file, (string) $s['text']);
            $size = (int) max(12, round($H * 0.045));
            $filters[] = "[{$last}]drawtext=fontfile=" . self::FALLBACK_BOLD . ":textfile='{$file}':fontsize={$size}:fontcolor=white:borderw=" . max(1, (int) round($size / 12))
                . ":bordercolor=black@0.8:x=(w-text_w)/2:y=h-text_h-" . (int) round($H * 0.08) . ":enable='between(t," . $f($s['start_ms'] / 1000) . ',' . $f($s['end_ms'] / 1000) . ")'[sub{$i}]";
            $last = "sub{$i}";
        }
        if ($watermark) {
            $size = (int) max(12, round($H * 0.03));
            $filters[] = "[{$last}]drawtext=fontfile=" . self::FALLBACK_BOLD . ":text='Made with Viddeo':fontsize={$size}:fontcolor=white@0.7:x=w-text_w-{$size}:y=h-text_h-{$size}[wm]";
            $last = 'wm';
        }
        $filters[] = "[{$last}]format=yuv420p[vout]";
        if ($audio !== []) {
            $filters[] = implode('', $audio) . 'amix=inputs=' . count($audio) . ':duration=longest:dropout_transition=0:normalize=0,atrim=0:' . $f($D) . '[aout]';
        } else {
            $filters[] = "anullsrc=r=48000:cl=stereo,atrim=0:{$f($D)}[aout]";
        }

        $q = $settings['quality'] ?? 'standard';
        $args = ['-y', ...$inputs, '-filter_complex', implode(';', $filters), '-map', '[vout]', '-map', '[aout]', '-t', $f($D), '-r', (string) $fps];
        if ($format === 'webm') {
            array_push($args, '-c:v', 'libvpx-vp9', '-b:v', '0', '-crf', $q === 'high' ? '28' : ($q === 'draft' ? '40' : '33'), '-deadline', 'good', '-cpu-used', $q === 'draft' ? '8' : '4', '-row-mt', '1', '-c:a', 'libopus', '-b:a', '128k');
        } else {
            array_push($args, '-c:v', 'libx264', '-preset', $q === 'high' ? 'slow' : ($q === 'draft' ? 'ultrafast' : 'veryfast'), '-crf', $q === 'high' ? '18' : ($q === 'draft' ? '28' : '22'), '-pix_fmt', 'yuv420p', '-movflags', '+faststart', '-c:a', 'aac', '-b:a', '160k');
        }
        return [$args, $D, ['width' => $W, 'height' => $H, 'fps' => $fps, 'inputs' => $inputCount, 'audio_streams' => count($audio)]];
    }

    /** Piecewise-linear FFmpeg expression in global time t for a keyframed property. */
    private function kfExpr(array $c, string $prop, float $base, float $start): string
    {
        $kf = $c['keyframes'][$prop] ?? [];
        if ($kf === []) {
            return (string) round($base, 5);
        }
        $pts = array_map(fn ($k) => [$start + $k['t'] / 1000, (float) $k['v']], $kf);
        $expr = (string) round(end($pts)[1], 5);
        for ($i = count($pts) - 2; $i >= 0; $i--) {
            [$t0, $v0] = $pts[$i];
            [$t1, $v1] = $pts[$i + 1];
            $span = max(0.001, $t1 - $t0);
            $expr = "if(lt(t,{$t1}),{$v0}+(" . ($v1 - $v0) . ")*(t-{$t0})/{$span},{$expr})";
        }
        return "if(lt(t,{$pts[0][0]}),{$pts[0][1]},{$expr})";
    }

    /** Overlay offsets for slide transitions/animations ('' when none). */
    private function slideOffset(array $c, float $start, float $dur, int $W, int $H): array
    {
        $dirs = ['slideleft' => [1, 0], 'slide-left' => [1, 0], 'slideright' => [-1, 0], 'slide-right' => [-1, 0], 'slideup' => [0, 1], 'slide-up' => [0, 1], 'slidedown' => [0, -1], 'slide-down' => [0, -1]];
        $dx = '';
        $dy = '';
        foreach ([['in', $c['transition_in'] ?? $c['animation']['in'] ?? null], ['out', $c['transition_out'] ?? $c['animation']['out'] ?? null]] as [$side, $spec]) {
            if (!$spec || !isset($dirs[$spec['type']])) {
                continue;
            }
            $d = max(0.05, $spec['duration_ms'] / 1000);
            [$ux, $uy] = $dirs[$spec['type']];
            $p = $side === 'in' ? "max(0,1-(t-{$start})/{$d})" : '-max(0,1-(' . ($start + $dur) . "-t)/{$d})";
            if ($ux) {
                $dx .= '+' . ($ux * $W) . "*{$p}";
            }
            if ($uy) {
                $dy .= '+' . ($uy * $H) . "*{$p}";
            }
        }
        return [$dx, $dy];
    }

    private function resolveAssets(array $clips, int $workspaceId): array
    {
        $uuids = array_values(array_unique(array_filter(array_map(fn ($c) => $c['asset'] ?? null, $clips))));
        if ($uuids === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT a.uuid, a.kind, a.storage_disk, a.storage_path, COALESCE(m.has_audio, 0) AS has_audio FROM media_assets a LEFT JOIN media_metadata m ON m.media_asset_id = a.id
              WHERE a.workspace_id = ? AND a.deleted_at IS NULL AND a.status = \'ready\' AND a.uuid IN (' . implode(',', array_fill(0, count($uuids), '?')) . ')',
            [$workspaceId, ...$uuids]
        );
        $out = [];
        foreach ($rows as $r) {
            $path = $this->storage->disk($r['storage_disk'])->localPath($r['storage_path']);
            if (is_file($path)) {
                $out[$r['uuid']] = ['path' => $path, 'kind' => $r['kind'], 'has_audio' => (bool) $r['has_audio']];
            }
        }
        return $out;
    }

    private function atempo(float $speed): string
    {
        if (abs($speed - 1) < 0.001) {
            return '';
        }
        $out = '';
        while ($speed > 2.0) {
            $out .= ',atempo=2.0';
            $speed /= 2.0;
        }
        while ($speed < 0.5) {
            $out .= ',atempo=0.5';
            $speed /= 0.5;
        }
        return $out . ',atempo=' . round($speed, 4);
    }

    private function colorFilters(array $f): string
    {
        $out = '';
        $eq = [];
        if (isset($f['brightness'])) {
            $eq[] = 'brightness=' . round((float) $f['brightness'], 3);
        }
        if (isset($f['contrast'])) {
            $eq[] = 'contrast=' . round((float) $f['contrast'], 3);
        }
        if (isset($f['saturation'])) {
            $eq[] = 'saturation=' . round((float) $f['saturation'], 3);
        }
        if (isset($f['gamma'])) {
            $eq[] = 'gamma=' . round((float) $f['gamma'], 3);
        }
        if (isset($f['exposure']) && (float) $f['exposure'] !== 0.0) {
            $eq[] = 'gamma=' . round(max(0.1, 1 + (float) $f['exposure'] / 3), 3);
        }
        if ($eq !== []) {
            $out .= ',eq=' . implode(':', array_unique($eq));
        }
        if (!empty($f['hue'])) {
            $out .= ',hue=h=' . round((float) $f['hue'], 2);
        }
        if (!empty($f['blur'])) {
            $out .= ',gblur=sigma=' . round((float) $f['blur'], 2);
        }
        if (!empty($f['sharpen'])) {
            $out .= ',unsharp=5:5:' . round((float) $f['sharpen'], 2);
        }
        if (!empty($f['grayscale'])) {
            $out .= ',hue=s=0';
        }
        if (!empty($f['sepia'])) {
            $out .= ',colorchannelmixer=.393:.769:.189:0:.349:.686:.168:0:.272:.534:.131';
        }
        if (!empty($f['invert'])) {
            $out .= ',negate';
        }
        if (!empty($f['temperature'])) {
            $t = round((float) $f['temperature'] * 0.3, 3);
            $out .= ",colorbalance=rm={$t}:bm=" . -$t;
        }
        if (!empty($f['vignette'])) {
            $out .= ',vignette=a=' . round(M_PI / 4 * (float) $f['vignette'], 3);
        }
        return $out;
    }

    /** Converts a sanitized CSS colour to FFmpeg syntax (0xRRGGBB[@alpha]). */
    private function ffColor(string $c): string
    {
        $c = trim($c);
        if ($c === 'transparent') {
            return 'black@0.0';
        }
        if (preg_match('/^#([0-9a-f]{3,8})$/i', $c, $m)) {
            $h = $m[1];
            if (strlen($h) <= 4) {
                $h = implode('', array_map(fn ($ch) => $ch . $ch, str_split($h)));
            }
            $rgb = '0x' . substr($h, 0, 6);
            return strlen($h) === 8 ? $rgb . '@' . round(hexdec(substr($h, 6, 2)) / 255, 3) : $rgb;
        }
        if (preg_match('/^rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)$/', str_replace(' ', '', $c), $m)) {
            $rgb = sprintf('0x%02x%02x%02x', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3]));
            return isset($m[4]) && $m[4] !== '' ? $rgb . '@' . round((float) $m[4], 3) : $rgb;
        }
        return 'black';
    }

    private function log(string $level, string $stage, string $message, array $context = []): void
    {
        $this->db->insert('rendering_logs', ['rendering_job_id' => $this->renderId, 'level' => $level, 'stage' => $stage, 'message' => $message, 'context' => $context ? json_encode($context) : null, 'created_at' => now()]);
    }
}
