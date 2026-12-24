<?php

declare(strict_types=1);

namespace App\Core\Storage;

use InvalidArgumentException;

/**
 * Resolves named storage areas (uploads, projects, previews, exports, temporary).
 * The temporary area is always local because FFmpeg needs real files.
 */
final class StorageManager
{
    /** @var array<string, Disk> */
    private array $disks = [];

    /** @param array<string, mixed> $config */
    public function __construct(private array $config)
    {
    }

    public function disk(string $name): Disk
    {
        if (isset($this->disks[$name])) {
            return $this->disks[$name];
        }
        $diskConfig = $this->config['disks'][$name] ?? null;
        if ($diskConfig === null) {
            throw new InvalidArgumentException("Unknown storage disk [{$name}].");
        }
        if (($this->config['driver'] ?? 'local') === 's3' && $name !== 'temporary') {
            $disk = new S3Disk($this->config['s3'], $name, (string) $this->config['disks']['temporary']['root']);
        } else {
            $disk = new LocalDisk((string) $diskConfig['root']);
        }
        return $this->disks[$name] = $disk;
    }

    public function temporary(): LocalDisk
    {
        $disk = $this->disk('temporary');
        assert($disk instanceof LocalDisk);
        return $disk;
    }
}
