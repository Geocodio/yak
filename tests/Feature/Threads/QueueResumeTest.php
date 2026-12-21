<?php

use App\DataTransferObjects\ResolvedAccount;
use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\ClaudeAccountStatus;
use App\Enums\MessageDelivery;
use App\Enums\QueuePauseReason;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Jobs\StartQueuedRequestsAfterWakeJob;
use App\Models\PendingSteeringMessage;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadBlockClearer;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Mockery\MockInterface;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * A running turn with a request from Jonas queued behind it, through the composer's own queueing call.
 *
 * @return array{0: Thread, 1: TaskRun, 2: PendingSteeringMessage, 3: array<string, MockInterface>}
 */
function runningTurnWithRequestFromJonas(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'interrupt');
    [$thread, $run] = runningTurnFor();
    $root = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'status' => TaskStatus::Success]);
    $head = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'parent_task_id' => $root->id, 'status' => TaskStatus::Running]);
    $run->forceFill(['yak_task_id' => $head->id])->save();
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();
    $fakes['resolver']->shouldReceive('forNewThread')->andReturn(new ResolvedAccount($thread->claudeAccount, 'sonnet'));
    $request = app(ThreadTurns::class)->steer($thread, 'Rename the helper', User::factory()->create(['name' => 'Jonas Lund']), null, null, 'thread', null, true);

    return [$thread, $run, $request, $fakes];
}

it('starts nothing while the account is blocked and starts the next request when the limit resets', function () {
    [$thread, $run, , $fakes] = runningTurnWithRequestFromJonas();
    $fakes['commands']->shouldReceive('turn')->once();

    replayRunnerFixture($thread, 'usage-limit');
    $thread->refresh();
    $resetsAt = CarbonImmutable::now()->addHour();
    $thread->claudeAccount->forceFill(['usage_limit_resets_at' => $resetsAt])->save();

    expect($thread->blocked_reason)->toBe(ThreadBlockReason::UsageLimit)
        ->and($thread->queue_paused_reason)->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(1);

    app(ThreadBlockClearer::class)->clearResolved();

    expect(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(1);

    $this->travelTo($resetsAt->addMinute());
    app(ThreadBlockClearer::class)->clearResolved();

    $started = TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->first();

    expect($started)->not->toBeNull()
        ->and($started->prompt)->toContain('[Yak: request from Jonas Lund')
        ->and($started->prompt)->toContain('Rename the helper')
        ->and($thread->refresh()->blocked_reason)->toBeNull()
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->exists())->toBeFalse();
});

it('starts the next request when a rotated account is usable again', function () {
    [$thread, $run, , $fakes] = runningTurnWithRequestFromJonas();
    $fakes['commands']->shouldReceive('turn')->once();
    $account = $thread->claudeAccount;
    $account->forceFill(['status' => ClaudeAccountStatus::Invalid])->save();
    $run->forceFill(['turn_state' => TurnState::Failed, 'finished_at' => now()])->save();
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::AccountInvalid, 'blocked_at' => now(), 'lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();

    $account->forceFill(['status' => ClaudeAccountStatus::Active])->save();
    app(ThreadBlockClearer::class)->clearForAccount($account);

    expect(TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->count())->toBe(1);
});

/**
 * Ends the running turn the way a finished one looks, without handing over: the queue waits on an idle thread.
 */
function endTurnWithoutHandover(Thread $thread, TaskRun $run): void
{
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
}

function sendClear(Thread $thread): ThreadMessageResult
{
    // The old conversation's runner is killed with its session.
    app(ThreadCommands::class)->shouldReceive('kill')->zeroOrMoreTimes();

    return app(ThreadMessageSender::class)->send($thread, User::factory()->create(['name' => 'Priya Nair']), new ThreadMessageInput('/clear', null, null, null, MessageDelivery::Steer, null));
}

it('carries waiting requests to the new thread, which starts the first one', function () {
    [$thread, $run, , $fakes] = runningTurnWithRequestFromJonas();
    $fakes['commands']->shouldReceive('turn')->once();
    endTurnWithoutHandover($thread, $run);

    sendClear($thread);

    $new = Thread::query()->where('continued_from_thread_id', $thread->id)->firstOrFail();
    $started = TaskRun::query()->where('thread_id', $new->id)->first();

    expect($started)->not->toBeNull()
        ->and($started->prompt)->toContain('[Yak: request from Jonas Lund')
        ->and($started->prompt)->toContain('Rename the helper')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->exists())->toBeFalse()
        ->and(ThreadQueuedMessagesData::for($thread, User::factory()->create()))->toBe([]);
});

