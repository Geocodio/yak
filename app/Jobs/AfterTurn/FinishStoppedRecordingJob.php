<?php

namespace App\Jobs\AfterTurn;

use App\Models\TaskRun;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\UnpushedCommits;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs after a recording was stopped for good: the pull request no longer promises a video, and the fixes that the
 * checks already committed are pushed. Work without a commit stays in the sandbox.
 */
class FinishStoppedRecordingJob implements ShouldQueue
{
    use Queueable;

    private const HOLDER = 'finish-stopped-recording';

    public int $timeout = 1800;

    /** The job releases itself while its sandbox waits for a place, and waiting is never a failure. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public function __construct(public readonly int $taskRunId)
    {
        $this->onQueue('yak-claude');
    }

    public function handle(WalkthroughTurn $walkthrough, ThreadSandbox $sandbox, UnpushedCommits $unpushed): void
    {
        $run = TaskRun::query()->find($this->taskRunId);
        $thread = $run?->thread()->withoutGlobalScopes()->first();

        if ($run === null || $thread === null || ! $thread->isOpen()) {
            return;
        }

        // A newer turn may have asked for a recording of its own by now.
        if ($walkthrough->isStoppedForGood($run)) {
            $walkthrough->afterStop($thread);
        }

        $task = $run->task;

        // The same turns push nothing here that push nothing when they end by themselves: work that only answers, a pull
        // request of somebody else, a task that moved to another thread.
        if ($task === null || $task->thread_id !== $thread->id || $task->answer_only || $task->targets_external_pr || $thread->lostPrivateAccess()) {
            return;
        }

        // A turn that never reached Claude committed nothing, and a thread that works again pushes at the end of its turn.
        if ($run->agent_started_at === null || ThreadTurns::activeTurn($thread) !== null) {
            return;
        }

        $sandbox->holdAwake($thread, $this->timeout, self::HOLDER);

        try {
            if (! $sandbox->ensureAwake($thread)->ready) {
                $this->release(30);

                return;
            }

            $unpushed->pushAfterTurn($thread->refresh(), commitsLooseFiles: false);
        } finally {
            $sandbox->releaseHold($thread, self::HOLDER);
            $sandbox->pauseIfIdle($thread);
        }
    }
}
