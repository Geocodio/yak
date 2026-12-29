<?php

use App\Channels\Slack\ThreadStop;
use App\Enums\SteeringMode;
use App\Enums\StepHoldAnswer;
use App\Enums\TaskStatus;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadMessagesData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Models\ThreadSession;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\HeldStepWaits;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\QueuedMessages;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadTurns;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

/**
 * Makes a writer of the thread's repository its owner, who may answer its held steps.
 */
function holdRewriteWriter(Thread $thread, string $name = 'Dana Scully', int $githubId = 801): User
{
    $repository = Repository::query()->where('slug', $thread->repo)->first() ?? Repository::factory()->create();
    $thread->forceFill(['repo' => $repository->slug])->save();
    $person = User::factory()->create(['github_id' => $githubId, 'name' => $name]);
    $thread->forceFill(['owner_user_id' => $thread->owner_user_id ?? $person->id])->save();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $person), 'write');

    return $person;
}

beforeEach(function () {
    freezeTestClock();
});

function holdRewriteRunningThread(): array
{
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    return [$thread, $hold];
}

it('keeps a forwarded email note waiting while a step is held and delivers it after the answer', function () {
    [$thread] = holdRewriteRunningThread();

    $note = app(ThreadTurns::class)->steer($thread, 'Forwarded note', null, null, source: 'email');

    expect($note->refresh()->mode)->toBe(SteeringMode::Queue)
        ->and(ThreadTurnMessage::query()->where('uuid', $note->uuid)->exists())->toBeFalse();

    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, null, null, '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    expect(app(SteeringDelivery::class)->deliver($thread, $note))->toBeFalse();

    StepHold::markSentBy('0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');

    expect(app(SteeringDelivery::class)->deliver($thread, $note))->toBeTrue()
        ->and(ThreadTurnMessage::query()->where('uuid', $note->uuid)->exists())->toBeTrue();
});

it('delivers the answer bound to the held step and keeps its intent on the turn message', function () {
    [$thread] = holdRewriteRunningThread();
    $dana = holdRewriteWriter($thread);
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, $uuid);

    $answer = app(ThreadTurns::class)->steer($thread, 'Go on', $dana, null, source: 'thread', intent: 'held_step', uuid: $uuid);

    expect($answer->refresh()->mode)->toBe(SteeringMode::Steer)
        ->and(ThreadTurnMessage::query()->where('uuid', $answer->uuid)->value('intent'))->toBe('held_step');
});

it('does not drain a Yak note into a new prompt while a step is held', function () {
    [$thread] = holdRewriteRunningThread();
    $task = $thread->headTask();
    $note = PendingSteeringMessage::query()->create(['root_task_id' => $task->rootTask()->id, 'text' => 'A note', 'source' => 'system', 'mode' => SteeringMode::Queue, 'uuid' => (string) Str::uuid()]);

    expect(PendingSteeringMessage::yakNotesFor($task))->toHaveCount(0);

    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, null, null, '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    StepHold::markSentBy('0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');

    expect(PendingSteeringMessage::yakNotesFor($task->refresh())->pluck('id')->all())->toBe([$note->id]);
});

it('does not start a turn for an email note on an idle thread while a step is held', function () {
    fakeTurnCollaborators();
    [$thread, $task] = threadWithTask();
    StepHold::factory()->create(['thread_id' => $thread->id]);

    expect(fn () => app(ThreadTurns::class)->start($task, 'Forwarded note', null, null))->toThrow(ThreadBusy::class);

    expect(TaskRun::query()->where('thread_id', $thread->id)->exists())->toBeFalse();
});

it('lets only the bound answer through, and keeps the gate closed for it while another step is open', function () {
    [$thread] = holdRewriteRunningThread();
    $dana = holdRewriteWriter($thread);
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a02');

    expect(StepHold::gateClosedFor($thread->id))->toBeTrue()
        ->and(StepHold::gateClosedFor($thread->id, '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a02'))->toBeFalse()
        ->and(StepHold::gateClosedFor($thread->id, 'someone-else'))->toBeTrue();

    StepHold::factory()->create(['thread_id' => $thread->id]);

    expect(StepHold::gateClosedFor($thread->id, '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a02'))->toBeTrue();
});

