<?php

namespace App\Listeners;

use App\Events\TurnFailed;
use App\Services\Automations\Events\ThreadEventSource;

/**
 * A failed turn is the failure of a thread: automations that wait for `thread.failed` hear of it.
 */
class RecordThreadFailedEvent
{
    public function __construct(private readonly ThreadEventSource $events) {}

    public function handle(TurnFailed $event): void
    {
        if ($event->run->thread !== null && ! $event->isRemoval && ! $event->isContinued) {
            $this->events->failed($event->run->thread, $event->run->id);
        }
    }
}
