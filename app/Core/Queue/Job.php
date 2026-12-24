<?php

declare(strict_types=1);

namespace App\Core\Queue;

/**
 * A background job. Implementations receive their payload and a context that
 * lets them report progress and check for cancellation.
 */
interface Job
{
    /** @param array<string, mixed> $payload */
    public function handle(array $payload, JobContext $context): void;
}
