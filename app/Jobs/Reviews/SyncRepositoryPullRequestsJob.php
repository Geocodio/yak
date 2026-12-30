<?php

namespace App\Jobs\Reviews;

use App\Events\PullRequestsChanged;
use App\Models\Repository;
use App\Services\Reviews\PullRequestSync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Reads every open pull request of a repository: the first fill, and a daily check for missed deliveries. */
class SyncRepositoryPullRequestsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 180;

    /** The person who waits for it, whose page hears that it failed. */
    public function __construct(public int $repositoryId, public ?int $userId = null) {}

    public function uniqueId(): string
    {
        return (string) $this->repositoryId;
    }

    public function handle(PullRequestSync $sync): void
    {
        $repository = Repository::selectable()->withoutVisibilityScope()->find($this->repositoryId);

        if ($repository !== null) {
            $sync->syncRepository($repository);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $repository = Repository::query()->withoutVisibilityScope()->find($this->repositoryId);

        if ($repository === null) {
            return;
        }

        Cache::put(PullRequestSync::failedKey($repository), true, now()->addHour());

        if ($this->userId !== null) {
            rescue(fn () => PullRequestsChanged::dispatch($this->userId, ['reviewList']));
        }
    }
}
