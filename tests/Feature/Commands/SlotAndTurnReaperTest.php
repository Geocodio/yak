<?php

use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Events\AccountSlotFreed;
use App\Exceptions\TurnStuck;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\AuthProxyPlaceholders;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

function slotRun(array $attributes = []): TaskRun
{
    return TaskRun::factory()->create([
        'claude_account_id' => ClaudeAccount::factory()->create()->id,
        'account_slot_held_at' => now()->subMinutes(10),
        'finished_at' => null,
        ...$attributes,
    ]);
}

function slotThread(RunnerState $runner, ThreadStatus $status = ThreadStatus::Open): int
{
    return Thread::factory()->create(['runner_state' => $runner, 'status' => $status])->id;
}

it('frees the slot of a run that died, once', function (Closure $attributes) {
    Event::fake([AccountSlotFreed::class]);
    $run = slotRun($attributes());

    $this->artisan('yak:reap-account-slots')->expectsOutputToContain('Reaped 1 account slot(s).')->assertSuccessful();
    $this->artisan('yak:reap-account-slots')->expectsOutputToContain('Reaped 0 account slot(s).')->assertSuccessful();

    expect($run->fresh()->account_slot_held_at)->toBeNull();
    Event::assertDispatchedTimes(AccountSlotFreed::class, 1);
})->with([
    'a one-shot past its deadline' => fn () => ['oneshot_heartbeat_at' => now(), 'oneshot_deadline_at' => now()->subMinute()],
    'a one-shot without a heartbeat for five minutes' => fn () => ['oneshot_heartbeat_at' => now()->subMinutes(5), 'oneshot_deadline_at' => now()->addMinutes(30)],
    'a finished one-shot' => fn () => ['oneshot_heartbeat_at' => now(), 'finished_at' => now()],
    'an ended turn' => fn () => ['thread_id' => slotThread(RunnerState::Idle), 'turn_state' => TurnState::Completed],
    'a running turn whose runner is gone' => fn () => ['thread_id' => slotThread(RunnerState::None), 'turn_state' => TurnState::Running],
    'a turn of a closed thread' => fn () => ['thread_id' => slotThread(RunnerState::Busy, ThreadStatus::Closed), 'turn_state' => TurnState::Running],
]);

it('keeps the slot of a run that lives or waits on purpose', function (Closure $attributes) {
    Event::fake([AccountSlotFreed::class]);
    $run = slotRun($attributes());

    $this->artisan('yak:reap-account-slots')->assertSuccessful();

    expect($run->fresh()->account_slot_held_at)->not->toBeNull();
    Event::assertNotDispatched(AccountSlotFreed::class);
})->with([
    'a one-shot with a recent heartbeat' => fn () => ['oneshot_heartbeat_at' => now()->subSeconds(20), 'oneshot_deadline_at' => now()->addMinutes(30)],
    'a turn with a live runner' => fn () => ['thread_id' => slotThread(RunnerState::Busy), 'turn_state' => TurnState::Running],
    'a turn waiting for a sandbox' => fn () => ['thread_id' => slotThread(RunnerState::None), 'turn_state' => TurnState::WaitingForSandbox],
    'taken thirty seconds ago' => fn () => ['account_slot_held_at' => now()->subSeconds(30), 'thread_id' => slotThread(RunnerState::None), 'turn_state' => TurnState::Running],
]);

it('revokes the placeholder of what died and only of that', function () {
    $placeholders = app(AuthProxyPlaceholders::class);
    $account = ClaudeAccount::factory()->create();
    $dead = slotRun(['oneshot_deadline_at' => now()->subMinute()]);
    $live = slotRun(['oneshot_heartbeat_at' => now(), 'oneshot_deadline_at' => now()->addHour()]);
    $gone = Thread::factory()->create(['runner_state' => RunnerState::None, 'sandbox_container' => 'c1']);
    slotRun(['thread_id' => $gone->id, 'turn_state' => TurnState::Running]);
    $idle = Thread::factory()->create(['runner_state' => RunnerState::Idle, 'sandbox_container' => 'c2']);
    slotRun(['thread_id' => $idle->id, 'turn_state' => TurnState::Completed]);
    $ofDead = $placeholders->issue('run:' . $dead->id, $account, '10.0.0.1');
    $ofLive = $placeholders->issue('run:' . $live->id, $account, '10.0.0.2');
    $ofGone = $placeholders->issue($gone, $account, '10.0.0.3', 'c1');
    $ofIdle = $placeholders->issue($idle, $account, '10.0.0.4', 'c2');

    $this->artisan('yak:reap-account-slots')->assertSuccessful();

    expect($placeholders->resolve($ofDead, '10.0.0.1'))->toBeNull()
        ->and($placeholders->resolve($ofLive, '10.0.0.2'))->not->toBeNull()
        ->and($placeholders->resolve($ofGone, '10.0.0.3'))->toBeNull()
        ->and($placeholders->resolve($ofIdle, '10.0.0.4'))->not->toBeNull();
});

