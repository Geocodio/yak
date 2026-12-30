<?php

use App\Enums\GitHubVisibility;
use App\Enums\StepHoldAnswer;
use App\Enums\TaskRunKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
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
use App\Services\Connections\ConnectionReadyTurn;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\HeldStepWaits;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\NothingToStart;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->fakes = fakeTurnCollaborators();
    $this->fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill')->byDefault();
});

function turnRewriteHold(Thread $thread, User $answerer, array $attributes = []): StepHold
{
    return StepHold::factory()->create(['thread_id' => $thread->id, 'answerable_by' => HoldAnswerers::DRIVERS, 'answerer_ids' => [$answerer->id], ...$attributes]);
}

function turnRewriteRefuses(Closure $start, string $exception, YakTask $task): void
{
    $runs = TaskRun::query()->where('thread_id', $task->thread_id)->count();
    $messages = ThreadTurnMessage::query()->count();

    expect($start)->toThrow($exception)
        ->and(TaskRun::query()->where('thread_id', $task->thread_id)->count())->toBe($runs)
        ->and(ThreadTurnMessage::query()->count())->toBe($messages);
}

it('writes no turn when the thread cannot run one', function (Closure $prepare, string $exception) {
    [$thread, $task] = threadWithTask();
    $prepare($thread, $task);

    turnRewriteRefuses(fn () => app(ThreadTurns::class)->start($task, 'go', null, null), $exception, $task);
})->with([
    'the thread is on a computer' => [fn (Thread $thread) => $thread->forceFill(['owner_side' => 'device'])->save(), ThreadNotOwnedByYak::class],
    'there is no repository' => [fn (Thread $thread) => $thread->forceFill(['repo' => Thread::UNKNOWN_REPOSITORY])->save(), ThreadActionRefused::class],
    'the repository became public' => [fn (Thread $thread) => Repository::factory()->create(['slug' => $thread->repo, 'github_visibility' => GitHubVisibility::Public]), ThreadActionRefused::class],
    'something else holds the thread' => [fn (Thread $thread) => $thread->forceFill(['lock_holder' => ThreadLockHolder::Sandbox])->save(), ThreadBusy::class],
]);

it('starts no second turn beside one that has not ended', function (TurnState $state) {
    [$thread, $task] = threadWithTask();
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $state]);

    turnRewriteRefuses(fn () => app(ThreadTurns::class)->start($task, 'go', null, null), ThreadBusy::class, $task);
})->with([TurnState::Pending, TurnState::WaitingForAccount, TurnState::WaitingForSandbox, TurnState::Running]);

it('keeps a message to a sub-thread waiting until its brief has run', function () {
    [$thread, $task] = threadWithTask();
    $thread->forceFill(['parent_thread_id' => Thread::factory()->create()->id])->save();

    turnRewriteRefuses(fn () => app(ThreadTurns::class)->start($task, 'too early', null, null), ThreadBusy::class, $task);

    expect(app(ThreadTurns::class)->start($task, 'the brief', null, null, TaskRunKind::Initial)->kind)->toBe(TaskRunKind::Initial);
});

it('never starts a request that was withdrawn or belongs to another thread', function () {
    [$thread, $task] = threadWithTask();
    $withdrawn = PendingSteeringMessage::queueFor($task, 'gone', 'thread');
    $withdrawn->delete();
    $foreign = PendingSteeringMessage::queueFor(YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id]), 'not yours', 'thread');

    turnRewriteRefuses(fn () => app(ThreadTurns::class)->startRequest($task, $withdrawn->id), NothingToStart::class, $task);
    turnRewriteRefuses(fn () => app(ThreadTurns::class)->startRequest($task, $foreign->id), NothingToStart::class, $task);
});

it('writes the turn of a blocked thread and leaves it pending for the person', function (ThreadBlockReason $reason) {
    [$thread, $task] = threadWithTask();
    $thread->forceFill(['blocked_reason' => $reason])->save();
    $this->fakes['sandbox']->shouldNotReceive('ensureAwake');

    $run = app(ThreadTurns::class)->start($task, 'go', null, null);
    app(ThreadTurns::class)->prepare($run);

    expect($run->refresh()->turn_state)->toBe(TurnState::Pending)
        ->and($thread->refresh()->blocked_reason)->toBe($reason);
})->with([ThreadBlockReason::UsageLimit, ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired]);

