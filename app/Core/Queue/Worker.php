<?php

declare(strict_types=1);

namespace App\Core\Queue;

use App\Core\Container;
use App\Core\Database\Database;
use App\Core\Support\Logger;
use Throwable;

final class Worker
{
    private bool $shouldStop = false;
    private string $id;

    public function __construct(private Container $container, private Queue $queue, private Database $db, private Logger $logger)
    {
        $this->id = gethostname() . ':' . getmypid();
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * @param list<string> $queues
     */
    public function run(array $queues, bool $once = false, int $sleep = 2, int $maxJobs = 0, ?callable $output = null): void
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->shouldStop = true);
            pcntl_signal(SIGINT, fn () => $this->shouldStop = true);
        }
        $processed = 0;
        $lastRecovery = 0;
        while (!$this->shouldStop) {
            if (time() - $lastRecovery > 60) {
                $recovered = $this->queue->recoverStale((int) config('services.queue.stale_reservation_seconds', 300));
                if ($recovered > 0) {
                    $this->logger->warning('Recovered stale jobs', ['count' => $recovered]);
                }
                $lastRecovery = time();
            }
            $job = $this->queue->reserve($queues, $this->id);
            if ($job === null) {
                if ($once) {
                    return;
                }
                sleep($sleep);
                continue;
            }
            $this->process($job, $output);
            $processed++;
            if ($once || ($maxJobs > 0 && $processed >= $maxJobs)) {
                return;
            }
        }
    }

    /** @param array<string, mixed> $job */
    public function process(array $job, ?callable $output = null): void
    {
        $class = (string) $job['job_class'];
        $output && $output(sprintf('[%s] Processing #%d %s (attempt %d)', gmdate('H:i:s'), $job['id'], $class, $job['attempts']));
        $start = microtime(true);
        try {
            if (!is_subclass_of($class, Job::class)) {
                throw new \RuntimeException("Job class {$class} is not a Job.");
            }
            /** @var Job $handler */
            $handler = $this->container->get($class);
            $handler->handle($job['payload'], new JobContext($this->db, (int) $job['id'], (int) $job['attempts'], $this->id));
            $this->queue->complete((int) $job['id']);
            $output && $output(sprintf('  done in %.2fs', microtime(true) - $start));
        } catch (JobCancelledException) {
            $this->queue->markCancelled((int) $job['id']);
            $output && $output('  cancelled');
        } catch (Throwable $e) {
            $willRetry = $this->queue->fail($job, $e->getMessage());
            $this->logger->error('Job failed', ['job_id' => $job['id'], 'class' => $class, 'retry' => $willRetry, 'exception' => $e]);
            if (!$willRetry && $this->container->get($class) instanceof FailableJob) {
                try {
                    $this->container->get($class)->failed($job['payload'], $e);
                } catch (Throwable $inner) {
                    $this->logger->error('Job failure handler threw', ['exception' => $inner]);
                }
            }
            $output && $output('  FAILED: ' . $e->getMessage() . ($willRetry ? ' (will retry)' : ' (dead)'));
        }
    }
}
