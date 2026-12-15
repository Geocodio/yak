<?php

namespace App\Jobs;

use App\Channels\Sentry\Service;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Deletes Yak's Sentry alerts after their repository is gone. It carries the workflow ids because the rows that held them are deleted with the repository.
 */
class DeleteSentryWorkflowsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $backoff = 60;

    /**
     * @param  list<string>  $workflowIds
     */
    public function __construct(public readonly array $workflowIds) {}

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('sentry-alerts'))->releaseAfter(15)->expireAfter(180)];
    }

    /** A job released while it waits for the lock is not a failure; only thrown exceptions count against maxExceptions. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    public function handle(Service $sentry): void
    {
        if (! $sentry->canSyncAlerts()) {
            return;
        }

        foreach ($this->workflowIds as $workflowId) {
            $sentry->deleteWorkflow($workflowId);
        }
    }
}
