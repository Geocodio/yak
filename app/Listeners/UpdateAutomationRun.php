<?php

namespace App\Listeners;

use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Services\Automations\AutomationOutcomes;

/**
 * When a turn of an automation thread ends, settles the run it belongs to.
 */
class UpdateAutomationRun
{
    public function __construct(private readonly AutomationOutcomes $outcomes) {}

    public function handleCompleted(TurnCompleted $event): void
    {
        if ($event->run->thread !== null && $event->run->thread->automation_run_id !== null) {
            $this->outcomes->turnEnded($event->run->thread, $event->run);
        }
    }

    public function handleFailed(TurnFailed $event): void
    {
        if (! $event->isContinued && $event->run->thread !== null && $event->run->thread->automation_run_id !== null) {
            $this->outcomes->turnFailed($event->run->thread, $event->run, $event->isRemoval);
        }
    }
}