it('keeps the slot of a turn that waits for Claude until its next try is long overdue', function () {
    $run = slotRun(['thread_id' => slotThread(RunnerState::None), 'turn_state' => TurnState::Running, 'claude_wait' => ['cause' => 'overloaded', 'since' => now()->toIso8601String(), 'waits' => 3, 'retryAt' => now()->addMinutes(20)->toIso8601String()]]);

    $this->travel(20)->minutes();
    $this->artisan('yak:reap-account-slots')->assertSuccessful();
    expect($run->fresh()->account_slot_held_at)->not->toBeNull();

    $this->travel(4)->minutes();
    $this->artisan('yak:reap-account-slots')->assertSuccessful();
    expect($run->fresh()->account_slot_held_at)->toBeNull();
});

it('fails the waiters of closed threads and leaves those of open threads', function () {
    $waiter = fn (Thread $thread): TaskRun => slotRun(['thread_id' => $thread->id, 'account_slot_held_at' => null, 'turn_state' => TurnState::WaitingForAccount]);
    $closed = Thread::factory()->create(['status' => ThreadStatus::Closed, 'lock_holder' => ThreadLockHolder::Sandbox]);
    $closedWaiter = $waiter($closed);
    $kept = array_map(fn (?ThreadBlockReason $reason) => $waiter(Thread::factory()->create(['blocked_reason' => $reason])), [null, ThreadBlockReason::UsageLimit, ThreadBlockReason::RestoreFailed]);

    $this->artisan('yak:reap-account-slots')->expectsOutputToContain('Cleared 1 stale waiter(s).')->assertSuccessful();

    expect($closedWaiter->fresh()->turn_state)->toBe(TurnState::Failed)
        ->and($closed->fresh()->lock_holder)->toBe(ThreadLockHolder::None);
    foreach ($kept as $run) {
        expect($run->fresh()->turn_state)->toBe(TurnState::WaitingForAccount);
    }
});

function unstartedTurn(array $run = [], array $thread = []): TaskRun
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
function checkStuckTurnsFor(int $minutes): void
{
    foreach (range(1, $minutes) as $minute) {
        test()->artisan('yak:report-stuck-turns')->assertSuccessful();
        test()->travel(1)->minutes();
    }
}

it('reports a turn that Claude has not started on, once', function (TurnState $state) {
    Exceptions::fake();
    $run = unstartedTurn(['turn_state' => $state]);

    checkStuckTurnsFor(3);
    Exceptions::assertNothingReported();

    checkStuckTurnsFor(5);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (TurnStuck $stuck): bool => $stuck->getMessage() === "Claude has not started on turn {$run->id} of thread {$run->thread_id} after 3 minutes.");
})->with([TurnState::Pending, TurnState::Running]);

it('does not report a turn that started, ended or waits for a known reason', function (Closure $run, array $thread) {
    Exceptions::fake();
    unstartedTurn($run(), $thread);

    checkStuckTurnsFor(5);

    Exceptions::assertNothingReported();
})->with([
    'started' => [fn () => ['agent_started_at' => now()], []],
    'ended' => [fn () => ['turn_state' => TurnState::Failed], []],
    'blocked' => [fn () => [], ['blocked_reason' => ThreadBlockReason::UsageLimit]],
]);

it('counts from the moment a rebuild put the turn back to its start', function () {
    Exceptions::fake();
    $run = unstartedTurn();
    checkStuckTurnsFor(2);

    $run->update(['turn_state' => TurnState::Pending, 'started_at' => now()]);
    checkStuckTurnsFor(3);
    Exceptions::assertNothingReported();

    checkStuckTurnsFor(1);
    Exceptions::assertReportedCount(1);
});

it('counts only the minutes since the last block ended', function () {
    Exceptions::fake();
    $thread = unstartedTurn()->thread;
    checkStuckTurnsFor(2);
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForSandbox])->save();
    checkStuckTurnsFor(5);
    $thread->forceFill(['blocked_reason' => null])->save();

    checkStuckTurnsFor(3);
    Exceptions::assertNothingReported();
    checkStuckTurnsFor(1);
    Exceptions::assertReportedCount(1);
});

it('does not report a turn while its sandbox is built, until the step hangs', function (bool $isResearch) {
    Exceptions::fake();
    $run = unstartedTurn(['turn_state' => TurnState::Pending]);
    $builds = $run->thread;

    if ($isResearch) {
        $builds = Thread::factory()->create();
        $run->thread->update(['kind' => ThreadKind::Research, 'parent_thread_id' => $builds->id]);
    }

    $builds->restoreSteps()->create(['position' => 3, 'step' => RestoreStepName::RunSetupScript, 'status' => RestoreStepStatus::Running, 'started_at' => now()]);

    checkStuckTurnsFor(10);
    Exceptions::assertNothingReported();

    checkStuckTurnsFor(5);
    Exceptions::assertReportedCount(1);
})->with(['its own sandbox' => false, 'the sandbox of its parent' => true]);