it('runs a waiting request for its own author, model and effort', function () {
    [$thread, $task] = threadWithTask();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $request = PendingSteeringMessage::queueFor($task, 'Use the wide layout', 'thread', authorName: 'Old Name', authorUserId: $jonas->id);
    $request->update(['model' => 'opus', 'effort' => 'high']);
    $note = PendingSteeringMessage::queueFor($task, 'The build is red', 'system');
    $other = PendingSteeringMessage::queueFor($task, 'Another request', 'slack', authorName: 'Sam Example');

    $run = app(ThreadTurns::class)->startRequest($task, $request->id);

    expect($run->driver_user_id)->toBe($jonas->id)
        ->and($run->model)->toBe('opus')
        ->and($run->effort)->toBe('high')
        ->and($run->kind)->toBe(TaskRunKind::FollowUp)
        ->and($run->prompt)->toBe("- The build is red\n\n[Yak: request from Jonas Lund]\n\nUse the wide layout")
        ->and($run->yak_notes)->toBe(['The build is red'])
        ->and(PendingSteeringMessage::query()->pluck('id')->all())->toBe([$other->id])
        ->and($thread->refresh()->owner_user_id)->toBe($jonas->id)
        ->and($thread->lock_turn_id)->toBe((string) $run->id);
});

it('drops the author of a request that may no longer speak for them', function () {
    [$thread, $task] = threadWithTask();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $request = PendingSteeringMessage::queueFor($task, 'Go on after the merge', 'stack', authorName: 'Priya Nair', authorUserId: $priya->id);
    $request->forceFill(['send_key' => ConnectionReadyTurn::AFTER_MERGE_SEND_KEY . '1'])->save();

    $run = app(ThreadTurns::class)->startRequest($task, $request->id);

    expect($run->driver_user_id)->toBeNull()
        ->and($run->prompt)->not->toContain('Priya Nair')
        ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->whereNotNull('author_user_id')->count())->toBe(0);
});

it('waits behind a held step whatever else wants to start', function (array $hold) {
    [$thread, $task] = threadWithTask();
    $priya = User::factory()->create();
    turnRewriteHold($thread, $priya, $hold);

    turnRewriteRefuses(fn () => app(ThreadTurns::class)->start($task, 'something else', $priya, null), HeldStepWaits::class, $task);
})->with([
    'not answered' => [[]],
    'the answer has not reached Claude' => [['answer' => StepHoldAnswer::AllowOnce, 'reply_message_uuid' => '0b9c3e0e-6d5c-4d7e-9b7a-2f5d1c6a9e11']],
]);

it('starts again once the answer has reached Claude', function () {
    [$thread, $task] = threadWithTask();
    turnRewriteHold($thread, User::factory()->create(), ['answer' => StepHoldAnswer::AllowOnce, 'reply_sent_at' => now()]);

    expect(app(ThreadTurns::class)->start($task, 'go', null, null)->turn_state)->toBe(TurnState::Running);
});

it('starts the turn of the answer to a held step from a person who may answer it', function () {
    [$thread, $task] = threadWithTask();
    $priya = User::factory()->create();
    $uuid = (string) Str::uuid();
    $hold = turnRewriteHold($thread, $priya, ['answer' => StepHoldAnswer::Replied, 'reply_message_uuid' => $uuid]);

    $run = app(ThreadTurns::class)->start($task, 'Go on', $priya, null, queuesAdvance: true, answerUuid: $uuid);

    expect($run->prompt_uuid)->toBe($uuid)
        ->and($hold->refresh()->answer)->toBe(StepHoldAnswer::Replied);
});

