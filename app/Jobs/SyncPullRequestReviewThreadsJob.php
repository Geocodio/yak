<?php

namespace App\Jobs;

use App\Models\ActionRun;
use App\Services\Threads\PullRequests\TeammateReviewSync;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fetches what people said on one pull request a thread holds and stores it; {@see ReadPullRequestFeedbackJob} then reads
 * what it asks. A webhook queues it, since the fetch calls GitHub. A burst of review events for one pull request collapses into one waiting run; an
 * event that arrives while a run is fetching queues the next one.
 */
class SyncPullRequestReviewThreadsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public int $uniqueFor = 30;

    /** The run of the person who asked; a job that a webhook queued, or the previous release, has none. */
    public ?int $actionRunId = null;

    public function __construct(public string $repoFullName, public int $prNumber, ?int $actionRunId = null)
    {
        $this->actionRunId = $actionRunId;
        $this->onQueue('default');
    }

    public static function kind(int $threadRepositoryId): string
    {
        return "feedback-sync:{$threadRepositoryId}";
    }

    public function uniqueId(): string
    {
        // A run that a person waits for ends only with its own job, so that job never gives way to a waiting one.
        return "{$this->repoFullName}#{$this->prNumber}" . ($this->actionRunId === null ? '' : "#{$this->actionRunId}");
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
        $this->run()?->heartbeat();
        $sync->sync($this->repoFullName, $this->prNumber);
        $this->run()?->succeed();
    }

    public function failed(): void
    {
        app(TeammateReviewSync::class)->failed($this->repoFullName, $this->prNumber);
        $this->run()?->fail('GitHub did not answer.');
    }

    private function run(): ?ActionRun
    {
        return $this->actionRunId === null ? null : ActionRun::query()->find($this->actionRunId);
    }
}
