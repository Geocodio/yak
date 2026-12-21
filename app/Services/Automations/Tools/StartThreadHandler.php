<?php

namespace App\Services\Automations\Tools;

use App\DataTransferObjects\YakToolResult;
use App\Enums\AutomationRunState;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Services\Automations\AutomationHandOff;
use App\Services\Threads\ThreadTurns;

/**
 * Serves the tool `start_thread`: the checks and the hand-off are in {@see AutomationHandOff}.
 *
 * Owner: handoff
 */
class StartThreadHandler
{
    public function __construct(private readonly AutomationHandOff $handOff) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(Thread $thread, array $input): YakToolResult
    {
        $run = $this->runOf($thread);
        $turn = $thread->isRoot() ? ThreadTurns::activeTurn($thread) : null;

        if ($run === null) {
            return new YakToolResult(true, 'start_thread is only for a run of an automation.');
        }

        // A thread it starts acts as the automation's person, so only the run's own work may start one: not a later turn
        // that a person asked for in the same thread, and nothing after the run ended.
        if ($run->state !== AutomationRunState::Running || ($turn !== null && ! $run->hasBegunBy($turn))) {
            return new YakToolResult(true, 'start_thread is only for the work of a run that is still going. Say in your answer what you would start, and a person can start it.');
        }

        return $this->handOff->start($run, $thread->rootThread(), $input);
    }

    /**
     * The run whose thread this is.
     */
    public static function runOf(Thread $thread): ?AutomationRun
    {
        $id = $thread->rootThread()->automation_run_id;

        return $id === null ? null : AutomationRun::query()->with('automation')->find($id);
    }
}
