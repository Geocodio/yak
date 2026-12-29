<?php

use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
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

it('leaves a turn alone while its sandbox is built, until the step hangs', function (bool $isResearch) {
    $run = waitingTurn(['turn_state' => TurnState::Pending]);
    $builds = $run->thread;

    if ($isResearch) {
        $builds = Thread::factory()->create();
        $run->thread->update(['kind' => ThreadKind::Research, 'parent_thread_id' => $builds->id]);
    }

    $builds->restoreSteps()->create(['position' => 3, 'step' => RestoreStepName::RunSetupScript, 'status' => RestoreStepStatus::Running, 'started_at' => now()]);

    checkEveryMinute(10);
    Exceptions::assertNothingReported();

    checkEveryMinute(5);
    Exceptions::assertReportedCount(1);
})->with(['its own sandbox' => false, 'the sandbox of its parent' => true]);
