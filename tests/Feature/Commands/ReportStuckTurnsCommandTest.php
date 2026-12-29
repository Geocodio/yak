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

it('reports a turn that Claude has not started on, once', function (TurnState $state) {
    waitingTurn(['turn_state' => $state]);

    $this->artisan('yak:report-stuck-turns')->assertSuccessful();
    $this->artisan('yak:report-stuck-turns')->assertSuccessful();

    Exceptions::assertReported(TurnStuck::class);
    Exceptions::assertReportedCount(1);
})->with([TurnState::Pending, TurnState::Running]);

it('leaves a turn alone that is new, started, ended or waits for a known reason', function (array $run, array $thread) {
    waitingTurn($run, $thread);

    $this->artisan('yak:report-stuck-turns')->assertSuccessful();

    Exceptions::assertNothingReported();
})->with([
    'new' => [fn () => ['created_at' => now()->subMinutes(2)], []],
    'started' => [fn () => ['agent_started_at' => now()], []],
    'ended' => [['turn_state' => TurnState::Failed], []],
    'blocked' => [[], ['blocked_reason' => ThreadBlockReason::UsageLimit]],
]);

it('counts from the end of a known wait', function () {
    $run = waitingTurn(['turn_state' => TurnState::Pending, 'created_at' => now()->subHours(2)], ['blocked_reason' => ThreadBlockReason::UsageLimit]);
    $this->artisan('yak:report-stuck-turns')->assertSuccessful();
    $run->thread->update(['blocked_reason' => null]);

    $this->travel(2)->minutes();
    $this->artisan('yak:report-stuck-turns')->assertSuccessful();
    Exceptions::assertNothingReported();

    $this->travel(2)->minutes();
    $this->artisan('yak:report-stuck-turns')->assertSuccessful();
    Exceptions::assertReported(TurnStuck::class);
});

it('leaves a turn alone while its sandbox is built, until the step hangs', function (bool $isResearch) {
    $run = waitingTurn(['turn_state' => TurnState::Pending]);
    $builds = $run->thread;

    if ($isResearch) {
        $builds = Thread::factory()->create();
        $run->thread->update(['kind' => ThreadKind::Research, 'parent_thread_id' => $builds->id]);
    }

    $builds->restoreSteps()->create(['position' => 3, 'step' => RestoreStepName::RunSetupScript, 'status' => RestoreStepStatus::Running, 'started_at' => now()]);

    $this->artisan('yak:report-stuck-turns')->assertSuccessful();
    Exceptions::assertNothingReported();

    $this->travel(11)->minutes();
    $this->artisan('yak:report-stuck-turns')->assertSuccessful();
    Exceptions::assertReported(TurnStuck::class);
})->with(['its own sandbox' => false, 'the sandbox of its parent' => true]);
