<?php

namespace App\Services\Automations\Tools;

use App\DataTransferObjects\YakToolResult;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Threads\ThreadTurns;

/**
 * Serves `finish_run`: the last call of a run of an automation.
 *
 * Owner: lifecycle
 */
class FinishRunHandler
{
    public function __construct(private readonly AutomationOutcomes $outcomes) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(Thread $thread, array $input): YakToolResult
    {
        $run = $thread->isRoot() ? $this->runOf($thread) : null;
        $run = in_array($run?->thread_id, [null, $thread->id], true) ? $run : null;
        $turn = ThreadTurns::activeTurn($thread);

        // The turn of a person in the thread never ends a run that still waits behind it.
        if ($run === null || ($turn !== null && ! $run->hasBegunBy($turn))) {
            return new YakToolResult(true, 'This thread is not a run of an automation, so there is nothing to finish.');
        }

        // `finished` behaves like `result` until the lifecycle work gives it its own meaning.
        $outcome = in_array($input['outcome'] ?? null, ['result', 'finished'], true) ? 'result' : 'nothing';
        $this->outcomes->finish($run, $thread, $outcome, isset($input['headline']) ? (string) $input['headline'] : null);

        return new YakToolResult(false, 'The run is recorded. End your turn now.');
    }

    public function runOf(Thread $root): ?AutomationRun
    {
        return $root->automation_run_id === null ? null : AutomationRun::query()->with('automation')->find($root->automation_run_id);
    }
}
