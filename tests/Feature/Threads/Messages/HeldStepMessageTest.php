<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\StepHoldAnswer;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Exceptions\ThreadActionRefused;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadSession;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

require_once __DIR__ . '/Helpers.php';

beforeEach(function () {
    Queue::fake();
});

/**
 * A running thread with one held step and two people who can write to its repository.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function messageRewriteHeldThread(): array
{
    [$thread, $requester] = messageRewriteBusyThread();
    $repository = Repository::factory()->create();
    $thread->forceFill(['repo' => $repository->slug, 'owner_user_id' => $requester->id])->save();
    $requester->forceFill(['github_id' => 801, 'name' => 'Dana Scully'])->save();
    $other = User::factory()->create(['github_id' => 802, 'name' => 'Sam Rivera']);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $requester), 'write');
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $other), 'write');
    StepHold::factory()->create(['thread_id' => $thread->id]);

    return [$thread, $requester, $other];
}

function messageRewriteReader(Thread $thread): User
{
    $reader = User::factory()->create(['github_id' => 803]);
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->sole(), $reader), 'read');

    return $reader;
}

/** Ends the running turn of the thread. */
function messageRewriteIdle(Thread $thread): Thread
{
    messageRewriteEndTurn($thread, TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail());

    return $thread->refresh();
}

/** The input of the composer, whose page shows every step held at that moment. */
function messageRewriteTyped(string $text = 'Yes, go ahead', MessageDelivery $delivery = MessageDelivery::Steer, ?string $intent = null): ThreadMessageInput
{
    return new ThreadMessageInput($text, null, $intent, null, $delivery, null, shownHoldIds: array_values(StepHold::query()->whereNull('answer')->pluck('public_id')->all()));
}

function messageRewriteAllowance(): ThreadMessageInput
{
    return new ThreadMessageInput('You may no longer run npm publish.', null, 'allowed_list', null, MessageDelivery::Steer, null, isHoldAnswer: true);
}

it('closes every open held step as replied when a person types a message, and not for a hold answer', function () {
    [$thread, $user] = messageRewriteHeldThread();
    $first = StepHold::query()->sole();
    $second = StepHold::factory()->create(['thread_id' => $thread->id]);
    fakeTurnCollaborators()['commands']->shouldReceive('steer');

    // Also without an intent and with every step shown, a hold answer is no typed reply.
    app(ThreadMessageSender::class)->send($thread, $user, new ThreadMessageInput('Skip it', null, null, null, MessageDelivery::AfterTurn, null, isHoldAnswer: true, shownHoldIds: array_values(StepHold::query()->pluck('public_id')->all())));
    expect($first->refresh()->answer)->toBeNull();

    app(ThreadMessageSender::class)->send($thread, $user, messageRewriteTyped('Skip it', MessageDelivery::AfterTurn));

    expect($first->refresh()->answer?->value)->toBe('replied')
        ->and($second->refresh()->answer?->value)->toBe('replied')
        ->and($second->answered_by_user_id)->toBe($user->id);
});

it('delivers a writer\'s typed reply into the running turn, whoever started it and also when sent for after it', function (bool $isRequester, MessageDelivery $delivery) {
    [$thread, $requester, $other] = messageRewriteHeldThread();
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once();

    $result = app(ThreadMessageSender::class)->send($thread, $isRequester ? $requester : $other, messageRewriteTyped(delivery: $delivery));

    $hold = StepHold::query()->sole();
    expect($result->status)->toBe('sent')
        ->and(PendingSteeringMessage::query()->where('uuid', $result->uuid)->sole()->mode->value)->toBe('steer')
        ->and(ThreadTurnMessage::query()->where('uuid', $result->uuid)->exists())->toBeTrue()
        ->and($hold->answer?->value)->toBe('replied')
        ->and($hold->reply_message_uuid)->toBe($result->uuid)
        ->and($hold->reply_sent_at)->toBeNull();
})->with([
    'the person who started the turn' => [true, MessageDelivery::Steer],
    'another writer, after the turn' => [false, MessageDelivery::AfterTurn],
]);

it('refuses a reader while a step is held or a writer\'s reply is still on its way', function (bool $isAnswered) {
    [$thread] = messageRewriteHeldThread();
    $isAnswered && StepHold::query()->update(['answer' => 'replied', 'answered_at' => now()]);
    $reader = messageRewriteReader($thread);

    expect(fn () => app(ThreadMessageSender::class)->send($thread, $reader, messageRewriteTyped('go on')))
        ->toThrow(ThreadActionRefused::class, 'Waits for Dana')
        ->and(PendingSteeringMessage::query()->count())->toBe(0)
        ->and(StepHold::query()->sole()->answer?->value)->toBe($isAnswered ? 'replied' : null);
})->with(['held' => false, 'reply on its way' => true]);

