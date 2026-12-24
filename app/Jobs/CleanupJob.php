<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Queue\Job;
use App\Core\Queue\JobContext;
use App\Services\Media\StorageCleanupService;

final class CleanupJob implements Job
{
    public function __construct(private StorageCleanupService $cleanup)
    {
    }

    public function handle(array $payload, JobContext $context): void
    {
        $this->cleanup->run();
    }
}
