<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Queue\FailableJob;
use App\Core\Queue\Job;
use App\Core\Queue\JobContext;
use App\Services\Ai\AiService;
use Throwable;

/** Runs image generation, text-to-speech or transcription for a queued ai_requests row. */
final class AiMediaJob implements Job, FailableJob
{
    public function __construct(private AiService $ai)
    {
    }

    public function handle(array $payload, JobContext $context): void
    {
        $this->ai->runMedia((int) $payload['ai_request_id']);
    }

    public function failed(array $payload, Throwable $e): void
    {
        $this->ai->markFailed((int) $payload['ai_request_id'], $e->getMessage());
    }
}
