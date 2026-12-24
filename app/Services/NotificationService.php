<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database\Database;
use App\Core\Support\Uuid;

final class NotificationService
{
    public function __construct(private Database $db)
    {
    }

    public function notify(int $userId, string $type, string $title, string $body = '', ?string $actionUrl = null, array $data = []): void
    {
        $this->db->insert('notifications', [
            'uuid' => Uuid::v7(), 'user_id' => $userId, 'type' => $type, 'title' => mb_substr($title, 0, 200),
            'body' => mb_substr($body, 0, 1000), 'action_url' => $actionUrl, 'data' => $data === [] ? null : $data, 'created_at' => now(),
        ]);
    }

    public function forUser(int $userId, int $limit = 20): array
    {
        return $this->db->fetchAll('SELECT uuid, type, title, body, action_url, read_at, created_at FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)), [$userId]);
    }

    public function unreadCount(int $userId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$userId]);
    }

    public function markRead(int $userId, ?string $uuid = null): void
    {
        if ($uuid === null) {
            $this->db->query('UPDATE notifications SET read_at = ? WHERE user_id = ? AND read_at IS NULL', [now(), $userId]);
        } else {
            $this->db->query('UPDATE notifications SET read_at = ? WHERE user_id = ? AND uuid = ?', [now(), $userId, $uuid]);
        }
    }
}
