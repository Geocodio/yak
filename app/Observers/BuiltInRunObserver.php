<?php

namespace App\Observers;

use App\Models\YakTask;
use App\Services\Automations\BuiltInRuns;

/**
 * Ends the run of a built-in job on the board when its task ends.
 */
class BuiltInRunObserver
{
    public function updated(YakTask $task): void
    {
        if ($task->wasChanged('status')) {
            app(BuiltInRuns::class)->finished($task);
        }
    }
}