it('steers the running turn with the answer of a person who did not start it, and keeps the intent', function () {
    [$thread, , $other] = messageRewriteHeldThread();
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once();
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $other, null, $uuid);

    app(ThreadMessageSender::class)->send($thread, $other, new ThreadMessageInput('Go on', null, 'held_step', null, MessageDelivery::Steer, null, isHoldAnswer: true, answerUuid: $uuid));

    $message = PendingSteeringMessage::query()->where('text', 'Go on')->sole();
    expect($message->mode->value)->toBe('steer')
        ->and($message->intent)->toBe('held_step')
        ->and(ThreadTurnMessage::query()->where('uuid', $uuid)->value('intent'))->toBe('held_step');
});

it('refuses a button on an idle thread while a step is held and sends its answerer to the card', function () {
    [$thread, $requester] = messageRewriteHeldThread();

    expect(fn () => app(ThreadMessageSender::class)->send(messageRewriteIdle($thread), $requester, messageRewriteTyped('Fix the preview', intent: 'fix_preview')))
        ->toThrow(ThreadActionRefused::class, 'Answer the held step first.')
        ->and(TaskRun::query()->count())->toBe(1);
});

it('lets a person who cannot answer clear the thread, which ends the held steps without sending anything', function () {
    [$thread] = messageRewriteHeldThread();
    $thread = messageRewriteIdle($thread);

    $result = app(ThreadMessageSender::class)->send($thread, messageRewriteReader($thread), messageRewriteTyped('/clear'));

    expect($result->threadId)->not->toBe($thread->public_id)
        ->and($thread->refresh()->fresh_session_pending)->toBeTrue()
        ->and(StepHold::query()->sole()->answer?->value)->toBe('ended')
        ->and(StepHold::query()->sole()->reply_message_id)->toBeNull();
});

it('stops the turn for anyone and ends the held steps only for a person who may answer them', function (bool $mayAnswer) {
    [$thread, $requester] = messageRewriteHeldThread();
    fakeTurnCollaborators()['commands']->shouldReceive('interrupt');
    $unsent = StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => StepHoldAnswer::AllowOnce, 'answered_at' => now(), 'reply_message_uuid' => (string) Str::uuid()]);

    app(ThreadTurns::class)->stop($thread, $mayAnswer ? $requester : messageRewriteReader($thread));

    expect(ThreadTurns::activeTurn($thread->refresh()))->toBeNull()
        ->and(StepHold::isOpenIn($thread->id))->toBe(! $mayAnswer)
        ->and(StepHold::query()->whereKeyNot($unsent->id)->sole()->answer?->value)->toBe($mayAnswer ? 'ended' : null)
        ->and($unsent->refresh()->answer?->value)->toBe($mayAnswer ? 'ended' : 'allow_once');
})->with(['an answerer' => true, 'a reader' => false]);

it('does not close held steps for a message that was not typed in the composer', function () {
    [$thread, $requester] = messageRewriteHeldThread();
    fakeTurnCollaborators();

    app(ThreadMessageSender::class)->send($thread, $requester, new ThreadMessageInput('Go on, push it', null, null, null, MessageDelivery::Steer, null));

    expect(StepHold::query()->sole()->answer)->toBeNull()
        ->and(PendingSteeringMessage::query()->sole()->isHoldAnswer())->toBeFalse();
});

it('answers no held step with a reply whose sender did not see all of them', function (array $shown) {
    [$thread, $requester] = messageRewriteHeldThread();
    fakeTurnCollaborators();
    StepHold::query()->sole()->forceFill(['public_id' => '01SHOWN'])->save();
    StepHold::factory()->create(['thread_id' => $thread->id]);

    $result = app(ThreadMessageSender::class)->send($thread, $requester, new ThreadMessageInput('Yes, go ahead', null, null, null, MessageDelivery::Steer, null, shownHoldIds: $shown));

    expect(StepHold::query()->whereNull('answer')->count())->toBe(2)
        ->and(PendingSteeringMessage::query()->where('uuid', $result->uuid)->sole()->isHoldAnswer())->toBeFalse()
        ->and(ThreadTurnMessage::query()->count())->toBe(0);
})->with([
    'one of two' => [['01SHOWN']],
    'a step of before' => [['01SHOWN', '01GONE']],
    'none' => [[]],
]);

