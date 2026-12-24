<?php

declare(strict_types=1);

namespace App\Core\Queue;

use App\Core\Database\Database;

final class JobContext
{
    private int $lastHeartbeat = 0;

    public function __construct(private Database $db, public readonly int $jobId, public readonly int $attempt, public readonly string $workerId)
    {
    }

    /** Keeps the reservation alive for long-running jobs (FFmpeg renders). */
    public function heartbeat(): void
    {
        if (time() - $this->lastHeartbeat < 5) {
            return;
        }
        $this->lastHeartbeat = time();
        $this->db->query('UPDATE jobs SET heartbeat_at = ? WHERE id = ?', [now(), $this->jobId]);
    }

    public function isCancelled(): bool
    {
        return (bool) $this->db->fetchValue('SELECT cancel_requested FROM jobs WHERE id = ?', [$this->jobId]);
    }
}
