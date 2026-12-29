<?php

use App\DataTransferObjects\TurnTrackerChange;
use App\Enums\TurnMessageState;
use App\Services\ClaudeAccounts\AccountFailureKind;
use App\Services\ClaudeAccounts\ClaudeApiError;
use App\Services\Threads\TurnTracker;
use Carbon\CarbonImmutable;

function turnTrackerNew(): TurnTracker
{
    return new TurnTracker(30);
}

function turnTrackerBase(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-01-01T00:00:00Z');
}

function turnTrackerAt(int $seconds): CarbonImmutable
{
    return turnTrackerBase()->addSeconds($seconds);
}

/** @return array<string, mixed> */
function turnTrackerResultLine(array $extra = []): array
{
    return ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'session_id' => 's1', ...$extra];
}

/** @return array<string, mixed> */
function turnTrackerLifecycle(string $uuid, string $state): array
{
    return ['type' => 'command_lifecycle', 'command_uuid' => $uuid, 'state' => $state];
}

it('has an empty none change', function () {
    $change = TurnTrackerChange::none();

    expect($change->ended)->toBeFalse()
        ->and($change->uuidStates)->toBe([])
        ->and($change->resultCount)->toBe(0)
        ->and($change->failure)->toBeNull()
        ->and($change->costDeltaUsd)->toBe(0.0)
        ->and($change->waitingOnBackgroundTask)->toBeFalse();
});

it('ends no earlier than the grace window after the last result', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(0));

    expect($tracker->tick(turnTrackerAt(29))->ended)->toBeFalse();
    expect($tracker->tick(turnTrackerAt(30))->ended)->toBeTrue();
    expect($tracker->tick(turnTrackerAt(60))->ended)->toBeFalse();
});

it('does not end before any result', function () {
    expect(turnTrackerNew()->tick(turnTrackerAt(999))->ended)->toBeFalse();
});

it('restarts the clock on a tool_result', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(0));
    $tracker->apply(['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'x']]]], turnTrackerAt(10));

    expect($tracker->tick(turnTrackerAt(30))->ended)->toBeFalse();
    expect($tracker->tick(turnTrackerAt(40))->ended)->toBeTrue();
});

it('is blocked by an open tool_use until its result arrives', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 't1']]]], turnTrackerAt(0));
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(1));
    $tracker->apply(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 't2']]]], turnTrackerAt(2));

    expect($tracker->tick(turnTrackerAt(100))->ended)->toBeFalse();

    $tracker->apply(['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 't2']]]], turnTrackerAt(110));
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(111));
    expect($tracker->tick(turnTrackerAt(141))->ended)->toBeTrue();
});

it('keeps the turn open when Claude writes on after a result that an interruption drew', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(['type' => 'runner', 'event' => 'memory_pressure', 'uuid' => 'warning'], turnTrackerAt(0));
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(5));
    $tracker->apply(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 't1']]]], turnTrackerAt(10));
    $tracker->apply(['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 't1']]]], turnTrackerAt(20));

    // A long model reply streams no tool results; the reply has no result of its own yet.
    expect($tracker->tick(turnTrackerAt(200))->ended)->toBeFalse();

    $tracker = TurnTracker::fromState(json_decode(json_encode($tracker->state()), true));
    expect($tracker->tick(turnTrackerAt(300))->ended)->toBeFalse();

    $tracker->apply(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Done.']]]], turnTrackerAt(310));
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(311));
    expect($tracker->tick(turnTrackerAt(340))->ended)->toBeFalse();
    expect($tracker->tick(turnTrackerAt(341))->ended)->toBeTrue();
});

it('keeps the turn open while Claude starts its answer to a memory warning', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(['type' => 'runner', 'event' => 'memory_pressure', 'uuid' => 'warning'], turnTrackerAt(0));
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(5));

    // Claude's first block after the interrupt can stream for longer than the grace window.
    expect($tracker->tick(turnTrackerAt(200))->ended)->toBeFalse();

    $tracker->apply(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Freed memory.']]]], turnTrackerAt(210));
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(211));
    expect($tracker->tick(turnTrackerAt(241))->ended)->toBeTrue();
});

