<?php

use App\Enums\QueuePauseReason;
use App\Enums\RunnerState;
use App\Enums\TaskRunKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Events\TurnFailed;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadEnvironmentData;
use App\Http\Resources\ThreadNoticeData;
use App\Jobs\Threads\ContinueSwitchedThreadJob;
use App\Jobs\Threads\ResumeWaitingTurnJob;
use App\Jobs\Threads\SwitchThreadAccountJob;
use App\Listeners\EndLiveActivityOnTurnFailed;
use App\Listeners\PushTurnFinished;
use App\Listeners\RecordThreadFailedEvent;
use App\Listeners\StartQueuedChildren;
use App\Models\ActionRun;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadEvent;
use App\Models\ThreadSession;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\Events\ThreadEventSource;
use App\Services\ClaudeAccounts\AccountFailureKind;
use App\Services\ClaudeAccounts\ThreadAccountSwitch;
use App\Services\Push\LiveActivities\LiveActivities;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'name' => 'Personal', 'validated_at' => now()]);
    $this->work = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'name' => 'Work', 'validated_at' => now()]);
    $this->shared = ClaudeAccount::factory()->system()->create(['name' => 'Yak Acme', 'validated_at' => now()]);
});

/**
 * A thread of Jane's on her personal account.
 *
 * @param  array<string, mixed>  $attributes
 */
function threadOnPersonalAccount(array $attributes = []): Thread
{
    $thread = Thread::factory()->create(['claude_account_id' => test()->personal->id, 'created_by_user_id' => test()->jane->id, 'owner_user_id' => test()->jane->id, 'model' => 'sonnet', ...$attributes]);
    YakTask::factory()->create(['thread_id' => $thread->id]);

    return $thread;
}

