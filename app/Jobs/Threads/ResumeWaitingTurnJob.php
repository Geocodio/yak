<?php

namespace App\Jobs\Threads;

use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tries again to start one turn that waits. Waking its sandbox can take minutes, so it never runs in the thread
 * driver: that one process reads the output of every thread, and all of them would stand still meanwhile.
 */
class ResumeWaitingTurnJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = PrepareThreadTurnJob::TIMEOUT_SECONDS;

    /** Only keeps the sweep from piling up jobs. The lock in ThreadTurns keeps a second worker off the turn, so this one may expire early. */
    public int $uniqueFor = 60;

    public function __construct(public readonly int $taskRunId)
    {
        $this->onQueue('yak-interactive');
    }

    public function uniqueId(): string
    {
        return (string) $this->taskRunId;
    }

    public function handle(ThreadTurns $turns): void
    {
        $turns->resume($this->taskRunId);
    }
}