it('ends after a stop that cancels a queued memory warning', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(['type' => 'runner', 'event' => 'memory_pressure', 'uuid' => 'warning'], turnTrackerAt(0));
    $tracker->apply(turnTrackerResultLine(['subtype' => 'error_during_execution', 'is_error' => true]), turnTrackerAt(1));
    $tracker->apply(['type' => 'runner', 'event' => 'interrupted'], turnTrackerAt(2));

    expect($tracker->tick(turnTrackerAt(31))->ended)->toBeTrue();
});

it('lets an agent write after the result without holding the turn open', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(0));
    $tracker->apply(['type' => 'assistant', 'parent_tool_use_id' => 'agent', 'message' => ['content' => [['type' => 'text', 'text' => 'step']]]], turnTrackerAt(5));

    expect($tracker->tick(turnTrackerAt(30))->ended)->toBeTrue();
});

it('drops a reply that a lost runner generation never finished', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(0));
    $tracker->apply(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Working']]]], turnTrackerAt(5));
    $tracker->abandonStarted(turnTrackerAt(10));

    expect($tracker->tick(turnTrackerAt(40))->ended)->toBeTrue();
});

it('waits on background tasks and restarts the clock when they clear', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(0));
    $tracker->apply(['type' => 'system', 'subtype' => 'background_tasks_changed', 'tasks' => [['task_id' => 'a']]], turnTrackerAt(5));

    $change = $tracker->tick(turnTrackerAt(100));
    expect($change->ended)->toBeFalse()->and($change->waitingOnBackgroundTask)->toBeTrue();

    $tracker->apply(['type' => 'system', 'subtype' => 'background_tasks_changed', 'tasks' => []], turnTrackerAt(200));
    expect($tracker->tick(turnTrackerAt(229))->ended)->toBeFalse();
    expect($tracker->tick(turnTrackerAt(230))->ended)->toBeTrue();
});

it('is blocked by a tracked uuid that is still sent or queued', function () {
    $tracker = turnTrackerNew();
    $tracker->track('u1');
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(0));

    expect($tracker->tick(turnTrackerAt(100))->ended)->toBeFalse();

    $tracker->apply(turnTrackerLifecycle('u1', 'queued'), turnTrackerAt(101));
    expect($tracker->tick(turnTrackerAt(200))->ended)->toBeFalse();

    $tracker->apply(turnTrackerLifecycle('u1', 'completed'), turnTrackerAt(201));
    expect($tracker->tick(turnTrackerAt(201))->ended)->toBeTrue();
});

it('absorbs a steer sent inside the window into the same turn', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(0));
    $tracker->track('steer');
    $tracker->apply(turnTrackerLifecycle('steer', 'queued'), turnTrackerAt(5));
    $tracker->apply(turnTrackerLifecycle('steer', 'started'), turnTrackerAt(6));
    $tracker->apply(turnTrackerLifecycle('steer', 'completed'), turnTrackerAt(20));
    $change = $tracker->apply(turnTrackerResultLine(), turnTrackerAt(21));

    expect($change->resultCount)->toBe(2);
    expect($tracker->tick(turnTrackerAt(50))->ended)->toBeFalse();
    $end = $tracker->tick(turnTrackerAt(51));
    expect($end->ended)->toBeTrue()->and($end->resultCount)->toBe(2);
});

it('treats cancelled as terminal and never moves a uuid backward', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(turnTrackerLifecycle('u', 'started'), turnTrackerAt(0));

    expect($tracker->apply(turnTrackerLifecycle('u', 'queued'), turnTrackerAt(1))->uuidStates)->toBe([]);
    expect($tracker->apply(turnTrackerLifecycle('u', 'cancelled'), turnTrackerAt(2))->uuidStates)->toBe(['u' => TurnMessageState::Cancelled]);
    expect($tracker->apply(turnTrackerLifecycle('u', 'started'), turnTrackerAt(3))->uuidStates)->toBe([]);

    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(4));
    expect($tracker->tick(turnTrackerAt(34))->ended)->toBeTrue();
});

it('ends an interrupted turn without a failure', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(['type' => 'runner', 'event' => 'interrupted'], turnTrackerAt(0));
    $change = $tracker->apply(['type' => 'result', 'subtype' => 'error_during_execution', 'is_error' => true], turnTrackerAt(1));

    expect($change->failure)->toBeNull()->and($change->resultCount)->toBe(1);
    $end = $tracker->tick(turnTrackerAt(31));
    expect($end->ended)->toBeTrue()->and($end->failure)->toBeNull();
});

