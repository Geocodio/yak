<?php

namespace App\Services\Threads;

use App\Enums\RunnerState;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Threads\Holds\StepHolds;

/**
 * Readies a thread for a dashboard Retry that starts over: the next turn runs
 * in a new Claude session on a clean tree.
 */
class ThreadRetryReset
{
    public function __construct(private readonly ThreadCommands $commands) {}

    public function prepare(YakTask $task): void
    {
        if ($task->thread_id === null) {
            return;
        }

        $thread = Thread::query()->find($task->thread_id);

        if ($thread === null || ! $thread->runs()->exists()) {
            return;
        }

        // The flag comes first: a turn that starts after it ends a runner that outlived the kill below.
        $thread->forceFill(['fresh_session_pending' => true])->save();
        // The next turn starts a new session that never saw the held steps; they end without an answer.
        app(StepHolds::class)->endFor($thread, endsUnsent: true);

        if ($thread->runner_state !== RunnerState::None) {
            rescue(fn () => $this->commands->kill($thread));
        }
    }
}
