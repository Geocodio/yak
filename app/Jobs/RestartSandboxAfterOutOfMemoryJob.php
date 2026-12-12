<?php

namespace App\Jobs;

use App\Services\Threads\RunnerRecovery;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Restarts a thread's sandbox after it ran out of memory and then starts the runner again. The restart takes a
 * minute, so it runs here and not inside the thread lock that decided it.
 */
class RestartSandboxAfterOutOfMemoryJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $threadId) {}

    public function uniqueId(): string
    {
        return (string) $this->threadId;
    }

    public function handle(RunnerRecovery $recovery): void
    {
        $recovery->finishOutOfMemoryRestart($this->threadId);
    }
}
