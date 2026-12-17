<?php

namespace App\Jobs;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Makes a running sandbox ready for people's shells (a user per person, see {@see SandboxShellUser}) and heals the
 * workspace permissions, so no request waits on either. Runs when a sandbox starts, after a turn and when a shell
 * finds the sandbox not prepared.
 */
class PrepareShellUserJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** The setup (900 s) and the heal (600 s) run one after the other, plus the marker check. */
    public int $timeout = 1560;

    /** Held at least as long as the job can run, so a second job never starts under a running one. */
    public int $uniqueFor = 1560;

    public function __construct(public readonly int $threadId) {}

    public function uniqueId(): string
    {
        return (string) $this->threadId;
    }

    public function handle(SandboxManager $sandboxes): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread === null || $thread->sandbox_state !== ThreadSandboxState::Running) {
            return;
        }

        SandboxShellUser::ensureReady($sandboxes, $thread);
        SandboxShellUser::heal($sandboxes, $thread);
    }
}
