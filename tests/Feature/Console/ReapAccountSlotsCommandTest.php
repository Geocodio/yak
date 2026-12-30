<?php

use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Events\AccountSlotFreed;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\AuthProxyPlaceholders;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    Event::fake([AccountSlotFreed::class]);
    $this->account = ClaudeAccount::factory()->create();
});

function heldRun(array $attributes = []): TaskRun
{
    return TaskRun::factory()->create(array_merge([
        'claude_account_id' => test()->account->id,
        'account_slot_held_at' => now()->subMinutes(10),
        'finished_at' => null,
    ], $attributes));
}

function issueRunPlaceholder(TaskRun $run): string
{
    return app(AuthProxyPlaceholders::class)->issue('run:' . $run->id, test()->account, '10.0.0.5');
}

it('releases the slot and revokes the run placeholder of an expired one-shot run', function () {
    $run = heldRun(['oneshot_heartbeat_at' => now(), 'oneshot_deadline_at' => now()->subMinute()]);
    $placeholder = issueRunPlaceholder($run);

    $this->artisan('yak:reap-account-slots')->assertSuccessful();

    expect($run->fresh()->account_slot_held_at)->toBeNull()
        ->and(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.0.0.5'))->toBeNull();
    Event::assertDispatchedTimes(AccountSlotFreed::class, 1);
});

it('releases a one-shot run with no heartbeat for several minutes', function () {
    $run = heldRun(['oneshot_heartbeat_at' => now()->subMinutes(5), 'oneshot_deadline_at' => now()->addMinutes(30)]);

    $this->artisan('yak:reap-account-slots')->assertSuccessful();

    expect($run->fresh()->account_slot_held_at)->toBeNull();
});

it('keeps a live one-shot run', function () {
    $run = heldRun(['oneshot_heartbeat_at' => now()->subSeconds(20), 'oneshot_deadline_at' => now()->addMinutes(30)]);
    $placeholder = issueRunPlaceholder($run);

    $this->artisan('yak:reap-account-slots')->assertSuccessful();

    expect($run->fresh()->account_slot_held_at)->not->toBeNull()
        ->and(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.0.0.5'))->not->toBeNull();
    Event::assertNotDispatched(AccountSlotFreed::class);
});

it('releases a slot held by a terminal thread turn', function () {
    $run = heldRun(['thread_id' => Thread::factory()->create(['runner_state' => RunnerState::Idle])->id, 'turn_state' => TurnState::Completed]);

    $this->artisan('yak:reap-account-slots')->assertSuccessful();

    expect($run->fresh()->account_slot_held_at)->toBeNull();
});

it('releases a slot and revokes the thread placeholder when the thread runner is gone', function () {
    $thread = Thread::factory()->create(['runner_state' => RunnerState::None, 'sandbox_container' => 'c1']);
    $run = heldRun(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    $placeholder = app(AuthProxyPlaceholders::class)->issue($thread, $this->account, '10.0.0.5', 'c1');

    $this->artisan('yak:reap-account-slots')->assertSuccessful();

    expect($run->fresh()->account_slot_held_at)->toBeNull()
        ->and(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.0.0.5'))->toBeNull();
});

it('keeps the slot of a turn that waits for Claude, until its next try is long overdue', function () {
    $thread = Thread::factory()->create(['claude_account_id' => $this->account->id]);
    $thread->forceFill(['runner_state' => RunnerState::None])->save();
    $run = heldRun(['thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'claude_wait' => ['cause' => 'overloaded', 'since' => now()->toIso8601String(), 'waits' => 3, 'retryAt' => now()->addMinutes(20)->toIso8601String()]]);

    $this->travel(20)->minutes();
    $this->artisan('yak:reap-account-slots')->assertSuccessful();
    expect($run->fresh()->account_slot_held_at)->not->toBeNull();

    $this->travel(4)->minutes();
    $this->artisan('yak:reap-account-slots')->assertSuccessful();
    expect($run->fresh()->account_slot_held_at)->toBeNull();
});

it('keeps a running thread turn with a live runner', function () {
    $run = heldRun(['thread_id' => Thread::factory()->create(['runner_state' => RunnerState::Busy])->id, 'turn_state' => TurnState::Running]);

    $this->artisan('yak:reap-account-slots')->assertSuccessful();

    expect($run->fresh()->account_slot_held_at)->not->toBeNull();
    Event::assertNotDispatched(AccountSlotFreed::class);
});

it('keeps a slot held by a turn waiting for a sandbox', function () {
    $run = heldRun(['thread_id' => Thread::factory()->create(['runner_state' => RunnerState::None])->id, 'turn_state' => TurnState::WaitingForSandbox]);

    $this->artisan('yak:reap-account-slots')->assertSuccessful();

    expect($run->fresh()->account_slot_held_at)->not->toBeNull();
    Event::assertNotDispatched(AccountSlotFreed::class);
});

it('keeps a slot acquired less than two minutes ago', function () {
    $run = heldRun([
        'account_slot_held_at' => now()->subSeconds(30),
        'thread_id' => Thread::factory()->create(['runner_state' => RunnerState::None])->id,
        'turn_state' => TurnState::Running,
    ]);

    $this->artisan('yak:reap-account-slots')->assertSuccessful();

    expect($run->fresh()->account_slot_held_at)->not->toBeNull();
});

it('is idempotent', function () {
    heldRun(['oneshot_deadline_at' => now()->subMinute()]);

    $this->artisan('yak:reap-account-slots')->assertSuccessful();
    $this->artisan('yak:reap-account-slots')->assertSuccessful();

    Event::assertDispatchedTimes(AccountSlotFreed::class, 1);
});

it('is scheduled every minute', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'yak:reap-account-slots'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('* * * * *');
});

function reaperWaiterOn(Thread $thread): TaskRun
{
    return TaskRun::factory()->create([
        'claude_account_id' => test()->account->id, 'thread_id' => $thread->id,
        'turn_state' => TurnState::WaitingForAccount, 'finished_at' => null,
    ]);
}

it('fails waiters on closed threads and leaves blocked and healthy waiters alone', function () {
    $closed = Thread::factory()->create(['status' => ThreadStatus::Closed, 'lock_holder' => ThreadLockHolder::Sandbox]);
    $closedWaiter = reaperWaiterOn($closed);
    $kept = collect([null, ThreadBlockReason::UsageLimit, ThreadBlockReason::RestoreFailed])
        ->map(fn ($reason) => reaperWaiterOn(Thread::factory()->create(['blocked_reason' => $reason])));

    $this->artisan('yak:reap-account-slots')->expectsOutputToContain('Cleared 1 stale waiter(s)')->assertSuccessful();

    expect($closedWaiter->fresh()->turn_state)->toBe(TurnState::Failed)
        ->and($closed->fresh()->lock_holder)->toBe(ThreadLockHolder::None);
    $kept->each(fn (TaskRun $run) => expect($run->fresh()->turn_state)->toBe(TurnState::WaitingForAccount));
});