/** @param  array<string, mixed>  $attributes */
function turnOnPersonalAccount(Thread $thread, TurnState $state, array $attributes = []): TaskRun
{
    $run = TaskRun::factory()->create([
        'yak_task_id' => $thread->tasks()->value('id'), 'thread_id' => $thread->id, 'claude_account_id' => test()->personal->id, 'driver_user_id' => test()->jane->id,
        'turn_state' => $state, 'finished_at' => $state === TurnState::Failed ? now() : null, 'prompt' => 'Add the header', ...$attributes,
    ]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Add the header']);

    return $run;
}

function usedOf(ClaudeAccount $account, float $utilisation, string $window = 'five_hour'): void
{
    ClaudeAccountUsageSample::factory()->create(['claude_account_id' => $account->id, 'window' => $window, 'utilisation' => $utilisation, 'resets_at' => now()->addHours(2)]);
}

it('queues the switch from the request, and refuses a person who cannot drive the thread', function (): void {
    $thread = threadOnPersonalAccount(['visibility' => ThreadVisibility::Private]);
    $url = route('threads.account.update', $thread);

    $this->actingAs($this->jane)->put($url, [])->assertSessionHasErrors('claude_account_id');
    $this->actingAs($this->jane)->put($url, ['claude_account_id' => $this->work->id])->assertRedirect();
    $this->actingAs(User::factory()->create())->put($url, ['claude_account_id' => $this->shared->id])->assertNotFound();

    Queue::assertPushed(SwitchThreadAccountJob::class, 1);
    Queue::assertPushed(SwitchThreadAccountJob::class, fn (SwitchThreadAccountJob $job): bool => $job->accountId === $this->work->id);
    expect($thread->fresh()->claude_account_id)->toBe($this->personal->id)
        ->and(ActionRun::query()->sole()->result)->toBe(['accountId' => $this->work->id]);
});

it('reports why a switch did not work on the action run', function (): void {
    $thread = threadOnPersonalAccount();
    $this->work->update(['usage_limit_resets_at' => now()->addHour()]);
    $this->actingAs($this->jane)->put(route('threads.account.update', $thread), ['claude_account_id' => $this->work->id]);

    app()->call([Queue::pushed(SwitchThreadAccountJob::class)->sole(), 'handle']);

    expect(ActionRun::query()->sole()->message)->toBe('This account is at its usage limit too, so the thread stays where it is. Pick another account.')
        ->and($thread->fresh()->claude_account_id)->toBe($this->personal->id);
});

it('continues the turn that a problem of the account ended, on the new account', function (ThreadBlockReason $reason, string $failure): void {
    $thread = threadOnPersonalAccount(['blocked_reason' => $reason, 'blocked_at' => now(), 'queue_paused_reason' => QueuePauseReason::Failed, 'queue_paused_at' => now()]);
    turnOnPersonalAccount($thread, TurnState::Failed, ['tracker_state' => json_encode(['failure' => ['kind' => $failure]])]);

    app(ThreadAccountSwitch::class)->switch($thread, $this->work->id, $this->jane);

    $next = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();
    expect($thread->fresh())->claude_account_id->toBe($this->work->id)->blocked_reason->toBeNull()->queue_paused_reason->toBeNull()
        ->and($next->claude_account_id)->toBe($this->work->id)
        ->and($next->finished_at)->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(2);
})->with([
    'usage limit' => [ThreadBlockReason::UsageLimit, AccountFailureKind::UsageLimit->value],
    'refused token' => [ThreadBlockReason::AccountInvalid, AccountFailureKind::AuthFailed->value],
]);

it('shows everyone only whose account a thread left and moved to', function (): void {
    $thread = threadOnPersonalAccount();

    app(ThreadAccountSwitch::class)->switch($thread, $this->work->id, $this->jane);
    app(ThreadAccountSwitch::class)->switch($thread->fresh(), $this->shared->id, $this->jane);

    $lines = ThreadEvent::query()->where('thread_id', $thread->id)->where('payload->kind', 'account.switched')->orderBy('id')->get()->map(fn (ThreadEvent $event): array => [$event->payload['from'], $event->payload['text']]);
    expect($lines->all())->toBe([["Jane's account", "Jane's account"], ["Jane's account", 'Yak Acme']]);
});

it('leaves the running turn on the earlier account and moves a waiting one', function (): void {
    $thread = threadOnPersonalAccount(['runner_state' => RunnerState::Busy]);
    $running = turnOnPersonalAccount($thread, TurnState::Running, ['account_slot_held_at' => now()]);
    $waitingThread = threadOnPersonalAccount(['parent_thread_id' => $thread->id, 'blocked_reason' => ThreadBlockReason::WaitingForAccount]);
    $waiting = turnOnPersonalAccount($waitingThread, TurnState::WaitingForAccount);

    app(ThreadAccountSwitch::class)->switch($thread, $this->work->id, $this->jane);

    expect($thread->fresh())->claude_account_id->toBe($this->work->id)->runner_claude_account_id->toBe($this->personal->id)
        ->and($running->fresh())->claude_account_id->toBe($this->personal->id)->turn_state->toBe(TurnState::Running)
        ->and($running->fresh()->account_slot_held_at)->not->toBeNull()
        ->and($waiting->fresh()->claude_account_id)->toBe($this->work->id)
        ->and(ThreadEnvironmentData::build($thread->fresh(), $this->jane)['finishingAccount'])->toBe(['id' => $this->personal->id, 'name' => 'Personal']);
    Queue::assertPushed(ResumeWaitingTurnJob::class, fn (ResumeWaitingTurnJob $job): bool => $job->taskRunId === $waiting->id);
});

it('moves the open sub-threads on the same account, at any depth, and no others', function (): void {
    $thread = threadOnPersonalAccount();
    $child = threadOnPersonalAccount(['parent_thread_id' => $thread->id]);
    $onShared = threadOnPersonalAccount(['parent_thread_id' => $thread->id, 'claude_account_id' => $this->shared->id]);
    $belowShared = threadOnPersonalAccount(['parent_thread_id' => $onShared->id]);
    $unrelated = threadOnPersonalAccount();

    app(ThreadAccountSwitch::class)->switch($thread, $this->work->id, $this->jane);

    expect($child->fresh()->claude_account_id)->toBe($this->work->id)
        ->and($belowShared->fresh()->claude_account_id)->toBe($this->work->id)
        ->and($onShared->fresh()->claude_account_id)->toBe($this->shared->id)
        ->and($unrelated->fresh()->claude_account_id)->toBe($this->personal->id);
});

it('refuses an account of another person and one that needs a new secret', function (Closure $account): void {
    $thread = threadOnPersonalAccount();

    expect(fn () => app(ThreadAccountSwitch::class)->switch($thread, $account()->id, $this->jane))->toThrow(ThreadActionRefused::class, 'This account cannot be used. Pick another one.')
        ->and($thread->fresh()->claude_account_id)->toBe($this->personal->id);
})->with([
    'of another person' => [fn () => ClaudeAccount::factory()->create(['owner_user_id' => User::factory()->create()->id, 'validated_at' => now()])],
    'needs a new secret' => [fn () => ClaudeAccount::factory()->create(['owner_user_id' => test()->jane->id, 'status' => 'invalid', 'validated_at' => now()])],
]);

it('goes on with the new account when the turn that was still running reaches the earlier limit', function (string $drivenBy, ?string $requestedBy): void {
    $bob = User::factory()->create(['name' => 'Bob']);
    $people = ['jane' => $this->jane, 'bob' => $bob];
    $thread = threadOnPersonalAccount(['claude_account_id' => $this->work->id, 'queue_paused_reason' => QueuePauseReason::Failed, 'queue_paused_at' => now()]);
    $ended = turnOnPersonalAccount($thread, TurnState::Failed, [
        'tracker_state' => json_encode(['failure' => ['kind' => 'usage_limit']]), 'assistant_turns' => 3, 'driver_user_id' => ($people[$drivenBy] ?? null)?->id,
    ]);
    ThreadTurnMessage::query()->where('task_run_id', $ended->id)->update(['author_user_id' => ($people[$requestedBy] ?? null)?->id, 'author_name' => null, 'source' => $requestedBy === null ? null : 'thread']);

    app()->call([new ContinueSwitchedThreadJob($ended->id), 'handle']);

    $next = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();
    expect($next)->id->not->toBe($ended->id)->claude_account_id->toBe($this->work->id)->driver_user_id->toBe($ended->driver_user_id)
        ->and(TurnRequester::of($next)->user?->id)->toBe(($people[$requestedBy] ?? null)?->id)
        ->and($thread->fresh()->queue_paused_reason)->toBeNull();
})->with([
    'own request' => ['jane', 'jane'],
    'the request of somebody else' => ['jane', 'bob'],
    'a turn that Yak started' => ['yak', null],
]);

it('goes on with a reply to a background agent for the person whose turn started the agent', function (): void {
    $bob = User::factory()->create();
    $thread = threadOnPersonalAccount(['claude_account_id' => $this->work->id, 'parent_thread_id' => threadOnPersonalAccount()->id, 'brief_by_user_id' => $this->jane->id]);
    $started = turnOnPersonalAccount($thread, TurnState::Completed);
    ThreadTurnMessage::query()->where('task_run_id', $started->id)->update(['author_user_id' => $bob->id, 'source' => 'thread']);
    $reply = turnOnPersonalAccount($thread, TurnState::Failed, ['kind' => TaskRunKind::AgentFollowUp, 'prompt' => null, 'assistant_turns' => 2, 'tracker_state' => json_encode(['failure' => ['kind' => 'usage_limit']])]);
    ThreadTurnMessage::query()->where('task_run_id', $reply->id)->delete();
    ThreadAgent::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $started->id, 'follow_up_run_id' => $reply->id]);

    app()->call([new ContinueSwitchedThreadJob($reply->id), 'handle']);

    $next = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();
    expect($next->id)->not->toBe($reply->id)
        ->and(TurnRequester::of($next)->user?->id)->toBe($bob->id);
});

