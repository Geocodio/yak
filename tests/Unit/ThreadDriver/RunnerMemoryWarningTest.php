<?php

use App\Services\Threads\TurnTracker;
use Carbon\CarbonImmutable;

it('keeps the memory warning of the runner out of the turn messages and ends after Claude answers it', function (): void {
    $tracker = new TurnTracker(30);
    $at = CarbonImmutable::now();
    $tracker->track('prompt');
    $tracker->apply(['type' => 'command_lifecycle', 'command_uuid' => 'prompt', 'state' => 'completed'], $at);
    $tracker->apply(['type' => 'command_lifecycle', 'command_uuid' => 'runner-warning', 'state' => 'queued'], $at);
    $tracker->apply(['type' => 'runner', 'event' => 'memory_pressure', 'uuid' => 'runner-warning'], $at);
    $tracker->apply(['type' => 'command_lifecycle', 'command_uuid' => 'runner-warning', 'state' => 'started'], $at);
    $tracker->apply(['type' => 'result', 'session_id' => 's', 'total_cost_usd' => 0.1, 'is_error' => false], $at);

    // That result belongs to the reply the warning interrupted; Claude answers the warning next.
    expect($tracker->tick($at->addSeconds(31))->ended)->toBeFalse();

    $tracker->apply(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Freed memory.']]]], $at->addSeconds(40));
    $tracker->apply(['type' => 'result', 'session_id' => 's', 'total_cost_usd' => 0.2, 'is_error' => false], $at->addSeconds(41));

    expect($tracker->tick($at->addSeconds(71))->ended)->toBeTrue()
        ->and($tracker->state()['uuids'])->not->toHaveKey('runner-warning');
});
