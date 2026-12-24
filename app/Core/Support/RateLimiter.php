<?php

declare(strict_types=1);

namespace App\Core\Support;

use App\Core\Database\Database;

/** Fixed-window rate limiter backed by the rate_limits table. */
final class RateLimiter
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Records a hit and returns the number of hits in the current window.
     */
    public function hit(string $key, int $decaySeconds): int
    {
        $hash = hash('sha256', $key);
        $now = time();
        $this->db->query(
            'INSERT INTO rate_limits (`key`, hits, reset_at) VALUES (:k, 1, :reset)
             ON DUPLICATE KEY UPDATE
                hits = IF(reset_at <= :now, 1, hits + 1),
                reset_at = IF(reset_at <= :now2, :reset2, reset_at)',
            ['k' => $hash, 'reset' => $now + $decaySeconds, 'now' => $now, 'now2' => $now, 'reset2' => $now + $decaySeconds]
        );
        return (int) $this->db->fetchValue('SELECT hits FROM rate_limits WHERE `key` = ?', [$hash]);
    }

    public function tooManyAttempts(string $key, int $maxAttempts): bool
    {
        $row = $this->db->fetch('SELECT hits, reset_at FROM rate_limits WHERE `key` = ?', [hash('sha256', $key)]);
        return $row !== null && (int) $row['reset_at'] > time() && (int) $row['hits'] >= $maxAttempts;
    }

    public function availableIn(string $key): int
    {
        $reset = (int) $this->db->fetchValue('SELECT reset_at FROM rate_limits WHERE `key` = ?', [hash('sha256', $key)]);
        return max(0, $reset - time());
    }

    public function clear(string $key): void
    {
        $this->db->delete('rate_limits', ['key' => hash('sha256', $key)]);
    }
}