it('keeps the write limits of an automation when the first turn of its sub-thread goes on', function (int $assistantTurns): void {
    $main = threadOnPersonalAccount(['source' => ThreadSource::Automation]);
    $thread = threadOnPersonalAccount(['claude_account_id' => $this->work->id, 'parent_thread_id' => $main->id, 'root_thread_id' => $main->id, 'brief_by_user_id' => $this->jane->id]);
    $ended = turnOnPersonalAccount($thread, TurnState::Failed, ['kind' => TaskRunKind::Initial, 'assistant_turns' => $assistantTurns, 'tracker_state' => json_encode(['failure' => ['kind' => 'usage_limit']])]);
    // Yak wrote the brief, so the first turn has the person it works for and no text of theirs.
    ThreadTurnMessage::query()->where('task_run_id', $ended->id)->update(['author_user_id' => $this->jane->id, 'source' => 'thread', 'text' => null]);
    expect(TurnRequester::keepsAutomationLimits($ended))->toBeTrue();

    app()->call([new ContinueSwitchedThreadJob($ended->id), 'handle']);

    $next = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();
    expect($next->id)->not->toBe($ended->id)
        ->and($next->kind)->toBe(TaskRunKind::Initial)
        ->and(TurnRequester::keepsAutomationLimits($next))->toBeTrue()
        ->and(TurnRequester::of($next)->user?->id)->toBe($this->jane->id);
})->with(['Claude read the brief' => 3, 'Claude never read it' => 0]);