it('ends on runner exit without a failure', function () {
    $change = turnTrackerNew()->apply(['type' => 'broker.runner_exited', 'exit_code' => 137], turnTrackerAt(0));

    expect($change->ended)->toBeTrue()->and($change->failure)->toBeNull();
});

it('ends immediately on a usage limit with resetsAt from the rejected rate limit event', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'rejected', 'resetsAt' => 1893456000, 'rateLimitType' => 'five_hour']], turnTrackerAt(0));
    $change = $tracker->apply(turnTrackerResultLine(['is_error' => true, 'api_error_status' => 429, 'api_error' => 'usage_limit_reached']), turnTrackerAt(1));

    expect($change->ended)->toBeTrue()
        ->and($change->failure->kind)->toBe(AccountFailureKind::UsageLimit)
        ->and($change->failure->resetsAt->getTimestamp())->toBe(1893456000)
        ->and($change->failure->rateLimitType)->toBe('five_hour');
    expect($tracker->apply(turnTrackerResultLine(), turnTrackerAt(2))->ended)->toBeFalse();
});

it('ends immediately on an authentication failure', function () {
    $change = turnTrackerNew()->apply(turnTrackerResultLine(['is_error' => true, 'api_error_status' => 401]), turnTrackerAt(0));

    expect($change->ended)->toBeTrue()->and($change->failure->kind)->toBe(AccountFailureKind::AuthFailed);
});

it('ends immediately when the auth proxy refuses the placeholder', function () {
    $change = turnTrackerNew()->apply(turnTrackerResultLine(['is_error' => true, 'api_error_status' => 403, 'api_error' => 'request_forbidden']), turnTrackerAt(0));

    expect($change->ended)->toBeTrue()->and($change->failure->kind)->toBe(AccountFailureKind::ProxyRejected);
});

it('ends immediately, without blaming the account, when the API does not answer', function (int $status, ClaudeApiError $error) {
    $tracker = turnTrackerNew();
    $change = $tracker->apply(turnTrackerResultLine(['is_error' => true, 'api_error_status' => $status]), turnTrackerAt(0));

    expect($change->ended)->toBeTrue()->and($change->failure)->toBeNull()->and($change->apiError)->toBe($error);
})->with([[429, ClaudeApiError::RateLimited], [529, ClaudeApiError::Overloaded], [500, ClaudeApiError::ServerError]]);

it('sums cost deltas across two results in one turn', function () {
    $tracker = turnTrackerNew();
    $first = $tracker->apply(turnTrackerResultLine(['total_cost_usd' => 0.5]), turnTrackerAt(0));
    $second = $tracker->apply(turnTrackerResultLine(['total_cost_usd' => 0.75]), turnTrackerAt(1));

    expect($first->costDeltaUsd)->toBe(0.5)->and($second->costDeltaUsd)->toBe(0.25);
});

it('continues identically after a state round trip', function () {
    $lines = [
        [turnTrackerLifecycle('u', 'queued'), 0],
        [['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 't']]]], 1],
        [['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'rejected', 'resetsAt' => 1893456000]], 2],
        [turnTrackerLifecycle('u', 'completed'), 3],
        [turnTrackerResultLine(['total_cost_usd' => 1.0]), 4],
    ];

    $whole = turnTrackerNew();
    $split = turnTrackerNew();
    foreach ($lines as $index => [$line, $seconds]) {
        $whole->apply($line, turnTrackerAt($seconds));
        $split->apply($line, turnTrackerAt($seconds));
        if ($index === 2) {
            $split = TurnTracker::fromState(json_decode(json_encode($split->state()), true));
        }
    }

    expect($split->state())->toEqual($whole->state());

    $final = turnTrackerResultLine(['is_error' => true, 'api_error_status' => 429, 'api_error' => 'usage_limit_reached', 'total_cost_usd' => 1.5]);
    $a = $whole->apply($final, turnTrackerAt(5));
    $b = TurnTracker::fromState(json_decode(json_encode($split->state()), true))->apply($final, turnTrackerAt(5));

    expect($b)->toEqual($a)->and($b->failure->resetsAt->getTimestamp())->toBe(1893456000);
});

it('cancels started uuids and open tool uses on a new runner generation', function () {
    $tracker = turnTrackerNew();
    $tracker->track('p1');
    $tracker->apply(turnTrackerLifecycle('p1', 'started'), turnTrackerAt(0));
    $tracker->apply(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 't1']]]], turnTrackerAt(1));

    $tracker->abandonStarted(turnTrackerAt(5));

    expect($tracker->state()['uuids']['p1'])->toBe('cancelled')
        ->and($tracker->state()['open_tool_uses'])->toBe([])
        ->and($tracker->state()['last_activity_at'])->toBe(turnTrackerAt(5)->toIso8601String());
});

