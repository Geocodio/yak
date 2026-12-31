<?php

use App\DataTransferObjects\AgentRunResult;
use App\Enums\StopKind;

it('asks the person for a smaller task only when a run used up its budget or turns', function (string $subtype, float $costUsd, int $turns, StopKind $kind) {
    $result = new AgentRunResult('', '', $costUsd, $turns, 1000, true, '{}', $subtype);

    expect($result->stop()->kind)->toBe($kind);
})->with([
    'budget used up' => ['error_during_execution', 5.0, 80, StopKind::NeedsYou],
    'turns used up' => ['error_max_turns', 1.0, 300, StopKind::NeedsYou],
    'any other failure' => ['error_during_execution', 0.0, 0, StopKind::YakStopped],
]);
