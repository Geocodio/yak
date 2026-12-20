<?php

namespace App\Jobs;

use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Pulls one shared file from the sandbox while Claude's turn is still running, so a new version reaches every open
 * page within seconds. The runner in the sandbox watches `shared/` and names each new or changed file. Changes of the
 * same file that arrive before the job runs collapse into one job. The turn-end collection finds the same bytes and
 * adds no version.
 */
class CollectSharedFileJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Covers the id pass of up to 30 seconds and the sandbox transfer around it; the default worker timeout is 30. */
    public int $timeout = 90;

    /** `$onlyIfChanged` does nothing; it stays so that a job queued by either of two running releases can be read. */
    public function __construct(
        public readonly int $threadId,
        public readonly int $taskRunId,
        public readonly string $name,
        public readonly bool $onlyIfChanged = false,
    ) {}

    public function uniqueId(): string
    {
        return "{$this->threadId}:{$this->name}:" . ($this->onlyIfChanged ? 'changed' : 'always');
    }

    public function handle(ThreadArtifacts $artifacts): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);
        $run = TaskRun::query()->find($this->taskRunId);

        if ($thread === null || $run === null || $run->turn_state !== TurnState::Running || $thread->status !== ThreadStatus::Open) {
            return;
        }

        try {
            $artifacts->collectShared($thread, [$this->name], $run, waitSeconds: 5);
        } catch (LockTimeoutException) {
            $this->release(3);

            return;
        }

        ThreadShowChanged::publish($thread->id);
    }
}
