<?php

namespace App\Jobs\Automations;

use App\Enums\AutomationRunState;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Services\Automations\AutomationRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Goes on with a run that a web request recorded: its code steps read GitHub and CI, then the thread starts.
 */
class ProceedAutomationRunJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $runId, public ?int $continuedThreadId = null) {}

    public function handle(AutomationRunner $runner): void
    {
        $run = AutomationRun::query()->with('automation')->find($this->runId);

        if ($run === null || $run->state !== AutomationRunState::Waiting) {
            return;
        }

        $continued = $this->continuedThreadId === null ? null : Thread::query()->withoutGlobalScopes()->find($this->continuedThreadId);

        $runner->proceed($run->automation, $run, $run->payload, $run->reading, null, $continued);
    }
}
