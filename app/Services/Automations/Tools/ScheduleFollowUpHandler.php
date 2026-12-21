<?php

namespace App\Services\Automations\Tools;

use App\DataTransferObjects\YakToolResult;
use App\Enums\AutomationRunState;
use App\Models\Thread;
use App\Services\Automations\AutomationFollowUps;
use App\Services\Threads\ThreadTurns;

/**
 * Serves the tool `schedule_follow_up`: one more run of the automation in a number of days.
 *
 * Owner: handoff
 */
class ScheduleFollowUpHandler
{
    public function __construct(private readonly AutomationFollowUps $followUps) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(Thread $thread, array $input): YakToolResult
    {
        $run = StartThreadHandler::runOf($thread);
        $turn = $thread->isRoot() ? ThreadTurns::activeTurn($thread) : null;
        $days = $input['in_days'] ?? null;
        $why = trim((string) ($input['why'] ?? ''));

        if ($run === null) {
            return new YakToolResult(true, 'schedule_follow_up is only for a run of an automation.');
        }

        // A follow-up is a run in the automation's name, so as with start_thread only the run's own work may plan one.
        if ($run->state !== AutomationRunState::Running || ($turn !== null && ! $run->hasBegunBy($turn))) {
            return new YakToolResult(true, 'schedule_follow_up is only for the work of a run that is still going.');
        }

        if (! is_numeric($days) || (int) $days < 1 || (int) $days > 30 || $why === '') {
            return new YakToolResult(true, 'schedule_follow_up needs in_days from 1 to 30 and a note on why.');
        }

        $refusal = $this->followUps->schedule($run, (int) $days, mb_substr($why, 0, 500));

        return $refusal === null ? new YakToolResult(false, "A follow-up run is planned in {$days} days. It counts toward the runs a day.") : new YakToolResult(true, $refusal);
    }
}
