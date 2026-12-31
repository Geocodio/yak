<?php

namespace App\Jobs\Reviews;

use App\Models\Repository;
use App\Services\Reviews\PullRequestSync;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Reads one pull request from GitHub again. Deliveries that arrive while it waits add no second job. */
class SyncPullRequestJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public int $uniqueFor = 600;

    public function __construct(public int $repositoryId, public int $number) {}

    public function uniqueId(): string
    {
        return "{$this->repositoryId}:{$this->number}";
    }

    public function handle(PullRequestSync $sync): void
    {
        $repository = Repository::selectable()->withoutVisibilityScope()->find($this->repositoryId);

        if ($repository !== null) {
            $sync->sync($repository, $this->number);
        }
    }
}
