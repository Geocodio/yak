<?php

use App\DataTransferObjects\TurnTrackerChange;
use App\Enums\ClaudeAccountStatus;
use App\Enums\NotificationType;
use App\Enums\QueuePauseReason;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\ContinueSwitchedThreadJob;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\ClaudeAccounts\AccountFailure;
use App\Services\ClaudeAccounts\AccountFailureKind;
use App\Services\ClaudeAccounts\UsageLimitNotice;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\GuardStopNotifier;
use App\Services\Threads\RunawayGuard;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnTracker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * A running turn that guards nothing else: it is past the wall clock after 241 minutes.
 */
function threadDriverGuardTick(): void
{
    test()->travel(241)->minutes();
    app(ThreadDriver::class)->tick();
}

it('completes a turn once, releases its slot and lock, and syncs the session without pausing the sandbox', function (): void {
    Queue::fake();
    Event::fake([TurnCompleted::class, TurnFailed::class]);
    $concurrency = Mockery::mock(AccountConcurrency::class);
    $concurrency->shouldReceive('release')->once();
    app()->instance(AccountConcurrency::class, $concurrency);
    $sessions = Mockery::mock(SessionFileSync::class);
    $sessions->shouldReceive('syncFromSandbox')->once();
    app()->instance(SessionFileSync::class, $sessions);
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldNotReceive('pauseIfIdle');
    $sandbox->shouldReceive('holdAwake', 'releaseHold');
    app()->instance(ThreadSandbox::class, $sandbox);
    [$thread, $run] = runningTurnFor();

    replayRunnerFixture($thread, 'natural-turn-end');
    $this->travel(60)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed)
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->completion_event_emitted_at)->not->toBeNull()
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Idle)
        ->and($thread->lock_holder)->toBe(ThreadLockHolder::None)
        ->and($thread->lock_turn_id)->toBeNull();
    Event::assertDispatchedTimes(TurnCompleted::class, 1);
    Event::assertNotDispatched(TurnFailed::class);
});

it('announces a finished turn whose event was lost, once, and ticks at most once a second', function (): void {
    Event::fake([TurnCompleted::class]);
    $driver = app(ThreadDriver::class);
    [, $run] = runningTurnFor(['turn_state' => TurnState::Completed, 'completion_event_emitted_at' => null]);

    $driver->tickIfDue();
    $driver->tick();

    Event::assertDispatchedTimes(TurnCompleted::class, 1);
    expect($run->refresh()->completion_event_emitted_at)->not->toBeNull();

    runningTurnFor(['turn_state' => TurnState::Completed, 'completion_event_emitted_at' => null]);
    $driver->tickIfDue();

    Event::assertDispatchedTimes(TurnCompleted::class, 1);

    $this->travel(1001)->milliseconds();
    $driver->tickIfDue();

    Event::assertDispatchedTimes(TurnCompleted::class, 2);
});

it('does not finish a turn while a background task is pending', function (): void {
    Event::fake([TurnCompleted::class]);
    $concurrency = Mockery::mock(AccountConcurrency::class);
    $concurrency->shouldNotReceive('release');
    app()->instance(AccountConcurrency::class, $concurrency);
    $waiting = new TurnTrackerChange(ended: true, waitingOnBackgroundTask: true);
    bindTrackerChanges([$waiting, new TurnTrackerChange(ended: true)], fn (): TurnTrackerChange => $waiting);
    [$thread, $run] = runningTurnFor();

    pushRunnerLine($thread, 1, ['type' => 'result']);
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Busy)
        ->and($thread->lock_holder)->toBe(ThreadLockHolder::Sandbox);
    Event::assertNotDispatched(TurnCompleted::class);

    $concurrency->shouldReceive('release')->once();
    pushRunnerLine($thread, 2, ['type' => 'result']);

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed)
        ->and($run->completion_event_emitted_at)->not->toBeNull();
    Event::assertDispatchedTimes(TurnCompleted::class, 1);
});

it('ends a turn when the grace window closes', function (): void {
    Event::fake([TurnCompleted::class]);
    $startedAt = now();
    bindTrackerChanges([new TurnTrackerChange], fn (): TurnTrackerChange => new TurnTrackerChange(ended: now()->diffInSeconds($startedAt, true) > 30));
    [, $run] = runningTurnFor();

    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running);

    $this->travel(31)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed);
    Event::assertDispatchedTimes(TurnCompleted::class, 1);
});

