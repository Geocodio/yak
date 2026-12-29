<?php

use App\DataTransferObjects\ResolvedAccount;
use App\DataTransferObjects\SandboxWake;
use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\ClaudeAccountStatus;
use App\Enums\MessageDelivery;
use App\Enums\QueuePauseReason;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Jobs\RetryThreadRestoreJob;
use App\Jobs\StartQueuedRequestsAfterWakeJob;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadBlockClearer;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;

require_once __DIR__ . '/QueueRewriteHelpers.php';

/**
 * An idle thread with one request from Jonas waiting.
 */
function queueRewriteIdleWithRequest(TurnState $state = TurnState::Completed): array
{
    $fakes = queueRewriteFakes();
    [$thread, $run, $task] = queueRewriteThread();
    $request = queueRewriteMessage($task, 'Rename the helper', queueRewritePerson('Jonas Lund'));
    $run = queueRewriteEnd($run, $state);

    return compact('thread', 'run', 'task', 'request', 'fakes');
}

function queueRewriteClear(array $world): Thread
{
    $world['fakes']['resolver']->shouldReceive('forNewThread')->andReturn(new ResolvedAccount($world['thread']->claudeAccount, 'sonnet'));
    app(ThreadMessageSender::class)->send($world['thread'], queueRewritePerson('Priya Nair'), new ThreadMessageInput('/clear', null, null, null, MessageDelivery::Steer, null));

    return Thread::query()->where('continued_from_thread_id', $world['thread']->id)->sole();
}

it('starts nothing while the usage limit lasts and starts the next request once it resets', function () {
    ['thread' => $thread, 'run' => $run] = queueRewriteIdleWithRequest();
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()])->save();
    $resetsAt = CarbonImmutable::now()->addHour();
    $thread->claudeAccount->forceFill(['usage_limit_resets_at' => $resetsAt])->save();

    app(ThreadBlockClearer::class)->clearResolved();

    expect(queueRewriteRunsAfter($run))->toBe([]);

    $this->travelTo($resetsAt->addMinute());
    app(ThreadBlockClearer::class)->clearResolved();

    expect(queueRewriteRunsAfter($run))->toHaveCount(1)
        ->and($thread->refresh()->blocked_reason)->toBeNull();
});

it('starts the next request when the account is usable again', function () {
    ['thread' => $thread, 'run' => $run] = queueRewriteIdleWithRequest(TurnState::Failed);
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::AccountInvalid, 'blocked_at' => now()])->save();
    $thread->claudeAccount->forceFill(['status' => ClaudeAccountStatus::Active])->save();

    app(ThreadBlockClearer::class)->clearForAccount($thread->claudeAccount);

    expect(queueRewriteRunsAfter($run))->toHaveCount(1);
});

function queueRewriteLift(string $block, Thread $thread): void
{
    if ($block === 'repository') {
        $repository = Repository::factory()->create(['slug' => $thread->repo, 'setup_status' => 'running', 'sandbox_snapshot' => null]);
        $repository->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl/ready']);

        return;
    }

    if ($block === 'sandbox slot') {
        config(['yak.threads.awake_cap' => 3, 'yak.threads.person_awake_cap' => 3]);
        $thread->forceFill(['sandbox_state' => ThreadSandboxState::Stopped, 'sandbox_container' => null, 'last_activity_at' => now()])->save();
        test()->artisan('yak:thread-sandboxes')->assertSuccessful();

        return;
    }

    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('restoreIfNeeded')->andReturnUsing(function (Thread $restored): SandboxWake {
        Thread::query()->whereKey($restored->id)->update(['blocked_reason' => null, 'blocked_at' => null]);

        return SandboxWake::ready();
    });
    (new RetryThreadRestoreJob($thread))->handle($sandbox);
}

it('starts the next request when a block is lifted and says why', function (ThreadBlockReason $reason, string $block, string $because) {
    ['thread' => $thread, 'run' => $run] = queueRewriteIdleWithRequest();
    $thread->forceFill(['blocked_reason' => $reason, 'blocked_at' => now()])->save();

    queueRewriteLift($block, $thread);

    expect(queueRewriteRunsAfter($run))->toHaveCount(1)
        ->and($thread->refresh()->blocked_reason)->toBeNull()
        ->and(queueRewriteActions($thread)[0]['text'])->toBe($because);
})->with([
    'repository' => [ThreadBlockReason::WaitingForRepository, 'repository', 'resumed after the repository was ready'],
    'sandbox slot' => [ThreadBlockReason::WaitingForSandbox, 'sandbox slot', 'resumed after a sandbox slot freed'],
    'restore finished' => [ThreadBlockReason::WaitingForSandbox, 'restore', 'resumed after the sandbox was ready'],
    'restore fixed after a failure' => [ThreadBlockReason::RestoreFailed, 'restore', 'resumed after the sandbox was ready'],
]);