it('binds the held step to the new prompt when a queued answer starts', function () {
    [$thread, $task] = threadWithTask();
    $priya = User::factory()->create();
    $request = PendingSteeringMessage::queueFor($task, 'Go on', 'thread', authorName: $priya->name, authorUserId: $priya->id);
    $hold = turnRewriteHold($thread, $priya, ['answer' => StepHoldAnswer::Replied, 'reply_message_uuid' => $request->uuid = (string) Str::uuid()]);
    $request->save();
    // A blocked thread writes the turn and sends nothing, so the step stays as the start left it.
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit])->save();

    $run = app(ThreadTurns::class)->startRequest($task, $request->id);

    expect($run->prompt_uuid)->toBe($hold->refresh()->reply_message_uuid);
});

it('opens the step again and starts nothing when the author of the answer may not answer it', function (bool $isQueued) {
    [$thread, $task] = threadWithTask();
    [$priya, $jonas] = User::factory()->count(2)->create()->all();
    $uuid = (string) Str::uuid();
    $request = null;

    if ($isQueued) {
        $request = PendingSteeringMessage::queueFor($task, 'Go on', 'thread', authorName: $jonas->name, authorUserId: $jonas->id);
        $request->forceFill(['uuid' => $uuid])->save();
    }

    $hold = turnRewriteHold($thread, $priya, ['answer' => StepHoldAnswer::AllowOnce, 'reply_message_uuid' => $uuid]);

    $request?->forceFill(['answers_hold_ids' => [$hold->id], 'intent' => 'held_step'])->save();
    $allowance = ThreadAllowance::query()->create(['thread_id' => $thread->id, 'scope' => 'run npm publish', 'user_id' => $jonas->id, 'step_hold_id' => $hold->id]);

    turnRewriteRefuses(fn () => $isQueued
        ? app(ThreadTurns::class)->startRequest($task, $request->id)
        : app(ThreadTurns::class)->start($task, 'Go on', $jonas, null, answerUuid: $uuid), HeldStepWaits::class, $task);

    expect($hold->refresh()->answer)->toBeNull()
        ->and($hold->reply_message_uuid)->toBeNull()
        ->and($allowance->fresh())->toBeNull()
        ->and($request?->fresh())->toBeNull();
})->with(['sent directly' => false, 'queued' => true]);

it('lets only a person who may answer take an allowance back past a held step, with nothing else', function () {
    [$thread, $task] = threadWithTask();
    [$priya, $jonas] = User::factory()->count(2)->create()->all();
    turnRewriteHold($thread, $priya);
    PendingSteeringMessage::queueFor($task, 'A note that must wait', 'system');

    turnRewriteRefuses(fn () => app(ThreadTurns::class)->start($task, 'Stop allowing it', $jonas, null, intent: HoldAnswerers::NARROWING_INTENT), HeldStepWaits::class, $task);
    $run = app(ThreadTurns::class)->start($task, 'Stop allowing it', $priya, null, intent: HoldAnswerers::NARROWING_INTENT);

    expect($run->prompt)->toBe("[Yak: request from {$priya->name}]\n\nStop allowing it")
        ->and(PendingSteeringMessage::query()->count())->toBe(1);
});

it('takes an empty prompt without a request, for Yak\'s own notes alone', function () {
    [$thread, $task] = threadWithTask();
    PendingSteeringMessage::queueFor($task, 'The build is red', 'system');

    expect(app(ThreadTurns::class)->start($task, '', null, null)->prompt)->toBe('- The build is red');
});

it('keeps the model of a queued message, and makes its sender the owner only of a thread without one', function (bool $hasOwner) {
    [$thread] = threadWithTask();
    $owner = User::factory()->create();
    $thread->forceFill(['owner_user_id' => $hasOwner ? $owner->id : null])->save();
    $sender = User::factory()->create();

    $message = app(ThreadTurns::class)->steer($thread->refresh(), 'Rename it', $sender, 'opus', null, 'thread', null, true);

    expect($message->refresh()->model)->toBe('opus')
        ->and($thread->refresh()->owner_user_id)->toBe($hasOwner ? $owner->id : $sender->id);
})->with(['a thread with an owner' => true, 'a thread without one' => false]);
