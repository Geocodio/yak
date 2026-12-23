<?php

namespace App\Jobs\Threads;

use App\Jobs\CheckCiStartedJob;
use App\Services\Threads\PullRequests\CommitChecks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs a few minutes after a commit starts waiting for its checks. When GitHub shows no CI of any kind for it, nothing
 * will ever report, so the pull request stops waiting now instead of after the CI timeout. {@see CheckCiStartedJob}
 * does the same for a commit that a task waits for.
 */
class CheckCommitChecksStartedJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public function __construct(public readonly int $threadRepositoryId, public readonly string $commitSha)
    {
        $this->onQueue('default');
        $this->delay((int) config('yak.ci_start_grace_seconds', 180));
    }

    public function handle(CommitChecks $checks): void
    {
        $row = $checks->waitingRows()->firstWhere('id', $this->threadRepositoryId);

        if ($row !== null && $row->last_pushed_sha === $this->commitSha) {
            $checks->settleUnchecked($row);
        }
    }
}