it('gives the thread /clear goes on in the earlier settings baseline and a change its runner saw, without reading the branch', function () {
    [$thread, $run, , $fakes] = runningTurnWithRequestFromJonas();
    $fakes['commands']->shouldReceive('turn');
    $thread->forceFill(['settings_baseline' => ['project' => str_repeat('9', 64)], 'settings_baseline_content' => '{}', 'settings_baseline_commit' => str_repeat('8', 40), 'settings_changed_at' => now()])->save();
    endTurnWithoutHandover($thread, $run);

    sendClear($thread);

    $new = Thread::query()->where('continued_from_thread_id', $thread->id)->firstOrFail();
    expect($new->settings_baseline)->toBe(['project' => str_repeat('9', 64)])
        ->and($new->settings_baseline_content)->toBe('{}')
        ->and($new->settings_baseline_commit)->toBe(str_repeat('8', 40))
        ->and($new->settings_changed_at)->not->toBeNull();
});

it('withdraws a queued answer to a held step on /clear instead of carrying it to the new thread', function () {
    [$thread, $run, , $fakes] = runningTurnWithRequestFromJonas();
    $fakes['commands']->shouldReceive('turn');
    endTurnWithoutHandover($thread, $run);
    $hold = StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => 'allow_once', 'answered_at' => now(), 'reply_message_uuid' => '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01']);
    $answer = app(ThreadTurns::class)->steer($thread, 'Go on', null, null, source: 'thread', isQueueOnly: true, intent: 'held_step', uuid: '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');

    sendClear($thread);

    $new = Thread::query()->where('continued_from_thread_id', $thread->id)->firstOrFail();
    expect(PendingSteeringMessage::query()->whereKey($answer->id)->exists())->toBeFalse()
        ->and(ThreadTurnMessage::query()->where('text', 'Go on')->exists())->toBeFalse()
        ->and(TaskRun::query()->where('thread_id', $new->id)->first()?->prompt)->not->toContain('Go on')
        ->and($hold->refresh()->answer?->value)->toBe('ended');
});

it('lists the waiting requests only on the thread that continues the conversation', function () {
    [$thread, $run, , $fakes] = runningTurnWithRequestFromJonas();
    $fakes['commands']->shouldReceive('turn');
    $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped, 'queue_paused_at' => now()])->save();
    endTurnWithoutHandover($thread, $run);
    $viewer = User::factory()->create();

    expect(ThreadQueuedMessagesData::for($thread, $viewer))->toHaveCount(1);

    $new = app(ThreadFactory::class)->continuing($thread, $thread->headTask());

    expect(ThreadQueuedMessagesData::for($thread, $viewer))->toBe([])
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->exists())->toBeFalse()
        ->and(PendingSteeringMessage::queuedRequestsFor($new)->exists())->toBeTrue()
        ->and(ThreadQueuedMessagesData::for($new, $viewer))->toHaveCount(1);
});

it('starts nothing after /clear when nothing waits', function () {
    [$thread, $run, $request, $fakes] = runningTurnWithRequestFromJonas();
    $fakes['commands']->shouldNotReceive('turn');
    $request->delete();
    endTurnWithoutHandover($thread, $run);

    sendClear($thread);

    $new = Thread::query()->where('continued_from_thread_id', $thread->id)->firstOrFail();

    expect(TaskRun::query()->where('thread_id', $new->id)->count())->toBe(0);
});

it('restarts the queue from the wake job when a request waits on an idle thread', function () {
    [$thread, $run, , $fakes] = runningTurnWithRequestFromJonas();
    $fakes['commands']->shouldReceive('turn')->once();
    endTurnWithoutHandover($thread, $run);

    (new StartQueuedRequestsAfterWakeJob($thread->id))->handle(app(QueuedMessageRunner::class));

    expect(TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->count())->toBe(1)
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->exists())->toBeFalse();
});

it('does nothing from the wake job when nothing waits, a person paused the queue or a turn runs', function () {
    [$thread, $run, , $fakes] = runningTurnWithRequestFromJonas();
    $fakes['commands']->shouldReceive('turn')->never();
    $runner = app(QueuedMessageRunner::class);

    (new StartQueuedRequestsAfterWakeJob($thread->id))->handle($runner);
    expect(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(1);

    endTurnWithoutHandover($thread, $run);
    $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped, 'queue_paused_at' => now()])->save();
    (new StartQueuedRequestsAfterWakeJob($thread->id))->handle($runner);
    expect(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(1)
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->exists())->toBeTrue();

    (new StartQueuedRequestsAfterWakeJob(0))->handle($runner);
});

it('does nothing from the wake job after a stopped or failed turn, with no pause stored', function (TurnState $state) {
    [$thread, $run, , $fakes] = runningTurnWithRequestFromJonas();
    $fakes['commands']->shouldReceive('turn')->never();
    endTurnWithoutHandover($thread, $run);
    $run->forceFill(['turn_state' => $state])->save();

    (new StartQueuedRequestsAfterWakeJob($thread->id))->handle(app(QueuedMessageRunner::class));

    expect(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(1)
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->exists())->toBeTrue();
})->with([TurnState::Interrupted, TurnState::Failed]);