it('ends a settled turn at once only while a request of a person waits behind it', function (): void {
    Event::fake([TurnCompleted::class]);
    // The last result arrived three seconds ago, inside the grace window.
    $settled = function (): array {
        $tracker = new TurnTracker(30);
        $tracker->apply(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'session_id' => 's1'], CarbonImmutable::now()->subSeconds(3));
        [$thread, $run] = runningTurnFor(['tracker_state' => json_encode($tracker->state())]);
        $root = YakTask::factory()->create(['thread_id' => $thread->id]);
        $run->forceFill(['yak_task_id' => $root->id])->save();

        return [$thread, $run, $root];
    };
    $person = User::factory()->create();
    $queue = fn (Thread $thread, ?User $by, string $source) => app(ThreadTurns::class)->steer($thread, 'Next request', $by, null, source: $source, isQueueOnly: true);

    [$waiting, $waitingRun] = $settled();
    [$ofChild, $ofChildRun, $root] = $settled();
    $ofChildRun->forceFill(['yak_task_id' => YakTask::factory()->create(['thread_id' => $ofChild->id, 'parent_task_id' => $root->id])->id])->save();
    [$paused, $pausedRun] = $settled();
    [$note, $noteRun] = $settled();

    app(ThreadDriver::class)->tick();

    expect($waitingRun->refresh()->turn_state)->toBe(TurnState::Running, 'nothing waits yet');

    $queue($waiting, $person, 'thread');
    $queue($ofChild, $person, 'thread');
    $queue($paused, $person, 'thread');
    $paused->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save();
    $queue($note, null, 'ci');
    app(ThreadDriver::class)->tick();

    expect($waitingRun->refresh()->turn_state)->toBe(TurnState::Completed, 'request of a person')
        ->and($ofChildRun->refresh()->turn_state)->toBe(TurnState::Completed, 'run of a child task')
        ->and($pausedRun->refresh()->turn_state)->toBe(TurnState::Running, 'paused queue')
        ->and($noteRun->refresh()->turn_state)->toBe(TurnState::Running, 'note of Yak');
});

it('stops a runaway turn, ends its messages, records how long it ran and asks the driver to go on', function (): void {
    // Listened to, not faked: the listeners of TurnFailed publish the states of the messages.
    $failures = 0;
    Event::listen(TurnFailed::class, function () use (&$failures): void {
        $failures++;
    });
    $driver = User::factory()->create();
    [$thread, $run] = runningTurnFor(['driver_user_id' => $driver->id, 'assistant_turns' => 42, 'agent_started_at' => now(), 'total_ms' => null, 'num_turns' => 0]);
    $started = ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Started, 'text' => 'Go']);
    $unread = ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Sent, 'text' => 'Also this']);
    $notifier = Mockery::mock(GuardStopNotifier::class);
    $notifier->shouldReceive('ask')->once()->with(Mockery::on(fn (TaskRun $given): bool => $given->id === $run->id), 'wall_clock', 42)->andThrow(new RuntimeException('boom'));
    app()->instance(GuardStopNotifier::class, $notifier);

    threadDriverGuardTick();

    expect($run->refresh()->turn_state)->toBe(TurnState::StoppedByGuard)
        ->and($run->total_ms)->toBe(241 * 60_000)
        ->and($run->num_turns)->toBe(42)
        ->and(TaskLog::query()->where('message', 'turn_stopped_by_guard')->exists())->toBeTrue()
        ->and(collect(app(BrokerStreams::class)->commands("threads:{$thread->id}"))->pluck('type')->all())->toContain('interrupt')
        ->and($started->refresh()->state)->toBe(TurnMessageState::Completed)
        ->and($unread->refresh()->state)->toBe(TurnMessageState::Cancelled)
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'message.state')->where('payload->uuid', $started->uuid)->latest('sequence')->first()->payload)
        ->toEqual(['uuid' => $started->uuid, 'state' => 'completed'])
        ->and($failures)->toBe(1);
});

it('counts only the time the agent ran, and tells the task channel when no one drives', function (): void {
    Bus::fake([SendNotificationJob::class]);
    [, $run] = runningTurnFor(['driver_user_id' => null, 'agent_started_at' => null, 'started_at' => now()->subHours(3), 'total_ms' => null]);

    threadDriverGuardTick();

    expect($run->refresh()->total_ms)->toBe(0);
    Bus::assertDispatched(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error && $job->personalize === false);
});

