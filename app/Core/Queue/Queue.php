<?php

declare(strict_types=1);

namespace App\Core\Queue;

use App\Core\Database\Database;
use App\Core\Support\Uuid;

/**
 * Database-backed job queue. Workers reserve jobs with
 * SELECT ... FOR UPDATE SKIP LOCKED so multiple workers can run safely.
 */
final class Queue
{
    public const QUEUES = ['default', 'media', 'render', 'cleanup', 'ai'];

    public function __construct(private Database $db)
    {
    }

    /**
     * @param class-string<Job> $jobClass
     * @param array<string, mixed> $payload
     */
    public function push(string $jobClass, array $payload = [], string $queue = 'default', int $delaySeconds = 0, int $priority = 100, ?int $maxAttempts = null): int
    {
        if (!in_array($queue, self::QUEUES, true)) {
            throw new \InvalidArgumentException("Unknown queue [{$queue}].");
        }
        return $this->db->insert('jobs', [
            'uuid' => Uuid::v7(),
            'queue' => $queue,
            'job_class' => $jobClass,
            'payload' => $payload,
            'status' => 'pending',
            'priority' => $priority,
            'attempts' => 0,
            'max_attempts' => $maxAttempts ?? (int) config('services.queue.default_max_attempts', 3),
            'available_at' => gmdate('Y-m-d H:i:s', time() + $delaySeconds),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Atomically reserves the next available job.
     *
     * @param list<string> $queues
     * @return array<string, mixed>|null
     */
    public function reserve(array $queues, string $workerId): ?array
    {
        return $this->db->transaction(function (Database $db) use ($queues, $workerId) {
            $placeholders = implode(',', array_fill(0, count($queues), '?'));
            $job = $db->fetch(
                "SELECT * FROM jobs
                 WHERE queue IN ({$placeholders}) AND status = 'pending' AND available_at <= ?
                 ORDER BY priority ASC, id ASC
                 LIMIT 1
                 FOR UPDATE SKIP LOCKED",
                [...$queues, now()]
            );
            if ($job === null) {
                return null;
            }
            $db->query(
                "UPDATE jobs SET status = 'running', attempts = attempts + 1, reserved_at = ?, reserved_by = ?, heartbeat_at = ?, updated_at = ? WHERE id = ?",
                [now(), $workerId, now(), now(), $job['id']]
            );
            $job['attempts'] = (int) $job['attempts'] + 1;
            $job['payload'] = json_decode((string) $job['payload'], true) ?: [];
            return $job;
        });
    }

    public function complete(int $id): void
    {
        $this->db->query("UPDATE jobs SET status = 'completed', completed_at = ?, last_error = NULL, updated_at = ? WHERE id = ?", [now(), now(), $id]);
    }

    /**
     * Retries with backoff until max_attempts, then marks the job dead.
     *
     * @param array<string, mixed> $job
     * @return bool true if the job will be retried
     */
    public function fail(array $job, string $error): bool
    {
        $attempts = (int) $job['attempts'];
        $max = (int) $job['max_attempts'];
        $error = mb_substr($error, 0, 4000);
        if ($attempts < $max) {
            $backoff = (array) config('services.queue.retry_backoff_seconds', [30]);
            $delay = (int) ($backoff[min($attempts - 1, count($backoff) - 1)] ?? 60);
            $this->db->query(
                "UPDATE jobs SET status = 'pending', available_at = ?, last_error = ?, reserved_by = NULL, updated_at = ? WHERE id = ?",
                [gmdate('Y-m-d H:i:s', time() + $delay), $error, now(), $job['id']]
            );
            return true;
        }
        $this->db->query("UPDATE jobs SET status = 'dead', failed_at = ?, last_error = ?, updated_at = ? WHERE id = ?", [now(), $error, now(), $job['id']]);
        return false;
    }

    public function cancel(int $id): void
    {
        $this->db->query("UPDATE jobs SET cancel_requested = 1, status = IF(status = 'pending', 'cancelled', status), updated_at = ? WHERE id = ?", [now(), $id]);
    }

    public function markCancelled(int $id): void
    {
        $this->db->query("UPDATE jobs SET status = 'cancelled', updated_at = ? WHERE id = ?", [now(), $id]);
    }

    /** Releases jobs whose worker died (no heartbeat) so they are retried. */
    public function recoverStale(int $staleSeconds): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - $staleSeconds);
        return $this->db->query(
            "UPDATE jobs SET status = IF(attempts >= max_attempts, 'dead', 'pending'),
                failed_at = IF(attempts >= max_attempts, ?, failed_at),
                last_error = CONCAT('Worker stopped responding (', COALESCE(reserved_by, '?'), ')'),
                reserved_by = NULL, available_at = ?, updated_at = ?
             WHERE status = 'running' AND heartbeat_at < ?",
            [now(), now(), now(), $cutoff]
        )->rowCount();
    }

    /** Manually retry a dead job (admin "failed job recovery"). */
    public function retry(int $id): void
    {
        $this->db->query(
            "UPDATE jobs SET status = 'pending', attempts = 0, available_at = ?, failed_at = NULL, cancel_requested = 0, updated_at = ? WHERE id = ? AND status IN ('dead', 'cancelled')",
            [now(), now(), $id]
        );
    }
}
