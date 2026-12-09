<?php

namespace App\Jobs;

use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\QueuedMessageRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Restarts a thread's queue after a person woke its sandbox from a terminal or an SSH session. It asks the same
 * runner a finished turn and a Resume ask, so it starts nothing when no request waits, when the last turn was stopped
 * or failed, when a person paused the queue, when a decision holds it, or when a turn is already running.
 */
class StartQueuedRequestsAfterWakeJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('yak-claude');
    }

    public function handle(QueuedMessageRunner $runner): void
    {
        $thread = Thread::query()->find($this->threadId);

        if ($thread === null) {
            return;
        }

        $latestRun = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();

        // A stopped or failed turn leaves its waiting requests where they are: only a completed turn, or a thread
        // that has not run yet, hands over to the queue.
        if ($latestRun === null) {
            $runner->startNext($thread);
        } else {
            $runner->afterTurn($latestRun);
        }
    }
}
