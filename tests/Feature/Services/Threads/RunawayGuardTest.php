<?php

use App\Models\TaskRun;
use App\Services\Threads\RunawayGuard;
use Carbon\CarbonImmutable;

beforeEach(function () {
    config(['yak.max_turns' => 10, 'yak.threads.turn_wall_clock_minutes' => 60]);
});

/**
 * A run that is never saved, of work Yak started by itself unless the attributes say otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function runawayGuardRun(array $attributes = []): TaskRun
{
    return (new TaskRun)->forceFill(['source' => 'sentry', 'thread_id' => 1, 'agent_started_at' => CarbonImmutable::now(), ...$attributes]);
}

it('stops at the step limit, with the steps a person added', function (array $attributes, int $steps, ?string $expected) {
    expect((new RunawayGuard)->check(runawayGuardRun($attributes), CarbonImmutable::now(), $steps))->toBe($expected);
})->with([
    'below the limit' => [[], 9, null],
    'at the limit' => [[], 10, RunawayGuard::ASSISTANT_TURNS],
    'above the limit' => [[], 11, RunawayGuard::ASSISTANT_TURNS],
    'below the raised limit' => [['extra_turns' => 10], 19, null],
    'at the raised limit' => [['extra_turns' => 10], 20, RunawayGuard::ASSISTANT_TURNS],
    'a flaky test' => [['source' => 'flaky-test'], 10, RunawayGuard::ASSISTANT_TURNS],
    'a preview repair' => [['source' => 'preview-repair'], 10, RunawayGuard::ASSISTANT_TURNS],
    'a run outside a thread' => [['source' => 'dashboard', 'thread_id' => null], 10, RunawayGuard::ASSISTANT_TURNS],
    'a dashboard thread' => [['source' => 'dashboard'], 5000, null],
    'a Slack thread' => [['source' => 'slack'], 5000, null],
    'a Linear thread' => [['source' => 'linear'], 5000, null],
    'a person replying in a Sentry thread' => [['driver_user_id' => 7], 5000, null],
]);

it('stops at the wall clock limit, counted from the start of the agent or else of the run', function (?int $agentSeconds, ?int $runSeconds, int $steps, ?string $expected) {
    $now = CarbonImmutable::now();
    $run = runawayGuardRun([
        'agent_started_at' => $agentSeconds === null ? null : now()->subSeconds($agentSeconds),
        'started_at' => $runSeconds === null ? null : now()->subSeconds($runSeconds),
    ]);

    expect((new RunawayGuard)->check($run, $now, $steps))->toBe($expected);
})->with([
    'a second short' => [3599, null, 0, null],
    'at the limit' => [3600, null, 0, RunawayGuard::WALL_CLOCK],
    'only the run has started' => [null, 5400, 0, RunawayGuard::WALL_CLOCK],
    'no start time' => [null, null, 0, null],
    'the step limit comes first when both are reached' => [18000, null, 50, RunawayGuard::ASSISTANT_TURNS],
]);

it('says why it paused the turn', function () {
    $guard = new RunawayGuard;
    $rest = ' Yak keeps everything it has done so far. Reply or press Keep going to pick up where it stopped.';

    expect($guard->message(RunawayGuard::ASSISTANT_TURNS, 10))->toBe('Yak paused this turn after 10 steps.' . $rest)
        ->and($guard->message(RunawayGuard::WALL_CLOCK, 10))->toBe('Yak paused this turn after 60 minutes.' . $rest);
});
