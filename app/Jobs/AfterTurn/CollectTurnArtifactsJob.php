<?php

namespace App\Jobs\AfterTurn;

use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadSandbox;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Collects the files of a turn that ended while the server of its sandbox did not answer. It waits for that server for a
 * day; the files of a sandbox that was given up meanwhile are gone.
 */
class CollectTurnArtifactsJob implements ShouldQueue
{
    use Queueable;

    private const int RETRY_SECONDS = 60;

    private const string HOLDER = 'collect-turn-artifacts';

    public int $timeout = 600;

    public int $maxExceptions = 3;

    public function __construct(public readonly int $taskRunId)
    {
        $this->onQueue('yak-claude');
        $this->delay(self::RETRY_SECONDS);
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(SandboxServers $servers, ThreadSandbox $sandbox, ThreadArtifacts $artifacts): void
    {
        $run = TaskRun::query()->with('thread')->find($this->taskRunId);
        $thread = $run?->thread;

        if ($run === null || $thread === null || $thread->isWithoutSandbox()) {
            return;
        }

        if (! $servers->isReachable($thread->sandboxServer())) {
            $this->release(self::RETRY_SECONDS);

            return;
        }

        // The files went with the sandbox that is being replaced.
        if ($thread->hasUnfinishedRestore()) {
            return;
        }

        $sandbox->holdAwake($thread, $this->timeout, self::HOLDER);

        try {
            // The sandbox may have been paused meanwhile, or stopped when its server started again.
            if (! $sandbox->ensureAwake($thread)->ready) {
                $this->release(self::RETRY_SECONDS);

                return;
            }

            $artifacts->collect($thread, $run);
        } finally {
            $sandbox->releaseHold($thread, self::HOLDER);
            rescue(fn () => $sandbox->pauseIfIdle($thread->refresh()));
        }

        if ($run->turn_state === TurnState::Completed) {
            $artifacts->openPullRequestIfRequested($thread, $run);
        }
    }
}
