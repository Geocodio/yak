<?php

use App\Enums\ThreadBlockReason;
use App\Enums\TurnState;
use App\Exceptions\TurnStuck;
use App\Models\TaskRun;
use App\Models\Thread;
use Illuminate\Support\Facades\Exceptions;

beforeEach(fn () => Exceptions::fake());

function waitingTurn(array $run = [], array $thread = []): TaskRun
{
    return TaskRun::factory()->create([
        'thread_id' => Thread::factory()->create($thread)->id,
        'turn_state' => TurnState::Running,
        'agent_started_at' => null,
        'created_at' => now()->subMinutes(4),
        'started_at' => now()->subMinutes(4),
        ...$run,
    ]);
}

/** Runs the check the way the scheduler does, once a minute. */
function checkEveryMinute(int $minutes): void
{
    foreach (range(1, $minutes) as $minute) {
        test()->artisan('yak:report-stuck-turns')->assertSuccessful();
        test()->travel(1)->minutes();
    }
}

it('reports a turn that Claude has not started on, once', function (TurnState $state) {
    waitingTurn(['turn_state' => $state]);

    checkEveryMinute(3);
    Exceptions::assertNothingReported();

    checkEveryMinute(5);
    Exceptions::assertReported(TurnStuck::class);
    Exceptions::assertReportedCount(1);
})->with([TurnState::Pending, TurnState::Running]);

it('leaves a turn alone that started, ended or waits for a known reason', function (array $run, array $thread) {
    waitingTurn($run, $thread);

    checkEveryMinute(5);

    Exceptions::assertNothingReported();
})->with([
    'started' => [fn () => ['agent_started_at' => now()], []],
    'ended' => [['turn_state' => TurnState::Failed], []],
    'blocked' => [[], ['blocked_reason' => ThreadBlockReason::UsageLimit]],
]);

it('counts from the moment a rebuild put the turn back to its start', function () {
    $run = waitingTurn();
    checkEveryMinute(2);

    $run->update(['turn_state' => TurnState::Pending, 'started_at' => now()]);
    checkEveryMinute(3);
    Exceptions::assertNothingReported();

    checkEveryMinute(1);
    Exceptions::assertReportedCount(1);
});

it('counts only the minutes since the last block ended', function () {
    $thread = waitingTurn()->thread;
    checkEveryMinute(2);

    $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForSandbox])->save();
    checkEveryMinute(5);

    $thread->forceFill(['blocked_reason' => null])->save();
    checkEveryMinute(3);
    Exceptions::assertNothingReported();

    checkEveryMinute(1);
    Exceptions::assertReportedCount(1);
});
