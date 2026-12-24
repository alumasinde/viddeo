<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Streams a file with HTTP Range support (needed for video seeking).
 * The path must already be resolved and authorised by the caller.
 */
final class FileResponse extends Response
{
    private int $start = 0;
    private int $end = 0;

    public function __construct(
        private string $path,
        private string $mime,
        private ?string $downloadName = null,
        ?Request $request = null,
        private bool $cacheable = true,
    ) {
        parent::__construct('', 200);
        $size = (int) filesize($path);
        $this->end = max(0, $size - 1);
        $this->header('Content-Type', $mime);
        $this->header('Accept-Ranges', 'bytes');
        $this->header('X-Content-Type-Options', 'nosniff');
        $this->header('Cache-Control', $cacheable ? 'private, max-age=3600' : 'no-store');
        if ($downloadName !== null) {
            $safe = preg_replace('/[^A-Za-z0-9._\- ]/', '_', $downloadName) ?: 'download';
            $this->header('Content-Disposition', 'attachment; filename="' . $safe . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
        } else {
            $this->header('Content-Disposition', 'inline');
        }
        if ($mime === 'image/svg+xml') {
            // SVG uploads could carry scripts; never allow them to execute.
            $this->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }

        $range = $request?->header('Range');
        if ($range !== null && $size > 0 && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m)) {
            if ($m[1] === '' && $m[2] !== '') {
                $start = max(0, $size - (int) $m[2]);
                $end = $size - 1;
            } else {
                $start = (int) $m[1];
                $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
            }
            if ($start > $end || $start >= $size) {
                $this->status = 416;
                $this->header('Content-Range', "bytes */{$size}");
                $this->end = -1;
                return;
            }
            $this->start = $start;
            $this->end = $end;
            $this->status = 206;
            $this->header('Content-Range', "bytes {$start}-{$end}/{$size}");
        }
        $this->header('Content-Length', (string) max(0, $this->end - $this->start + 1));
    }

    public function path(): string
    {
        return $this->path;
    }

    protected function sendBody(): void
    {
        if ($this->end < 0) {
            return;
        }
        $fp = fopen($this->path, 'rb');
        if ($fp === false) {
            return;
        }
        fseek($fp, $this->start);
        $remaining = $this->end - $this->start + 1;
        while ($remaining > 0 && !feof($fp) && connection_status() === CONNECTION_NORMAL) {
            $chunk = fread($fp, (int) min(8192 * 8, $remaining));
            if ($chunk === false) {
                break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
            flush();
        }
        fclose($fp);
    }
}
