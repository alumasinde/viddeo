<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database\Database;

/** Admin-editable system settings and feature flags (cached per request). */
final class SettingsService
{
    private ?array $settings = null;
    private ?array $flags = null;

    public function __construct(private Database $db)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->settings ??= $this->loadSettings();
        return array_key_exists($key, $this->settings) ? $this->settings[$key] : $default;
    }

    public function set(string $key, mixed $value, ?int $userId = null): void
    {
        $this->db->query(
            'UPDATE system_settings SET value = ?, updated_by = ?, updated_at = ? WHERE `key` = ?',
            [json_encode($value), $userId, now(), $key]
        );
        $this->settings = null;
    }

    public function all(): array
    {
        return $this->db->fetchAll('SELECT * FROM system_settings ORDER BY group_name, `key`');
    }

    public function publicSettings(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT `key`, value FROM system_settings WHERE is_public = 1') as $row) {
            $out[$row['key']] = json_decode((string) $row['value'], true);
        }
        return $out;
    }

    public function flag(string $key): bool
    {
        if ($this->flags === null) {
            $this->flags = [];
            foreach ($this->db->fetchAll('SELECT `key`, is_enabled FROM feature_flags') as $row) {
                $this->flags[$row['key']] = (bool) $row['is_enabled'];
            }
        }
        return $this->flags[$key] ?? false;
    }

    private function loadSettings(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT `key`, value FROM system_settings') as $row) {
            $out[$row['key']] = json_decode((string) $row['value'], true);
        }
        return $out;
    }
}
