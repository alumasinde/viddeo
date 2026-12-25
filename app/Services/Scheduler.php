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
        $billing = app(\App\Services\Payments\BillingService::class)->runLifecycle();
        $out && ($billing['past_due'] || $billing['expired']) && $out("Subscriptions: {$billing['past_due']} past due, {$billing['expired']} expired.");
    }
}