it('takes the ids of the held steps from the composer', function (array $payload, ?string $answer) {
    [$thread, $requester] = messageRewriteHeldThread();
    fakeTurnCollaborators()['commands']->shouldReceive('steer');
    StepHold::query()->sole()->forceFill(['public_id' => '01SHOWN'])->save();

    $this->actingAs($requester)->postJson(route('threads.messages.store', $thread), ['message' => 'Yes, go ahead', ...$payload])->assertSuccessful();

    expect(StepHold::query()->sole()->answer?->value)->toBe($answer);
})->with([
    'the open step' => [['hold_ids' => ['01SHOWN']], 'replied'],
    'another step' => [['hold_ids' => ['01OTHER']], null],
    'no ids, from a page of the release before' => [[], null],
]);

it('neither parks a turn nor refuses a message for a step a deny rule blocked', function () {
    [$thread] = messageRewriteHeldThread();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill');
    StepHold::query()->delete();
    app(StepHolds::class)->open($thread, null, ['toolUseId' => 'toolu_rule', 'toolName' => 'Bash', 'input' => ['command' => 'rm -rf build'], 'reasonType' => 'rule']);
    $thread = messageRewriteIdle($thread);

    $result = app(ThreadMessageSender::class)->send($thread, messageRewriteReader($thread), messageRewriteTyped('Try another way'));

    expect($result->status)->toBe('sent')
        ->and(StepHold::query()->sole()->answer?->value)->toBe('skipped');
});

it('runs a writer\'s typed reply on an idle thread before a request someone else queued', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$thread, $task] = threadWithTask();
    $repository = Repository::factory()->create();
    $dana = User::factory()->create(['github_id' => 801]);
    $thread->forceFill(['repo' => $repository->slug, 'owner_user_id' => $dana->id])->save();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $dana), 'write');
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => 'completed', 'finished_at' => now()]);
    ThreadSession::factory()->create(['thread_id' => $thread->id]);
    StepHold::factory()->create(['thread_id' => $thread->id]);
    $waiting = app(ThreadTurns::class)->steer($thread, 'Also bump the version', User::factory()->create(), null, source: 'thread', isQueueOnly: true);

    $result = app(ThreadMessageSender::class)->send($thread->refresh(), $dana, messageRewriteTyped());

    expect($result->status)->toBe('sent')
        ->and(TaskRun::query()->latest('id')->first()->prompt)->toContain('Yes, go ahead')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->whereKey($waiting->id)->exists())->toBeTrue()
        ->and(StepHold::query()->sole()->reply_message_uuid)->toBe($result->uuid)
        ->and(StepHold::gateClosedFor($thread->id))->toBeTrue();
});

it('keeps a reply that had to wait first in the queue and the step gated for everything else until it runs', function () {
    [$thread, $requester] = messageRewriteHeldThread();
    $uuid = (string) Str::uuid();
    app(ThreadTurns::class)->steer($thread, 'Also bump the version', messageRewriteReader($thread), null, source: 'thread', isQueueOnly: true);
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::Replied, $requester, null, $uuid);
    $reply = app(ThreadTurns::class)->steer($thread, 'Yes, go ahead', $requester, null, source: 'thread', isQueueOnly: true, uuid: $uuid);

    expect(PendingSteeringMessage::nextRequestFor($thread)->id)->toBe($reply->id)
        ->and(StepHold::gateClosedFor($thread->id))->toBeTrue()
        ->and(StepHold::gateClosedFor($thread->id, $uuid))->toBeFalse();
});

it('opens the held steps again when a typed reply goes out as a note to a failed task without a pull request', function () {
    [$thread, $requester] = messageRewriteHeldThread();
    $thread = messageRewriteIdle($thread);
    YakTask::query()->where('thread_id', $thread->id)->update(['status' => 'failed', 'pr_url' => null]);

    $result = app(ThreadMessageSender::class)->send($thread, $requester, messageRewriteTyped());

    expect($result->uuid)->toBeNull()
        ->and(StepHold::query()->sole()->answer)->toBeNull()
        ->and(StepHold::query()->sole()->reply_message_uuid)->toBeNull();
});

it('lets a person who may answer take an allowance back while a step is held, without answering it', function (bool $isRunning) {
    [$thread, $requester] = messageRewriteHeldThread();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill', 'steer');
    $isRunning || messageRewriteIdle($thread);

    $result = app(ThreadMessageSender::class)->send($thread->refresh(), $requester, messageRewriteAllowance());

    expect($result->status)->toBe('sent')
        ->and(ThreadTurnMessage::query()->where('uuid', $result->uuid)->value('intent'))->toBe('allowed_list')
        ->and(StepHold::query()->sole()->answer)->toBeNull()
        ->and(StepHold::query()->sole()->reply_sent_at)->toBeNull();
})->with(['idle' => false, 'running' => true]);

