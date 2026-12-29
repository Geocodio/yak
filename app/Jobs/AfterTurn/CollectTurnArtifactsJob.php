<?php

namespace App\Jobs\AfterTurn;

use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\ThreadArtifacts;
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

    public function handle(SandboxServers $servers, ThreadArtifacts $artifacts): void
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

        $artifacts->collect($thread, $run);

        if ($run->turn_state === TurnState::Completed) {
            $artifacts->openPullRequestIfRequested($thread, $run);
        }
    }
}
