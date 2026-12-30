<?php

namespace App\Jobs\Threads;

use App\Models\TaskRun;
use App\Services\ClaudeAccounts\ThreadAccountSwitch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * A turn reached the limit of the account that its thread had already switched away from: it goes on with the new one.
 */
class ContinueSwitchedThreadJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $taskRunId)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(ThreadAccountSwitch $switch): void
    {
        $run = TaskRun::query()->find($this->taskRunId);

        if ($run !== null) {
            $switch->continueAfter($run);
        }
    }

    /** The job died, for example at its timeout, before it could say that the turn does not go on. */
    public function failed(?Throwable $exception): void
    {
        $run = TaskRun::query()->find($this->taskRunId);

        if ($run !== null) {
            app(ThreadAccountSwitch::class)->reportNotContinued($run);
        }
    }
}