it('keeps sent uuids when abandoning started ones', function () {
    $tracker = turnTrackerNew();
    $tracker->track('p1');

    $tracker->abandonStarted(turnTrackerAt(0));

    expect($tracker->state()['uuids']['p1'])->toBe('sent');
});

it('reopens a tracker ended by a runner exit', function () {
    $tracker = turnTrackerNew();
    $tracker->apply(['type' => 'broker.runner_exited'], turnTrackerAt(0));

    $tracker->abandonStarted(turnTrackerAt(1));

    expect($tracker->state()['ended'])->toBeFalse()
        ->and($tracker->state()['runner_exited'])->toBeFalse();
});

/** @return array<string, mixed> */
function turnTrackerBackgroundTasks(string ...$types): array
{
    return ['type' => 'system', 'subtype' => 'background_tasks_changed', 'tasks' => array_map(fn (string $type, int $index): array => ['task_id' => "t{$index}", 'task_type' => $type], $types, array_keys($types))];
}

it('waits on a background agent by default and ignores it when asked to', function () {
    $waiting = new TurnTracker(30);
    $ignoring = new TurnTracker(30, ignoresAgentTasks: true);

    foreach ([$waiting, $ignoring] as $tracker) {
        $tracker->apply(turnTrackerBackgroundTasks('local_agent', 'local_workflow'), turnTrackerAt(0));
        $tracker->apply(turnTrackerResultLine(), turnTrackerAt(1));
    }

    expect($waiting->tick(turnTrackerAt(60))->ended)->toBeFalse()
        ->and($ignoring->tick(turnTrackerAt(60))->ended)->toBeTrue();
});

it('still waits on a background command while ignoring agents', function () {
    $tracker = new TurnTracker(30, ignoresAgentTasks: true);
    $tracker->apply(turnTrackerBackgroundTasks('local_agent', 'local_bash'), turnTrackerAt(0));
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(1));

    expect($tracker->tick(turnTrackerAt(60))->ended)->toBeFalse()
        ->and($tracker->state()['background_task_count'])->toBe(1);

    $tracker->apply(turnTrackerBackgroundTasks('local_agent'), turnTrackerAt(61));

    expect($tracker->tick(turnTrackerAt(100))->ended)->toBeTrue();
});

it('keeps ignoring agent tasks after the state is stored and restored', function () {
    $restored = TurnTracker::fromState((new TurnTracker(30, ignoresAgentTasks: true))->state());
    $restored->apply(turnTrackerBackgroundTasks('local_agent'), turnTrackerAt(0));
    $restored->apply(turnTrackerResultLine(), turnTrackerAt(1));

    expect($restored->tick(turnTrackerAt(60))->ended)->toBeTrue()
        ->and(TurnTracker::fromState(['grace_seconds' => 30])->state()['ignores_agent_tasks'])->toBeFalse();
});

function trackerWithResultAt(CarbonImmutable $at, int $graceSeconds = 30, int $waitingRequestGraceSeconds = 2): TurnTracker
{
    $tracker = new TurnTracker($graceSeconds, waitingRequestGraceSeconds: $waitingRequestGraceSeconds);
    $tracker->apply(turnTrackerResultLine(), $at);

    return $tracker;
}

it('ends after the short settle time following the result when a request waits', function () {
    $tracker = trackerWithResultAt($at = turnTrackerAt(0));
    $tracker->requestWaiting(true);

    expect($tracker->tick($at->addSecond())->ended)->toBeFalse()
        ->and($tracker->tick($at->addSeconds(2))->ended)->toBeTrue();
});