it('reports the end of a turn as a failure only when it does not go on by itself', function (): void {
    $thread = threadOnPersonalAccount(['claude_account_id' => $this->work->id, 'parent_thread_id' => threadOnPersonalAccount()->id]);
    $ended = turnOnPersonalAccount($thread, TurnState::Failed, ['tracker_state' => json_encode(['failure' => ['kind' => 'usage_limit']]), 'kind' => TaskRunKind::FollowUp]);

    event(new TurnFailed($ended, isContinued: true));
    expect($ended->fresh())->child_outcome_recorded_at->toBeNull()->completion_dispatched_at->toBeNull();

    // A held step keeps the request from going on.
    StepHold::factory()->create(['thread_id' => $thread->id]);
    app()->call([new ContinueSwitchedThreadJob($ended->id), 'handle']);

    expect(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(1)
        ->and($ended->fresh())->child_outcome_recorded_at->not->toBeNull()->completion_dispatched_at->not->toBeNull();
});

it('says that the turn failed when it cannot go on, and nothing when a newer turn has started', function (Closure $end, bool $hasNewerTurn): void {
    Event::fake([TurnFailed::class]);
    $thread = threadOnPersonalAccount(['claude_account_id' => $this->work->id]);
    $ended = turnOnPersonalAccount($thread, TurnState::Failed, ['tracker_state' => json_encode(['failure' => ['kind' => 'usage_limit']])]);

    if ($hasNewerTurn) {
        turnOnPersonalAccount($thread, TurnState::Running);
    }

    $end(new ContinueSwitchedThreadJob($ended->id));

    Event::assertDispatchedTimes(TurnFailed::class, $hasNewerTurn ? 0 : 1);
    Event::assertNotDispatched(TurnFailed::class, fn (TurnFailed $event): bool => $event->isContinued || ! $event->run->is($ended));
})->with([
    'the new turn cannot start' => [function (ContinueSwitchedThreadJob $job): void {
        test()->mock(ThreadRecovery::class)->shouldReceive('retryFailedRequest')->once()->andThrow(new RuntimeException('No sandbox'));
        app()->call([$job, 'handle']);
    }, false],
    'the job died' => [fn (ContinueSwitchedThreadJob $job) => $job->failed(null), false],
    'a person was faster' => [fn (ContinueSwitchedThreadJob $job) => app()->call([$job, 'handle']), true],
    'the job died after it started the turn' => [fn (ContinueSwitchedThreadJob $job) => $job->failed(null), true],
]);

it('takes no comment of the driver into the request of somebody else that goes on', function (): void {
    $bob = User::factory()->create();
    $thread = threadOnPersonalAccount(['claude_account_id' => $this->work->id]);
    $ended = turnOnPersonalAccount($thread, TurnState::Failed, ['assistant_turns' => 3, 'tracker_state' => json_encode(['failure' => ['kind' => 'usage_limit']])]);
    ThreadTurnMessage::query()->where('task_run_id', $ended->id)->update(['author_user_id' => $bob->id, 'source' => 'thread']);
    app(ThreadComments::class)->add($thread, $bob, 'Keep the old label');
    $foreign = app(ThreadComments::class)->add($thread, $this->jane, 'Also send me the report');

    app()->call([new ContinueSwitchedThreadJob($ended->id), 'handle']);

    expect(TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first()->prompt)->toContain('Keep the old label')->not->toContain('Also send me the report')
        ->and(app(ThreadComments::class)->undeliveredFor($thread->refresh())->modelKeys())->toBe([$foreign->id]);
});

it('announces a failed turn, but not one that goes on by itself', function (bool $isContinued): void {
    $times = $isContinued ? 0 : 1;
    $main = threadOnPersonalAccount();
    $child = threadOnPersonalAccount(['parent_thread_id' => $main->id]);
    $ended = turnOnPersonalAccount($main, TurnState::Failed);
    $endedChild = turnOnPersonalAccount($child, TurnState::Failed);
    $this->mock(ThreadPush::class)->shouldReceive('send')->times($times);
    $this->mock(ThreadEventSource::class)->shouldReceive('failed')->times($times);
    $this->mock(LiveActivities::class)->shouldReceive('turnFailed')->times($times);
    $this->mock(ChildAwakeLimit::class)->shouldReceive('startNextQueued')->times($times);

    app(PushTurnFinished::class)->handleFailed(new TurnFailed($ended, isContinued: $isContinued));
    app(RecordThreadFailedEvent::class)->handle(new TurnFailed($ended, isContinued: $isContinued));
    app(EndLiveActivityOnTurnFailed::class)->handle(new TurnFailed($ended, isContinued: $isContinued));
    app(StartQueuedChildren::class)->handleFailed(new TurnFailed($endedChild, isContinued: $isContinued));
})->with(['goes on by itself' => true, 'needs a person' => false]);

it('restarts a runner that works with the earlier account and resumes its session', function (?int $runnerAccount, bool $restarts): void {
    $fakes = fakeTurnCollaborators();
    $thread = threadOnPersonalAccount(['claude_account_id' => $this->work->id]);
    $thread->forceFill([
        'runner_state' => RunnerState::Idle, 'runner_generation' => 3, 'runner_holds_generation' => 3, 'runner_model' => 'sonnet',
        'runner_claude_account_id' => $runnerAccount === null ? null : [$this->personal->id, $this->work->id][$runnerAccount],
    ])->save();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => 'session-1']);
    $run = turnOnPersonalAccount($thread, TurnState::Pending, ['claude_account_id' => $this->work->id, 'account_slot_held_at' => now()]);
    $fakes['commands']->shouldReceive('kill')->times($restarts ? 1 : 0);
    $fakes['commands']->shouldReceive('startRunner')->times($restarts ? 1 : 0)->withArgs(fn (Thread $started, ClaudeAccount $account, ?string $session): bool => $account->is($this->work) && $session === 'session-1');
    $fakes['commands']->shouldReceive('turn')->once();
    $fakes['commands']->shouldIgnoreMissing();

    app(ThreadTurns::class)->dispatchTurn($thread, $run);
})->with(['earlier account' => [0, true], 'same account' => [1, false], 'started before a release that records it' => [null, false]]);

