<?php

use App\DataTransferObjects\AgentRunResult;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\TaskMetricsAccumulator;

function tasksG5Result(float $cost, string $session): AgentRunResult
{
    return new AgentRunResult(sessionId: $session, resultSummary: 'ok', costUsd: $cost, numTurns: 5, durationMs: 30000, isError: false, rawOutput: '{}');
}

it('adds a run to the totals of the task and keeps the right session', function (array $before, float $cost, string $session, bool $keepSession, float $total, string $kept) {
    $task = YakTask::factory()->create($before);

    TaskMetricsAccumulator::record($task, tasksG5Result($cost, $session), $keepSession);

    expect($task->refresh())
        ->session_id->toBe($kept)
        ->num_turns->toBe(($before['num_turns'] ?? 0) + 5)
        ->duration_ms->toBe(($before['duration_ms'] ?? 0) + 30000)
        ->and((float) $task->cost_usd)->toBe($total);
})->with([
    'the first run' => [[], 1.5, 'sess_a', false, 1.5, 'sess_a'],
    'a retry in a new session' => [['cost_usd' => 2.0, 'num_turns' => 20, 'duration_ms' => 120000, 'session_id' => 'sess_a'], 0.75, 'sess_b', false, 2.75, 'sess_b'],
    'a failed run without a session' => [['cost_usd' => 2.0, 'session_id' => 'sess_a'], 0.5, '', false, 2.5, 'sess_a'],
    'a run beside the task session' => [['cost_usd' => 1.0, 'num_turns' => 4, 'duration_ms' => 1000, 'session_id' => 'sess_fast'], 0.5, 'sess_deep', true, 1.5, 'sess_fast'],
]);

it('counts only the cost above what earlier runs of a resumed session reported', function () {
    $task = YakTask::factory()->create(['cost_usd' => 3.0, 'session_id' => 'sess_a']);
    foreach ([[$task->id, 'sess_a', 0.5], [$task->id, 'sess_a', 1.0], [$task->id, 'sess_other', 1.2], [YakTask::factory()->create()->id, 'sess_a', 1.3]] as [$id, $session, $cost]) {
        TaskRun::factory()->create(['yak_task_id' => $id, 'session_id' => $session, 'cost_usd' => $cost]);
    }

    TaskMetricsAccumulator::record($task, tasksG5Result(1.5, 'sess_a'));

    expect((float) $task->refresh()->cost_usd)->toBe(3.5);
});