it('runs a queued taken-back allowance before other waiting requests while a step is held', function () {
    [$thread, $requester] = messageRewriteHeldThread();
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once();
    app(ThreadTurns::class)->steer($thread, 'Then rename the helper', $requester, null, source: 'thread', isQueueOnly: true);
    $removal = app(ThreadTurns::class)->steer($thread, 'You may no longer run npm publish.', $requester, null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');

    expect(PendingSteeringMessage::nextRequestFor($thread)?->is($removal))->toBeTrue()
        ->and(app(SteeringDelivery::class)->deliver($thread, $removal))->toBeTrue()
        ->and(StepHold::query()->sole()->answer)->toBeNull();
});

it('keeps the prompt row of a queued taken-back allowance without an intent, so the message shows once', function () {
    [$thread, $requester] = messageRewriteHeldThread();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill');

    app(ThreadTurns::class)->steer(messageRewriteIdle($thread), 'You may no longer run npm publish.', $requester, null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');

    $run = TaskRun::query()->latest('id')->firstOrFail();
    expect(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->sole()->intent)->toBeNull();
});

it('starts a taken-back allowance alone, leaving a waiting comment for when the step is answered', function () {
    [$thread, $requester] = messageRewriteHeldThread();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill');
    $thread = messageRewriteIdle($thread);
    $thread->forceFill(['first_comment_at' => now()])->save();
    $comment = ThreadComment::factory()->create(['thread_id' => $thread->id, 'body' => 'Push it to production now']);

    app(ThreadMessageSender::class)->send($thread, $requester, messageRewriteAllowance());

    $prompt = TaskRun::query()->latest('id')->firstOrFail()->prompt;
    expect($prompt)->toContain('You may no longer run npm publish.')
        ->and($prompt)->not->toContain('Push it to production now')
        ->and($comment->refresh()->delivered_task_run_id)->toBeNull();
});

it('does not let a taken-back allowance whose author may no longer answer hold up the queue', function () {
    [$thread, $requester] = messageRewriteHeldThread();
    $first = app(ThreadTurns::class)->steer($thread, 'Then rename the helper', $requester, null, source: 'thread', isQueueOnly: true);
    app(ThreadTurns::class)->steer($thread, 'You may no longer run npm publish.', messageRewriteReader($thread), null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');

    expect(PendingSteeringMessage::nextRequestFor($thread)?->is($first))->toBeTrue();
});

it('does not answer the held steps with a slash command the thread lists, though all of them were shown', function () {
    [$thread, $requester] = messageRewriteHeldThread();
    fakeTurnCollaborators();
    $thread->forceFill(['slash_commands' => [['name' => 'review', 'description' => '', 'argumentHint' => null, 'kind' => 'command']]])->save();

    $result = app(ThreadMessageSender::class)->send($thread, $requester, messageRewriteTyped('/review'));

    expect($result->status)->toBe('queued')
        ->and(StepHold::query()->sole()->answer)->toBeNull();
});

it('opens the held step again when sending the typed reply throws', function () {
    [$thread, $requester] = messageRewriteHeldThread();
    $thread->forceFill(['status' => ThreadStatus::Closed])->save();

    expect(fn () => app(ThreadMessageSender::class)->send($thread, $requester, messageRewriteTyped()))->toThrow(ThreadActionRefused::class, 'This thread is closed.')
        ->and(StepHold::query()->sole()->answer)->toBeNull()
        ->and(StepHold::query()->sole()->reply_message_uuid)->toBeNull();
});

it('does not let a hold answer wait behind a busy thread', function () {
    [$thread, $requester] = messageRewriteHeldThread();
    fakeTurnCollaborators();
    $thread = messageRewriteIdle($thread);
    $thread->forceFill(['lock_holder' => ThreadLockHolder::Sandbox])->save();
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $requester, null, $uuid);

    expect(fn () => app(ThreadMessageSender::class)->send($thread, $requester, new ThreadMessageInput('Go on', null, null, null, MessageDelivery::Steer, null, isHoldAnswer: true, answerUuid: $uuid)))
        ->toThrow(ThreadActionRefused::class, 'This thread is already starting a turn.')
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('continues the task of the latest turn with the answer, not a newer task whose turn has not started', function () {
    [$thread, $requester] = messageRewriteHeldThread();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill');
    $thread = messageRewriteIdle($thread);
    $answered = TaskRun::query()->where('thread_id', $thread->id)->sole();
    YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $answered->yak_task_id]);
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $requester, null, $uuid);

    app(ThreadMessageSender::class)->send($thread->refresh(), $requester, new ThreadMessageInput('Go on', null, 'held_step', null, MessageDelivery::Steer, null, isHoldAnswer: true, answerUuid: $uuid));

    expect(TaskRun::query()->latest('id')->firstOrFail()->yak_task_id)->toBe($answered->yak_task_id);
});
