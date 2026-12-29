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
    'new' => [fn () => ['created_at' => now()->subMinutes(2), 'started_at' => now()->subMinutes(2)], []],
    'started over by a rebuild' => [fn () => ['turn_state' => TurnState::Pending, 'started_at' => now()], []],
    'started' => [fn () => ['agent_started_at' => now()], []],
    'ended' => [['turn_state' => TurnState::Failed], []],
    'blocked' => [[], ['blocked_reason' => ThreadBlockReason::UsageLimit]],
]);