it('keeps waiting for Resume when the queue was paused, even if the block lifts', function (ThreadBlockReason $reason, string $block, QueuePauseReason $pause) {
    ['thread' => $thread, 'run' => $run] = queueRewriteIdleWithRequest();
    $thread->forceFill(['blocked_reason' => $reason, 'blocked_at' => now(), 'queue_paused_reason' => $pause, 'queue_paused_at' => now()])->save();

    queueRewriteLift($block, $thread);

    expect(queueRewriteRunsAfter($run))->toBe([])
        ->and($thread->refresh()->queue_paused_reason)->toBe($pause);
})->with([
    'repository, stopped' => [ThreadBlockReason::WaitingForRepository, 'repository', QueuePauseReason::Stopped],
    'sandbox slot, stopped' => [ThreadBlockReason::WaitingForSandbox, 'sandbox slot', QueuePauseReason::Stopped],
    'restore, failed turn' => [ThreadBlockReason::RestoreFailed, 'restore', QueuePauseReason::Failed],
]);

it('starts the waiting request from the wake job', function () {
    ['thread' => $thread, 'run' => $run] = queueRewriteIdleWithRequest();

    (new StartQueuedRequestsAfterWakeJob($thread->id))->handle(app(QueuedMessageRunner::class));

    expect(queueRewriteRunsAfter($run))->toHaveCount(1);
});

it('starts nothing from the wake job after a stopped or failed turn or while paused', function (TurnState $state, ?QueuePauseReason $pause) {
    ['thread' => $thread, 'run' => $run, 'request' => $request] = queueRewriteIdleWithRequest($state);
    $thread->forceFill(['queue_paused_reason' => $pause])->save();

    (new StartQueuedRequestsAfterWakeJob($thread->id))->handle(app(QueuedMessageRunner::class));
    (new StartQueuedRequestsAfterWakeJob(0))->handle(app(QueuedMessageRunner::class));

    expect(queueRewriteRunsAfter($run))->toBe([])
        ->and(queueRewriteWaiting($thread))->toBe([$request->id]);
})->with([
    'interrupted' => [TurnState::Interrupted, null],
    'failed' => [TurnState::Failed, null],
    'paused' => [TurnState::Completed, QueuePauseReason::Stopped],
]);

it('carries the waiting requests to the thread that /clear goes on in, which starts the first', function () {
    $world = queueRewriteIdleWithRequest();
    $world['thread']->forceFill(['settings_baseline' => ['project' => str_repeat('9', 64)], 'settings_baseline_content' => '{}', 'settings_baseline_commit' => str_repeat('8', 40), 'settings_changed_at' => now()])->save();

    $new = queueRewriteClear($world);
    $started = TaskRun::query()->where('thread_id', $new->id)->sole();

    expect($started->prompt)->toBe("[Yak: request from Jonas Lund]\n\nRename the helper")
        ->and(queueRewriteWaiting($world['thread']))->toBe([])
        ->and(ThreadQueuedMessagesData::for($world['thread'], User::factory()->create()))->toBe([])
        ->and($new->settings_baseline)->toBe(['project' => str_repeat('9', 64)])
        ->and($new->settings_baseline_content)->toBe('{}')
        ->and($new->settings_baseline_commit)->toBe(str_repeat('8', 40))
        ->and($new->settings_changed_at?->toDateTimeString())->toBe(now()->toDateTimeString());
});

it('withdraws a queued answer to a held step on /clear and does not carry it over', function () {
    $world = queueRewriteIdleWithRequest();
    $uuid = '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01';
    $hold = StepHold::factory()->create(['thread_id' => $world['thread']->id, 'answer' => 'allow_once', 'answered_at' => now(), 'reply_message_uuid' => $uuid]);
    $answer = app(ThreadTurns::class)->steer($world['thread'], 'Go on', null, null, source: 'thread', isQueueOnly: true, intent: 'held_step', uuid: $uuid);

    $new = queueRewriteClear($world);

    expect($answer->fresh())->toBeNull()
        ->and(ThreadTurnMessage::query()->where('text', 'Go on')->count())->toBe(0)
        ->and(TaskRun::query()->where('thread_id', $new->id)->sole()->prompt)->not->toContain('Go on')
        ->and($hold->refresh()->answer?->value)->toBe('ended');
});

it('starts nothing after /clear when nothing waits', function () {
    $world = queueRewriteIdleWithRequest();
    $world['request']->delete();

    $new = queueRewriteClear($world);

    expect(TaskRun::query()->where('thread_id', $new->id)->count())->toBe(0);
});

it('lists the waiting requests only on the thread that continues the conversation', function () {
    ['thread' => $thread, 'fakes' => $fakes] = queueRewriteIdleWithRequest();
    $fakes['resolver']->shouldReceive('forNewThread')->andReturn(new ResolvedAccount($thread->claudeAccount, 'sonnet'));
    $viewer = User::factory()->create();

    expect(ThreadQueuedMessagesData::for($thread, $viewer))->toHaveCount(1);

    $new = app(ThreadFactory::class)->continuing($thread, $thread->headTask());

    expect(ThreadQueuedMessagesData::for($thread, $viewer))->toBe([])
        ->and(queueRewriteWaiting($thread))->toBe([])
        ->and(queueRewriteWaiting($new))->toHaveCount(1)
        ->and(ThreadQueuedMessagesData::for($new, $viewer))->toHaveCount(1);
});
