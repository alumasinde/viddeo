<?php

declare(strict_types=1);

namespace App\Core\Storage;

use InvalidArgumentException;

final class PathGuard
{
    /** Normalises a relative storage key and rejects traversal / absolute paths. */
    public static function clean(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/') || preg_match('#(^|/)\.\.?(/|$)#', $path)) {
            throw new InvalidArgumentException('Invalid storage path.');
        }
        if (!preg_match('#^[A-Za-z0-9._\-/]+$#', $path)) {
            throw new InvalidArgumentException('Invalid characters in storage path.');
        }
        return trim(preg_replace('#/+#', '/', $path) ?? $path, '/');
    }
}
