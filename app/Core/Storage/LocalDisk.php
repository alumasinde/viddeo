<?php

declare(strict_types=1);

namespace App\Core\Storage;

use RuntimeException;

final class LocalDisk implements Disk
{
    private string $root;

    public function __construct(string $root)
    {
        if (!is_dir($root) && !@mkdir($root, 0775, true) && !is_dir($root)) {
            throw new RuntimeException("Unable to create storage root {$root}");
        }
        $this->root = rtrim((string) realpath($root), '/');
    }

    public function root(): string
    {
        return $this->root;
    }

    public function path(string $path): string
    {
        return $this->root . '/' . PathGuard::clean($path);
    }

    public function put(string $path, string $contents): void
    {
        $full = $this->path($path);
        $this->ensureDir(dirname($full));
        if (file_put_contents($full, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write file.');
        }
    }

    public function putFile(string $path, string $localFile, bool $move = true): void
    {
        $full = $this->path($path);
        $this->ensureDir(dirname($full));
        $ok = $move ? @rename($localFile, $full) : @copy($localFile, $full);
        if (!$ok && $move) {
            $ok = @copy($localFile, $full) && @unlink($localFile);
        }
        if (!$ok) {
            throw new RuntimeException('Unable to store file.');
        }
        @chmod($full, 0664);
    }

    public function get(string $path): string
    {
        $contents = @file_get_contents($this->path($path));
        if ($contents === false) {
            throw new RuntimeException('File not found.');
        }
        return $contents;
    }

    public function exists(string $path): bool
    {
        return is_file($this->path($path));
    }

    public function delete(string $path): void
    {
        $full = $this->path($path);
        if (is_file($full)) {
            @unlink($full);
        }
    }

    public function deleteDirectory(string $path): void
    {
        $full = $this->path($path);
        if (!is_dir($full)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($full, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($full);
    }

    public function size(string $path): int
    {
        return (int) @filesize($this->path($path));
    }

    public function localPath(string $path): string
    {
        return $this->path($path);
    }

    public function files(string $directory, bool $recursive = false): array
    {
        $base = $directory === '' ? $this->root : $this->path($directory);
        if (!is_dir($base)) {
            return [];
        }
        $out = [];
        $iterator = $recursive
            ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS))
            : new \FilesystemIterator($base);
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getFilename() !== '.gitkeep') {
                $out[] = ltrim(substr($file->getPathname(), strlen($this->root)), '/');
            }
        }
        sort($out);
        return $out;
    }

    public function lastModified(string $path): int
    {
        return (int) @filemtime($this->path($path));
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create directory.');
        }
    }
}