it('marks only the steps bound to a message sent, and only when Claude starts it', function () {
    [$thread, $hold] = holdRewriteRunningThread();
    $dana = holdRewriteWriter($thread);
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    $removal = app(ThreadTurns::class)->steer($thread, 'You may no longer push.', $dana, null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');

    StepHold::markSentBy((string) $removal->uuid);
    expect($hold->refresh()->reply_sent_at)->toBeNull();

    StepHold::markSentBy('0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    expect($hold->refresh()->reply_sent_at)->not->toBeNull();
});

it('opens the step again when its queued answer is withdrawn, and refuses to edit it', function () {
    [$thread, $hold] = holdRewriteRunningThread();
    $dana = holdRewriteWriter($thread);
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::Replied, $dana, null, $uuid);
    $answer = app(ThreadTurns::class)->steer($thread, 'Yes, go ahead', $dana, null, source: 'thread', isQueueOnly: true, uuid: $uuid);
    $root = $thread->headTask()->rootTask();

    expect($answer->answers_hold_ids)->toBe([$hold->id])
        ->and(fn () => app(QueuedMessages::class)->update($root, $dana, $answer->id, null, 'Actually, no'))->toThrow(ThreadActionRefused::class);

    $stranger = User::factory()->create(['github_id' => 899]);
    expect(fn () => app(QueuedMessages::class)->withdraw($root, $answer->id, $stranger))->toThrow(ThreadActionRefused::class)
        ->and($hold->refresh()->answer)->not->toBeNull();

    app(QueuedMessages::class)->withdraw($root, $answer->id, $dana);

    expect($hold->refresh()->answer)->toBeNull()->and($hold->reply_message_uuid)->toBeNull();
});

it('gates again for an answer that goes back to the queue when its turn stops', function () {
    [$thread, $hold] = holdRewriteRunningThread();
    $dana = holdRewriteWriter($thread);
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, $uuid);
    fakeTurnCollaborators()['commands']->shouldReceive('steer', 'interrupt')->zeroOrMoreTimes();
    $answer = app(ThreadTurns::class)->steer($thread, 'Go on', $dana, null, source: 'thread', intent: 'held_step', uuid: $uuid);
    expect($answer->refresh()->mode)->toBe(SteeringMode::Steer);

    app(ThreadTurns::class)->cancelMessages(ThreadTurns::activeTurn($thread));

    expect($answer->refresh()->mode)->toBe(SteeringMode::Queue)
        ->and($hold->refresh()->reply_sent_at)->toBeNull()
        ->and(StepHold::gateClosedFor($thread->id))->toBeTrue()
        ->and(StepHold::gateClosedFor($thread->id, $uuid))->toBeFalse();
});

it('opens the step again and holds the answer back when its author may no longer answer at delivery', function () {
    [$thread, $hold] = holdRewriteRunningThread();
    $dana = holdRewriteWriter($thread);
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, $uuid);
    $answer = app(ThreadTurns::class)->steer($thread, 'Go on', $dana, null, source: 'thread', isQueueOnly: true, intent: 'held_step', uuid: $uuid);
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->firstOrFail(), $dana), 'read');

    $allowance = ThreadAllowance::query()->create(['thread_id' => $thread->id, 'scope' => 'run npm publish', 'user_id' => $dana->id, 'step_hold_id' => $hold->id]);

    expect(app(SteeringDelivery::class)->deliver($thread, $answer))->toBeFalse()
        ->and($hold->refresh()->answer)->toBeNull()
        ->and(PendingSteeringMessage::query()->whereKey($answer->id)->exists())->toBeFalse()
        ->and(ThreadAllowance::query()->whereKey($allowance->id)->exists())->toBeFalse();
});

it('judges a bound answer by the rule of the steps it answers, not of a step held after it', function () {
    [$thread, $hold] = holdRewriteRunningThread();
    $dana = holdRewriteWriter($thread);
    $hold->forceFill(['answerable_by' => 'drivers', 'answerer_ids' => [$dana->id]])->save();
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->firstOrFail(), $dana), 'read');
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, $uuid);
    StepHold::factory()->create(['thread_id' => $thread->id, 'answerable_by' => 'writers']);

    expect(HoldAnswerers::keepsAnswer($thread, $uuid, $dana->id))->toBeTrue()
        ->and($hold->refresh()->reply_message_uuid)->toBe($uuid);
});

