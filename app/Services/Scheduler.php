<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database\Database;
use App\Core\Queue\Queue;
use App\Jobs\CleanupJob;

/** Cron entrypoint (`php bin/console schedule:run` every minute). */
final class Scheduler
{
    public function __construct(private Database $db, private Queue $queue)
    {
    }

    public function run(?callable $out = null): void
    {
        $minute = (int) gmdate('i');
        $recovered = $this->queue->recoverStale((int) config('services.queue.stale_reservation_seconds', 300));
        $out && $out("Recovered {$recovered} stale job(s).");
        if ($minute === 0) {
            $this->queue->push(CleanupJob::class, [], 'cleanup', 0, 500);
            $out && $out('Queued hourly cleanup.');
        }
        $this->db->query("UPDATE subscriptions SET status = 'expired', updated_at = ? WHERE status IN ('active','past_due') AND current_period_end IS NOT NULL AND current_period_end < ? AND cancel_at_period_end = 1", [now(), now()]);
    }
}
