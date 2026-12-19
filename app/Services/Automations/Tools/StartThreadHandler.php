<?php

namespace App\Services\Automations\Tools;

use App\DataTransferObjects\YakToolResult;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Services\Automations\AutomationHandOff;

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

        return $run === null ? new YakToolResult(true, 'start_thread is only for a run of an automation.') : $this->handOff->start($run, $thread->rootThread(), $input);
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