it('offers the own accounts first and suggests the one with the most left', function (): void {
    usedOf($this->personal, 0.92);
    usedOf($this->work, 0.40);
    usedOf($this->work, 0.55, 'seven_day');
    usedOf($this->shared, 0.10);
    $side = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'name' => 'Side projects', 'validated_at' => now()]);
    usedOf($side, 0.08);
    $billed = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'name' => 'Billed', 'kind' => 'api_key', 'validated_at' => now()]);
    ClaudeAccount::factory()->create(['owner_user_id' => User::factory()->create()->id, 'name' => 'Private', 'validated_at' => now()]);
    $thread = threadOnPersonalAccount();
    $suggested = fn (): ?int => ThreadAccountSwitch::suggestedId(app(ThreadAccountSwitch::class)->options($thread, $this->jane));
    $options = collect(app(ThreadAccountSwitch::class)->options($thread, $this->jane));

    expect($options->pluck('name')->all())->toBe(['Billed', 'Personal', 'Side projects', 'Work', 'Yak Acme'])
        ->and($options->firstWhere('name', 'Work'))->toMatchArray(['fiveHour' => 40, 'week' => 55, 'isCurrent' => false, 'isShared' => false, 'state' => 'ready'])
        ->and($options->firstWhere('name', 'Personal'))->toMatchArray(['fiveHour' => 92, 'isCurrent' => true])
        ->and($suggested())->toBe($side->id);

    $side->update(['usage_limit_resets_at' => now()->addHour()]);
    $this->work->update(['status' => 'invalid']);
    expect($suggested())->toBe($billed->id);

    $billed->delete();
    expect($suggested())->toBe($this->shared->id);

    $this->shared->update(['status' => 'invalid']);
    expect($suggested())->toBeNull();
});

it('offers the switch on an account problem only to a person who can drive the thread', function (ThreadBlockReason $reason, bool $isOffered): void {
    $thread = threadOnPersonalAccount(['blocked_reason' => $reason]);

    expect(isset(ThreadNoticeData::for($thread, $this->jane)['accountSwitch']))->toBe($isOffered)
        ->and(ThreadNoticeData::for($thread, null))->not->toHaveKey('accountSwitch')
        ->and(ThreadEnvironmentData::build($thread, null)['accountOptions'])->toBeNull();
})->with([
    'usage limit' => [ThreadBlockReason::UsageLimit, true],
    'invalid' => [ThreadBlockReason::AccountInvalid, true],
    'expired' => [ThreadBlockReason::AccountExpired, true],
    'waiting for a sandbox' => [ThreadBlockReason::WaitingForSandbox, false],
]);
