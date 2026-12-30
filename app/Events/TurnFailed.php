<?php

namespace App\Events;

use App\Models\TaskRun;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A turn ended without finishing. A turn the runaway guard stopped also fires
 * this with turn_state StoppedByGuard; the after-turn listener skips such
 * turns, because the driver's GuardStopNotifier already asked the driving person
 * or the task's channel, and the person decides
 * whether to continue.
 */
class TurnFailed
{
    use Dispatchable;

    /**
     * @param  bool  $isRemoval  the turn was cut short because its thread is closed or deleted: listeners only tidy up, and start nothing
     * @param  bool  $isContinued  Yak goes on with the request in a new turn by itself, so nobody hears of a failure and no work follows this turn
     */
    public function __construct(public readonly TaskRun $run, public readonly bool $isRemoval = false, public readonly bool $isContinued = false) {}
}