it('does not let one failing tick step stop the others', function (): void {
    [, $first] = runningTurnFor();
    [, $second] = runningTurnFor();
    $guard = Mockery::mock(RunawayGuard::class);
    $guard->shouldReceive('check')->andReturnUsing(fn (TaskRun $run): string => $run->id === $first->id ? throw new RuntimeException('boom') : 'wall_clock');
    $guard->shouldReceive('message')->andReturn('Stopped.');
    app()->instance(RunawayGuard::class, $guard);

    app(ThreadDriver::class)->tick();

    expect($first->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($second->refresh()->turn_state)->toBe(TurnState::StoppedByGuard);
});

it('fails a usage-limit turn, blocks the thread and interrupts the runner', function (): void {
    Event::fake([TurnCompleted::class, TurnFailed::class]);
    $this->travelTo(CarbonImmutable::createFromTimestampUTC(1794136119 - 3600));
    [$thread, $run] = runningTurnFor();

    replayRunnerFixture($thread, 'usage-limit');

    expect($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::UsageLimit)
        ->and($thread->blocked_at)->not->toBeNull()
        ->and($thread->claudeAccount->refresh()->usage_limit_resets_at->getTimestamp())->toBe(1794136119)
        ->and(collect(app(BrokerStreams::class)->commands("threads:{$thread->id}"))->pluck('type')->all())->toContain('interrupt');
    Event::assertDispatchedTimes(TurnFailed::class, 1);
    Event::assertNotDispatched(TurnCompleted::class);
});

it('takes the last reported reset time, or a delay, when a usage limit names none', function (): void {
    bindTrackerChanges([new TurnTrackerChange(ended: true, failure: new AccountFailure(AccountFailureKind::UsageLimit, null))]);
    [$unknown] = runningTurnFor();
    [$reported] = runningTurnFor();
    $resetsAt = CarbonImmutable::now()->addHours(2);
    ClaudeAccountUsageSample::factory()->for($reported->claudeAccount)->fiveHour()->at(CarbonImmutable::now()->subMinutes(20))->create([
        'utilisation' => 1.0,
        'status' => 'rejected',
        'resets_at' => $resetsAt,
    ]);

    pushRunnerLine($unknown, 1, ['type' => 'assistant']);
    pushRunnerLine($reported, 1, ['type' => 'assistant']);

    expect($unknown->refresh()->blocked_reason)->toBe(ThreadBlockReason::UsageLimit)
        ->and($unknown->claudeAccount->refresh()->usage_limit_resets_at->isFuture())->toBeTrue()
        ->and($reported->claudeAccount->refresh()->usage_limit_resets_at->toDateTimeString())->toBe($resetsAt->toDateTimeString());
});

it('blocks the thread and marks the account when authentication fails', function (): void {
    Event::fake([TurnFailed::class]);
    bindTrackerChanges([new TurnTrackerChange(ended: true, failure: new AccountFailure(AccountFailureKind::AuthFailed))]);
    [$thread, $run] = runningTurnFor();

    pushRunnerLine($thread, 1, ['type' => 'assistant']);

    expect($thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::AccountInvalid)
        ->and($thread->claudeAccount->status)->toBe(ClaudeAccountStatus::Invalid)
        ->and($run->refresh()->turn_state)->toBe(TurnState::Failed);
    Event::assertDispatchedTimes(TurnFailed::class, 1);
});

it('lets a turn go on by itself when its thread already left the account that has the problem', function (AccountFailureKind $kind): void {
    Event::fake([TurnFailed::class]);
    Queue::fake();
    bindTrackerChanges([new TurnTrackerChange(ended: true, failure: new AccountFailure($kind))]);
    [$thread, $run] = runningTurnFor();
    $newAccount = ClaudeAccount::factory()->create();
    $thread->forceFill(['claude_account_id' => $newAccount->id])->save();
    $notice = $this->spy(UsageLimitNotice::class);

    pushRunnerLine($thread, 1, ['type' => 'assistant']);

    $earlier = $run->claudeAccount->refresh();
    expect($thread->refresh()->blocked_reason)->toBeNull()
        ->and($run->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($kind === AccountFailureKind::UsageLimit ? $earlier->usage_limit_resets_at !== null : $earlier->status === ClaudeAccountStatus::Invalid)->toBeTrue()
        ->and($newAccount->refresh())->status->toBe(ClaudeAccountStatus::Active)->usage_limit_resets_at->toBeNull();
    Event::assertDispatched(TurnFailed::class, fn (TurnFailed $event): bool => $event->isContinued);
    Queue::assertPushed(ContinueSwitchedThreadJob::class, fn (ContinueSwitchedThreadJob $job): bool => $job->taskRunId === $run->id);

    if ($kind === AccountFailureKind::UsageLimit) {
        $notice->shouldHaveReceived('send')->once()->withArgs(fn (ClaudeAccount $account): bool => $account->is($earlier));
    } else {
        $notice->shouldNotHaveReceived('send');
    }
})->with(['usage limit' => [AccountFailureKind::UsageLimit], 'refused token' => [AccountFailureKind::AuthFailed]]);

it('keeps the turn running through a transient rate limit', function (): void {
    Event::fake([TurnFailed::class]);
    bindTrackerChanges([new TurnTrackerChange(failure: new AccountFailure(AccountFailureKind::TransientRateLimit))]);
    [$thread, $run] = runningTurnFor();

    pushRunnerLine($thread, 1, ['type' => 'system', 'subtype' => 'api_retry']);

    expect($thread->refresh()->blocked_reason)->toBeNull()
        ->and($run->refresh()->turn_state)->toBe(TurnState::Running);
    Event::assertNotDispatched(TurnFailed::class);
});

it('clears a usage-limit block after the reset and starts the pending turn on the tick', function (): void {
    $account = ClaudeAccount::factory()->usageLimited(now()->addHour()->toImmutable())->create();
    $thread = Thread::factory()->create(['claude_account_id' => $account->id, 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create([
        'yak_task_id' => $task->id, 'thread_id' => $thread->id, 'claude_account_id' => $account->id,
        'turn_state' => TurnState::Pending, 'prompt_uuid' => (string) Str::uuid(), 'prompt' => 'go',
        'started_at' => now(), 'finished_at' => null,
    ]);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner');
    $fakes['commands']->shouldReceive('turn')->once();

    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Pending);

    $this->travel(61)->minutes();
    app(ThreadDriver::class)->tick();

    expect($thread->refresh()->blocked_reason)->toBeNull()
        ->and($run->refresh()->turn_state)->toBe(TurnState::Running);
});