it('ends an answer that has not reached Claude with the session: a button answer and its allowance go, a typed reply stays a plain request', function () {
    [$thread, $hold] = holdRewriteRunningThread();
    $dana = holdRewriteWriter($thread);
    $second = StepHold::factory()->create(['thread_id' => $thread->id]);
    $buttonUuid = (string) Str::uuid();
    $typedUuid = (string) Str::uuid();
    StepHold::query()->whereKey($hold->id)->update(['answer' => 'allow_similar', 'answered_at' => now(), 'reply_message_uuid' => $buttonUuid]);
    StepHold::query()->whereKey($second->id)->update(['answer' => 'replied', 'answered_at' => now(), 'reply_message_uuid' => $typedUuid]);
    $allowance = ThreadAllowance::query()->create(['thread_id' => $thread->id, 'scope' => 'run npm publish', 'user_id' => $dana->id, 'step_hold_id' => $hold->id]);
    $button = app(ThreadTurns::class)->steer($thread, 'For the rest of this thread you may run npm publish.', $dana, null, source: 'thread', isQueueOnly: true, intent: 'held_step', uuid: $buttonUuid);
    $typed = app(ThreadTurns::class)->steer($thread, 'Yes, go ahead', $dana, null, source: 'thread', isQueueOnly: true, uuid: $typedUuid);

    app(StepHolds::class)->endFor($thread, endsUnsent: true);

    expect($hold->refresh()->answer?->value)->toBe('ended')
        ->and($second->refresh()->answer?->value)->toBe('ended')
        ->and(PendingSteeringMessage::query()->whereKey($button->id)->exists())->toBeFalse()
        ->and(ThreadAllowance::query()->whereKey($allowance->id)->exists())->toBeFalse()
        ->and($typed->refresh()->isHoldAnswer())->toBeFalse()
        ->and(StepHold::gateClosedFor($thread->id))->toBeFalse();
});

it('carries a recording on with the answer to its held step, without its pull request step', function (StepHoldAnswer $given, bool $isQueued, ?string $shownIntent) {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn');
    [$thread, $task] = threadWithTask();
    $dana = holdRewriteWriter($thread);
    $recording = app(ThreadTurns::class)->start($task, 'Record it', $dana, null, shownText: 'Record a walkthrough', intent: 'record_walkthrough_and_open_pr');
    ThreadSession::factory()->create(['thread_id' => $thread->id]);
    $recording->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $thread->refresh()->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
    StepHold::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $recording->id]);
    app(StepHolds::class)->closeAll($thread, $given, $dana, null, '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    $intent = $given === StepHoldAnswer::Replied ? null : StepHolds::ANSWER_INTENT;

    if ($isQueued) {
        $row = app(ThreadTurns::class)->steer($thread, 'Go on', $dana, null, source: 'thread', isQueueOnly: true, intent: $intent, uuid: '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
        $answer = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();
        $answer = $answer->is($recording) ? app(ThreadTurns::class)->startRequest($task, $row->id) : $answer;
    } else {
        $answer = app(ThreadTurns::class)->start($task, 'Go on', $dana, null, shownText: 'Go on', intent: $intent, answerUuid: '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    }

    $shown = collect(ThreadMessagesData::for($thread->refresh()))->firstWhere('text', 'Go on');
    expect(app(WalkthroughTurn::class)->recordingIntent($answer))->toBe('record_walkthrough')
        ->and($answer->prompt)->toContain('Go on')
        ->and($shown['intent'])->toBe($shownIntent);
})->with([
    'a button' => [StepHoldAnswer::AllowOnce, false, 'held_step'],
    'a typed reply' => [StepHoldAnswer::Replied, false, null],
    'a queued button' => [StepHoldAnswer::AllowOnce, true, 'held_step'],
]);

it('leaves the answer to a step held in any other turn an ordinary answer', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn');
    [$thread, $task] = threadWithTask();
    $dana = holdRewriteWriter($thread);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed]);
    StepHold::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $run->id]);
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');

    app(ThreadTurns::class)->start($task, 'Go on', $dana, null, intent: 'held_step', answerUuid: '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');

    expect(ThreadTurnMessage::query()->where('uuid', '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01')->value('intent'))->toBe('held_step');
});

it('opens the step again for good when a turn would start from an answer whose author may no longer answer', function () {
    [$thread, $task] = threadWithTask();
    $dana = holdRewriteWriter($thread);
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowSimilar, $dana, null, $uuid);
    $answer = app(ThreadTurns::class)->steer($thread, 'Go on', $dana, null, source: 'thread', isQueueOnly: true, intent: 'held_step', uuid: $uuid);
    $allowance = ThreadAllowance::query()->create(['thread_id' => $thread->id, 'scope' => 'run npm publish', 'user_id' => $dana->id, 'step_hold_id' => $hold->id]);
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->firstOrFail(), $dana), 'read');

    expect(fn () => app(ThreadTurns::class)->startRequest($task, $answer->id))->toThrow(HeldStepWaits::class)
        ->and($hold->refresh()->answer)->toBeNull()
        ->and(PendingSteeringMessage::query()->whereKey($answer->id)->exists())->toBeFalse()
        ->and(ThreadAllowance::query()->whereKey($allowance->id)->exists())->toBeFalse();
});

