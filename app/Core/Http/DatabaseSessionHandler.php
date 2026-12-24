<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Database\Database;
use SessionHandlerInterface;

/**
 * Stores sessions in user_sessions so administrators can see and revoke them
 * and so sessions survive across multiple web servers. The session id is
 * stored as a SHA-256 hash: a database leak does not reveal live session ids.
 */
final class DatabaseSessionHandler implements SessionHandlerInterface
{
    private ?int $userId = null;
    private string $ip = '';
    private string $userAgent = '';

    public function __construct(private Database $db, private int $lifetime)
    {
    }

    public function setContext(?int $userId, string $ip, string $userAgent): void
    {
        $this->userId = $userId;
        $this->ip = $ip;
        $this->userAgent = $userAgent;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $row = $this->db->fetch(
            'SELECT payload, last_activity FROM user_sessions WHERE id = ? AND revoked_at IS NULL',
            [hash('sha256', $id)]
        );
        if ($row === null || (int) $row['last_activity'] < time() - $this->lifetime) {
            return '';
        }
        return (string) $row['payload'];
    }

    public function write(string $id, string $data): bool
    {
        $this->db->query(
            'INSERT INTO user_sessions (id, user_id, ip_address, user_agent, payload, last_activity, created_at)
             VALUES (:id, :uid, :ip, :ua, :payload, :la, :created)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), ip_address = VALUES(ip_address),
                user_agent = VALUES(user_agent), payload = VALUES(payload), last_activity = VALUES(last_activity)',
            [
                'id' => hash('sha256', $id),
                'uid' => $this->userId,
                'ip' => $this->ip,
                'ua' => $this->userAgent,
                'payload' => $data,
                'la' => time(),
                'created' => now(),
            ]
        );
        return true;
    }

    public function destroy(string $id): bool
    {
        $this->db->delete('user_sessions', ['id' => hash('sha256', $id)]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        return $this->db->query('DELETE FROM user_sessions WHERE last_activity < ?', [time() - $this->lifetime])->rowCount();
    }
}
