<?php

namespace App\Jobs;

use App\Services\Threads\PullRequests\TeammateReviewSync;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fetches what people said on one pull request a thread holds, stores it and reads what it asks. A webhook queues it,
 * since the fetch calls GitHub. A burst of review events for one pull request collapses into one waiting run; an
 * event that arrives while a run is fetching queues the next one.
 */
class SyncPullRequestReviewThreadsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public int $uniqueFor = 30;

    public function __construct(public string $repoFullName, public int $prNumber)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return "{$this->repoFullName}#{$this->prNumber}";
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(TeammateReviewSync $sync): void
    {
        $sync->sync($this->repoFullName, $this->prNumber);
    }

    public function failed(): void
    {
        app(TeammateReviewSync::class)->failed($this->repoFullName, $this->prNumber);
    }
}
