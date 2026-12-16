<?php

namespace App\Jobs\Threads;

use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Ssh\ShellLocks;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs when the warning to teammates' shells ends: freezes or closes them, then moves on the turn that waited.
 */
class EngageShellLocksJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(ShellLocks $locks, ThreadTurns $turns): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread === null || ! $locks->engage($thread)) {
            return;
        }

        $run = ThreadTurns::activeTurn($thread);

        if ($run instanceof TaskRun && in_array($run->turn_state, [TurnState::Pending, TurnState::WaitingForAccount, TurnState::WaitingForSandbox], true)) {
            $turns->prepare($run);
        }
    }
}