it('settles for the configured time when a request waits', function () {
    $tracker = trackerWithResultAt($at = turnTrackerAt(0), waitingRequestGraceSeconds: 5);
    $tracker->requestWaiting(true);

    expect($tracker->tick($at->addSeconds(4))->ended)->toBeFalse()
        ->and($tracker->tick($at->addSeconds(5))->ended)->toBeTrue();
});

it('never settles for longer than the normal grace window', function () {
    $tracker = trackerWithResultAt($at = turnTrackerAt(0), graceSeconds: 1, waitingRequestGraceSeconds: 5);
    $tracker->requestWaiting(true);

    expect($tracker->tick($at->addSecond())->ended)->toBeTrue();
});

it('keeps the settle time after the state is stored and restored', function () {
    $stored = trackerWithResultAt($at = turnTrackerAt(0), waitingRequestGraceSeconds: 7)->state();
    $restored = TurnTracker::fromState($stored);
    $restored->requestWaiting(true);

    expect($stored['waiting_request_grace_seconds'])->toBe(7)
        ->and($restored->tick($at->addSeconds(6))->ended)->toBeFalse()
        ->and($restored->tick($at->addSeconds(7))->ended)->toBeTrue()
        ->and(TurnTracker::fromState(['grace_seconds' => 30])->state()['waiting_request_grace_seconds'])->toBe(2);
});

it('does not end before any result when a request waits', function () {
    $tracker = new TurnTracker(30);
    $tracker->requestWaiting(true);

    expect($tracker->tick(turnTrackerAt(999))->ended)->toBeFalse();
});

it('still waits on an open tool call when a request waits', function () {
    $tracker = trackerWithResultAt($at = turnTrackerAt(0));
    $tracker->apply(['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 't1']]]], $at);
    $tracker->requestWaiting(true);

    expect($tracker->tick($at->addMinutes(5))->ended)->toBeFalse();
});

it('still waits on a background task when a request waits', function () {
    $tracker = new TurnTracker(30);
    $tracker->apply(turnTrackerBackgroundTasks('local_bash'), turnTrackerAt(0));
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(1));
    $tracker->requestWaiting(true);

    expect($tracker->tick(turnTrackerAt(300))->ended)->toBeFalse();
});

it('keeps the grace window when nothing waits', function () {
    $tracker = trackerWithResultAt($at = turnTrackerAt(0));

    expect($tracker->tick($at->addSeconds(29))->ended)->toBeFalse()
        ->and($tracker->tick($at->addSeconds(30))->ended)->toBeTrue();
});

it('restores the grace window after a request stops waiting', function () {
    $tracker = trackerWithResultAt($at = turnTrackerAt(0));
    $tracker->requestWaiting(true);
    $tracker->requestWaiting(false);

    expect($tracker->tick($at->addSeconds(5))->ended)->toBeFalse();
});

it('keeps the turn open while Claude\'s agents run and a request waits', function () {
    $tracker = new TurnTracker(30, ignoresAgentTasks: true);
    $tracker->apply(turnTrackerBackgroundTasks('local_agent'), turnTrackerAt(0));
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(1));
    $tracker->requestWaiting(true);

    $held = $tracker->tick(turnTrackerAt(300));

    expect($held->ended)->toBeFalse()
        ->and($held->waitingOnBackgroundTask)->toBeTrue();

    $tracker->apply(turnTrackerBackgroundTasks(), turnTrackerAt(301));

    expect($tracker->tick(turnTrackerAt(303))->ended)->toBeTrue();
});

it('keeps the agent count after the state is stored and restored', function () {
    $tracker = new TurnTracker(30, ignoresAgentTasks: true);
    $tracker->apply(turnTrackerBackgroundTasks('local_agent', 'local_workflow', 'local_bash'), turnTrackerAt(0));
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(1));
    $restored = TurnTracker::fromState($tracker->state());
    $restored->requestWaiting(true);

    expect($tracker->state()['agent_task_count'])->toBe(2)
        ->and($restored->tick(turnTrackerAt(300))->ended)->toBeFalse();
});

it('ends under running agents when nothing waits', function () {
    $tracker = new TurnTracker(30, ignoresAgentTasks: true);
    $tracker->apply(turnTrackerBackgroundTasks('local_agent'), turnTrackerAt(0));
    $tracker->apply(turnTrackerResultLine(), turnTrackerAt(1));

    expect($tracker->tick(turnTrackerAt(60))->ended)->toBeTrue();
});