it('takes the allowance back when the unsent answer that gave it is withdrawn', function () {
    [$thread, $hold] = holdRewriteRunningThread();
    $dana = holdRewriteWriter($thread);
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowSimilar, $dana, null, $uuid);
    $answer = app(ThreadTurns::class)->steer($thread, 'For the rest of this thread you may push.', $dana, null, source: 'thread', isQueueOnly: true, intent: 'held_step', uuid: $uuid);
    $allowance = ThreadAllowance::query()->create(['thread_id' => $thread->id, 'scope' => 'push', 'user_id' => $dana->id, 'step_hold_id' => $hold->id]);

    app(QueuedMessages::class)->withdraw($thread->messagesRootTask(), $answer->id, $dana);

    expect($hold->refresh()->answer)->toBeNull()
        ->and(ThreadAllowance::query()->whereKey($allowance->id)->exists())->toBeFalse();
});

it('lets nobody edit or remove the waiting message that takes an allowance back', function () {
    [$thread] = holdRewriteRunningThread();
    $dana = holdRewriteWriter($thread);
    $message = app(ThreadTurns::class)->steer($thread, 'You may no longer push.', $dana, null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');
    $root = $thread->messagesRootTask();

    expect(fn () => app(QueuedMessages::class)->withdraw($root, $message->id, $dana))->toThrow(ThreadActionRefused::class)
        ->and(fn () => app(QueuedMessages::class)->update($root, $dana, $message->id, null, 'You may push.'))->toThrow(ThreadActionRefused::class)
        ->and(collect(ThreadQueuedMessagesData::for($thread, $dana))->firstWhere('id', $message->id))->canRemove->toBeFalse()->canEditText->toBeFalse()
        ->and($message->refresh()->text)->toBe('You may no longer push.');
});

it('keeps the message that takes an allowance back when someone stops the work from Slack, and gives it to the next turn', function () {
    [$thread, $task, $account] = threadWithTask();
    $task->forceFill(['slack_channel' => 'C1', 'slack_thread_ts' => '1.1', 'status' => TaskStatus::Running])->save();
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'claude_account_id' => $account->id, 'turn_state' => TurnState::Running, 'finished_at' => null]);
    $dana = holdRewriteWriter($thread);
    $narrowing = app(ThreadTurns::class)->steer($thread, 'You may no longer push.', $dana, null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');
    $request = app(ThreadTurns::class)->steer($thread, 'Rename the helper', $dana, null, source: 'thread', isQueueOnly: true);

    app(ThreadStop::class)->stop('C1', '1.1');

    expect(PendingSteeringMessage::query()->pluck('id')->all())->toBe([$narrowing->id])
        ->and(ThreadTurns::activeTurn($thread->refresh()))->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(1);

    $next = app(ThreadTurns::class)->start($task->refresh(), 'Look at the tests.', $dana, null);

    expect($next->prompt)->toContain('You may no longer push.')->toContain('Look at the tests.')
        ->and($request->fresh())->toBeNull()
        ->and($narrowing->fresh())->toBeNull();
});

it('puts a taken-back allowance in the queue again when its turn ends before Claude reads it', function () {
    [$thread, $task] = threadWithTask();
    $dana = holdRewriteWriter($thread);
    $narrowing = app(ThreadTurns::class)->steer($thread, 'You may no longer push.', $dana, null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');
    $run = app(ThreadTurns::class)->start($task, 'Look at the tests.', $dana, null);
    expect($narrowing->fresh())->toBeNull();

    app(ThreadTurns::class)->cancelMessages($run);

    $waiting = PendingSteeringMessage::query()->sole();
    expect($waiting->text)->toBe('You may no longer push.')
        ->and($waiting->takesAllowanceBack())->toBeTrue()
        ->and($waiting->author_user_id)->toBe($dana->id);
});

it('never puts a taken-back allowance behind a decision', function () {
    [$thread] = holdRewriteRunningThread();
    $dana = holdRewriteWriter($thread);
    $message = app(ThreadTurns::class)->steer($thread, 'You may no longer push.', $dana, null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');

    expect(fn () => app(ThreadDecisions::class)->raiseByHand($thread, $dana, $message->id, 'Weigh this first'))->toThrow(ThreadActionRefused::class, ThreadDecisions::NOT_HOLDABLE_SENTENCE)
        ->and(collect(ThreadQueuedMessagesData::for($thread, $dana))->firstWhere('id', $message->id))->canRaise->toBeFalse();
});
