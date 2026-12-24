<?php

declare(strict_types=1);

namespace App\Services\Media;

use RuntimeException;

/**
 * Safe FFmpeg/FFprobe runner. Commands are always executed as argument
 * arrays (no shell), paths are resolved by the application, and every run has
 * a timeout. Users never supply raw arguments.
 */
final class FFmpeg
{
    private string $ffmpeg;
    private string $ffprobe;
    private int $threads;
    private int $timeout;

    public function __construct(array $config)
    {
        $this->ffmpeg = (string) ($config['ffmpeg_path'] ?? $config['ffmpeg'] ?? '/usr/bin/ffmpeg');
        $this->ffprobe = (string) ($config['ffprobe_path'] ?? $config['ffprobe'] ?? '/usr/bin/ffprobe');
        $this->threads = (int) ($config['threads'] ?? 2);
        $this->timeout = (int) ($config['timeout'] ?? 3600);
    }

    public function available(): bool
    {
        return is_executable($this->ffmpeg) && is_executable($this->ffprobe);
    }

    public function probe(string $file): array
    {
        $out = $this->exec([$this->ffprobe, '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $file], 60);
        $data = json_decode($out, true);
        if (!is_array($data)) {
            throw new RuntimeException('ffprobe returned invalid output.');
        }
        return $data;
    }

    /** Normalised summary of an ffprobe result. */
    public static function summarize(array $probe): array
    {
        $video = null;
        $audio = null;
        foreach ($probe['streams'] ?? [] as $s) {
            if (($s['codec_type'] ?? '') === 'video' && $video === null && ($s['disposition']['attached_pic'] ?? 0) == 0) {
                $video = $s;
            } elseif (($s['codec_type'] ?? '') === 'audio' && $audio === null) {
                $audio = $s;
            }
        }
        $rotation = 0;
        if ($video !== null) {
            $rotation = (int) ($video['tags']['rotate'] ?? 0);
            foreach ($video['side_data_list'] ?? [] as $sd) {
                if (isset($sd['rotation'])) {
                    $rotation = (int) $sd['rotation'];
                }
            }
        }
        $width = (int) ($video['width'] ?? 0);
        $height = (int) ($video['height'] ?? 0);
        if (abs($rotation) % 180 === 90) {
            [$width, $height] = [$height, $width];
        }
        $fps = null;
        if (!empty($video['avg_frame_rate']) && str_contains($video['avg_frame_rate'], '/')) {
            [$n, $d] = array_map('floatval', explode('/', $video['avg_frame_rate']));
            $fps = $d > 0 ? round($n / $d, 3) : null;
        }
        $duration = (float) ($probe['format']['duration'] ?? $video['duration'] ?? $audio['duration'] ?? 0);
        return [
            'container' => $probe['format']['format_name'] ?? null,
            'duration_ms' => (int) round($duration * 1000),
            'bitrate' => isset($probe['format']['bit_rate']) ? (int) $probe['format']['bit_rate'] : null,
            'width' => $width ?: null,
            'height' => $height ?: null,
            'video_codec' => $video['codec_name'] ?? null,
            'audio_codec' => $audio['codec_name'] ?? null,
            'frame_rate' => $fps,
            'sample_rate' => isset($audio['sample_rate']) ? (int) $audio['sample_rate'] : null,
            'channels' => isset($audio['channels']) ? (int) $audio['channels'] : null,
            'has_audio' => $audio !== null,
            'has_video' => $video !== null,
            'rotation' => $rotation,
            'color_space' => $video['color_space'] ?? null,
        ];
    }

    public function thumbnail(string $input, string $output, float $atSeconds, int $width): void
    {
        $this->run(['-ss', sprintf('%.3f', max(0, $atSeconds)), '-i', $input, '-frames:v', '1', '-vf', "scale={$width}:-2", '-q:v', '4', '-y', $output], 120);
    }

    public function imageThumbnail(string $input, string $output, int $width): void
    {
        $this->run(['-i', $input, '-frames:v', '1', '-vf', "scale='min({$width},iw)':-2", '-q:v', '4', '-y', $output], 60);
    }

    /** Lightweight H.264 proxy used for smooth browser preview of large media. */
    public function proxy(string $input, string $output, int $height): void
    {
        $this->run([
            '-i', $input, '-map', '0:v:0', '-map', '0:a:0?', '-vf', "scale=-2:'min({$height},ih)'", '-c:v', 'libx264', '-preset', 'veryfast',
            '-crf', '28', '-pix_fmt', 'yuv420p', '-g', '30', '-c:a', 'aac', '-b:a', '96k', '-movflags', '+faststart', '-y', $output,
        ], $this->timeout);
    }

    /** Computes normalised peak values (0..1) for waveform drawing. */
    public function waveform(string $input, int $peaksPerSecond = 50): array
    {
        $rate = 8000;
        $raw = $this->exec([$this->ffmpeg, '-v', 'error', '-i', $input, '-vn', '-ac', '1', '-ar', (string) $rate, '-f', 's16le', '-'], 600);
        $samples = intdiv(strlen($raw), 2);
        if ($samples === 0) {
            return [];
        }
        $window = max(1, intdiv($rate, $peaksPerSecond));
        $values = unpack('s*', $raw) ?: [];
        $peaks = [];
        $max = 0;
        $count = 0;
        foreach ($values as $v) {
            $a = abs($v);
            if ($a > $max) {
                $max = $a;
            }
            if (++$count === $window) {
                $peaks[] = round($max / 32768, 3);
                $max = 0;
                $count = 0;
            }
        }
        if ($count > 0) {
            $peaks[] = round($max / 32768, 3);
        }
        return $peaks;
    }

    public function extractAudio(string $input, string $output): void
    {
        $this->run(['-i', $input, '-vn', '-c:a', 'libmp3lame', '-q:a', '3', '-y', $output], $this->timeout);
    }

    public function convertImage(string $input, string $output, int $quality = 85): void
    {
        $this->run(['-i', $input, '-q:v', (string) max(1, min(31, (int) round((100 - $quality) / 3.2) + 1)), '-y', $output], 120);
    }

    /**
     * Runs ffmpeg with progress reporting.
     *
     * @param callable(float $seconds): void|null $onProgress  receives encoded output time
     * @param callable(): bool|null $shouldCancel
     */
    public function run(array $args, ?int $timeout = null, ?callable $onProgress = null, ?callable $shouldCancel = null): string
    {
        $cmd = [$this->ffmpeg, '-hide_banner', '-nostdin', '-threads', (string) $this->threads, '-progress', 'pipe:1', '-nostats', ...$args];
        return $this->exec($cmd, $timeout ?? $this->timeout, $onProgress, $shouldCancel);
    }

    private function exec(array $cmd, int $timeout, ?callable $onProgress = null, ?callable $shouldCancel = null): string
    {
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('Failed to start media process.');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $buffer = '';
        $start = time();
        $lastCancelCheck = 0;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = $except = null;
            @stream_select($read, $write, $except, 1);
            foreach ($read as $r) {
                $chunk = (string) fread($r, 65536);
                if ($r === $pipes[1]) {
                    if ($onProgress !== null) {
                        $buffer .= $chunk;
                        while (($pos = strpos($buffer, "\n")) !== false) {
                            $line = substr($buffer, 0, $pos);
                            $buffer = substr($buffer, $pos + 1);
                            if (str_starts_with($line, 'out_time_us=') || str_starts_with($line, 'out_time_ms=')) {
                                $us = (int) substr($line, strpos($line, '=') + 1);
                                if ($us > 0) {
                                    $onProgress($us / 1_000_000);
                                }
                            }
                        }
                    } else {
                        $stdout .= $chunk;
                    }
                } else {
                    $stderr = substr($stderr . $chunk, -20000);
                }
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                break;
            }
            if (time() - $start > $timeout) {
                proc_terminate($proc, 9);
                throw new RuntimeException('Media process timed out.');
            }
            if ($shouldCancel !== null && time() - $lastCancelCheck >= 2) {
                $lastCancelCheck = time();
                if ($shouldCancel()) {
                    proc_terminate($proc, 9);
                    throw new \App\Core\Queue\JobCancelledException('Cancelled.');
                }
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        $exit = $status['exitcode'] >= 0 ? $status['exitcode'] : $exit;
        if ($exit !== 0) {
            $lines = array_slice(array_filter(explode("\n", trim($stderr))), -5);
            throw new RuntimeException('Media process failed: ' . implode(' | ', $lines));
        }
        return $stdout;
    }
}
