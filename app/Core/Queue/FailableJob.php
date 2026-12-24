<?php

declare(strict_types=1);

namespace App\Core\Queue;

use Throwable;

/** Jobs that need to update domain state once all retries are exhausted. */
interface FailableJob extends Job
{
    /** @param array<string, mixed> $payload */
    public function failed(array $payload, Throwable $e): void;
}
