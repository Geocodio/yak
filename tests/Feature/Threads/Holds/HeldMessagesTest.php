<?php

use App\Enums\SteeringMode;
use App\Enums\StepHoldAnswer;
use App\Exceptions\ThreadActionRefused;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\QueuedMessages;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

/**
 * Makes a writer of the thread's repository its owner, who may answer its held steps.
 */
function holdWriter(Thread $thread, string $name = 'Dana Scully', int $githubId = 801): User
{
    $repository = Repository::query()->where('slug', $thread->repo)->first() ?? Repository::factory()->create();
    $thread->forceFill(['repo' => $repository->slug])->save();
    $person = User::factory()->create(['github_id' => $githubId, 'name' => $name]);
    $thread->forceFill(['owner_user_id' => $thread->owner_user_id ?? $person->id])->save();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $person), 'write');

    return $person;
}

function heldRunningThread(): array
{
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();
    $hold = StepHold::factory()->create(['thread_id' => $thread->id]);

    return [$thread, $hold];
}

it('keeps a forwarded email note waiting while a step is held and delivers it after the answer', function () {
    [$thread] = heldRunningThread();

    $note = app(ThreadTurns::class)->steer($thread, 'Forwarded note', null, null, source: 'email');

    expect($note->refresh()->mode)->toBe(SteeringMode::Queue)
        ->and(ThreadTurnMessage::query()->where('uuid', $note->uuid)->exists())->toBeFalse();

    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, null, null, 'answer-uuid');
    expect(app(SteeringDelivery::class)->deliver($thread, $note))->toBeFalse();

    StepHold::markSentBy('answer-uuid');

    expect(app(SteeringDelivery::class)->deliver($thread, $note))->toBeTrue()
        ->and(ThreadTurnMessage::query()->where('uuid', $note->uuid)->exists())->toBeTrue();
});

it('delivers the answer bound to the held step and keeps its intent on the turn message', function () {
    [$thread] = heldRunningThread();
    $dana = holdWriter($thread);
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, $uuid);

    $answer = app(ThreadTurns::class)->steer($thread, 'Go on', $dana, null, source: 'thread', intent: 'held_step', uuid: $uuid);

    expect($answer->refresh()->mode)->toBe(SteeringMode::Steer)
        ->and(ThreadTurnMessage::query()->where('uuid', $answer->uuid)->value('intent'))->toBe('held_step');
});

it('does not drain a Yak note into a new prompt while a step is held', function () {
    [$thread] = heldRunningThread();
    $task = $thread->headTask();
    $note = PendingSteeringMessage::query()->create(['root_task_id' => $task->rootTask()->id, 'text' => 'A note', 'source' => 'system', 'mode' => SteeringMode::Queue, 'uuid' => (string) Str::uuid()]);

    expect(PendingSteeringMessage::yakNotesFor($task))->toHaveCount(0);

    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, null, null, 'answer-uuid');
    StepHold::markSentBy('answer-uuid');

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
    [$thread] = heldRunningThread();
    $dana = holdWriter($thread);
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, 'first-answer');

    expect(StepHold::gateClosedFor($thread->id))->toBeTrue()
        ->and(StepHold::gateClosedFor($thread->id, 'first-answer'))->toBeFalse()
        ->and(StepHold::gateClosedFor($thread->id, 'someone-else'))->toBeTrue();

    StepHold::factory()->create(['thread_id' => $thread->id]);

    expect(StepHold::gateClosedFor($thread->id, 'first-answer'))->toBeTrue();
});

it('marks only the steps bound to a message sent, and only when Claude starts it', function () {
    [$thread, $hold] = heldRunningThread();
    $dana = holdWriter($thread);
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, 'answer-uuid');
    $removal = app(ThreadTurns::class)->steer($thread, 'You may no longer push.', $dana, null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');

    StepHold::markSentBy((string) $removal->uuid);
    expect($hold->refresh()->reply_sent_at)->toBeNull();

    StepHold::markSentBy('answer-uuid');
    expect($hold->refresh()->reply_sent_at)->not->toBeNull();
});

it('opens the step again when its queued answer is withdrawn, and refuses to edit it', function () {
    [$thread, $hold] = heldRunningThread();
    $dana = holdWriter($thread);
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
    [$thread, $hold] = heldRunningThread();
    $dana = holdWriter($thread);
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
    [$thread, $hold] = heldRunningThread();
    $dana = holdWriter($thread);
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
    [$thread, $hold] = heldRunningThread();
    $dana = holdWriter($thread);
    $hold->forceFill(['answerable_by' => 'drivers', 'answerer_ids' => [$dana->id]])->save();
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->firstOrFail(), $dana), 'read');
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, $uuid);
    StepHold::factory()->create(['thread_id' => $thread->id, 'answerable_by' => 'writers']);

    expect(HoldAnswerers::keepsAnswer($thread, $uuid, $dana->id))->toBeTrue()
        ->and($hold->refresh()->reply_message_uuid)->toBe($uuid);
});

it('ends an answer that has not reached Claude with the session: a button answer and its allowance go, a typed reply stays a plain request', function () {
    [$thread, $hold] = heldRunningThread();
    $dana = holdWriter($thread);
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
