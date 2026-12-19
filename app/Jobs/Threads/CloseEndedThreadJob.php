<?php

namespace App\Jobs\Threads;

use App\Models\Thread;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\ThreadCloser;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Closes a thread whose pull request just ended, away from the merge or the webhook that recorded it: the close saves
 * work and destroys the sandbox, which takes a while. A thread with repository rows closes only once its whole family
 * has ended ({@see ThreadPullRequestSync::closeThreadIfAllEnded()}); an older thread without rows closes on the merge.
 */
class CloseEndedThreadJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = ThreadActionJob::TIMEOUT_SECONDS;

    public function __construct(public readonly int $threadId, public readonly bool $hasRepositoryRows)
    {
        $this->onQueue('yak-interactive');
    }

    public function uniqueId(): string
    {
        return (string) $this->threadId;
    }

    public function handle(ThreadPullRequestSync $sync, ThreadCloser $closer): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread === null) {
            return;
        }

        // The family may still close through this thread even when the thread itself is closed already.
        if ($this->hasRepositoryRows) {
            $sync->closeThreadIfAllEnded($thread);

            return;
        }

        $closer->close($thread, 'pr_merged');
    }
}
