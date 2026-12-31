<?php

use App\Models\TaskRun;
use App\Services\Threads\TurnResult;

it('reports no duration for a turn whose agent never started', function (): void {
    $run = new TaskRun;
    $run->last_result_event = ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'All done', 'session_id' => 's1'];

    expect(TurnResult::toAgentRunResult($run)->durationMs)->toBe(0);
});
