<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\MessageDelivery;
use App\Enums\RunnerState;
use App\Enums\StepHoldAnswer;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Models\ClaudeAccount;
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
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\SendKeys;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

const SENDER_KEY = '0b9c3e0e-6d5c-4d7e-9b7a-2f5d1c6a9e11';

/** A message typed in the web composer, whose page shows every step held at that moment. */
function senderInput(string $text = 'Use the staging bucket', MessageDelivery $delivery = MessageDelivery::Steer, ?string $key = SENDER_KEY, ?string $intent = null): ThreadMessageInput
{
    return new ThreadMessageInput($text, null, $intent, $key, $delivery, null, shownHoldIds: array_values(StepHold::query()->whereNull('answer')->pluck('public_id')->all()));
}

/** @return array{0: Thread, 1: User} */
function runningThreadForSender(): array
{
    [$thread] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();

    return [$thread, User::factory()->create(['name' => 'Test person'])];
}

it('returns the first result for a repeated send key and sends once', function () {
    [$thread, $user] = runningThreadForSender();
    $input = senderInput(delivery: MessageDelivery::AfterTurn);

    $first = app(ThreadMessageSender::class)->send($thread, $user, $input);
    $second = app(ThreadMessageSender::class)->send($thread, $user, $input);

    expect($first->status)->toBe('queued')
        ->and($first->uuid)->not->toBeNull()
        ->and($second)->toEqual($first)
        ->and(PendingSteeringMessage::where('text', 'Use the staging bucket')->count())->toBe(1);
});

it('starts a turn on an idle thread for both deliveries', function (MessageDelivery $delivery) {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$thread, $task] = threadWithTask();
    $user = User::factory()->create();

    $result = app(ThreadMessageSender::class)->send($thread, $user, senderInput(delivery: $delivery, key: null));

    expect($result->status)->toBe('sent')
        ->and($result->uuid)->toBe(TaskRun::where('thread_id', $thread->id)->latest('id')->value('prompt_uuid'));
})->with([MessageDelivery::Steer, MessageDelivery::AfterTurn]);

it('steers a running turn and queues when delivery refuses', function () {
    [$thread, $user] = runningThreadForSender();
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once();

    $sent = app(ThreadMessageSender::class)->send($thread, $user, senderInput('Steer this', key: null));
    expect($sent->status)->toBe('sent');

    $this->mock(SteeringDelivery::class)->shouldReceive('deliver')->andReturn(false);
    $queued = app(ThreadMessageSender::class)->send($thread, $user, senderInput('Queue this', key: null));
    expect($queued->status)->toBe('queued');
});

it('answers a repeat that arrives while the first send runs', function () {
    [$thread, $user] = runningThreadForSender();
    app()->instance(SendKeys::class, new SendKeys(lockWaitSeconds: 0));
    $name = "thread-send-result:{$thread->id}:{$user->id}:" . SENDER_KEY;
    $lock = Cache::lock("{$name}:lock", 30);
    expect($lock->get())->toBeTrue();

    try {
        app(ThreadMessageSender::class)->send($thread, $user, senderInput(delivery: MessageDelivery::AfterTurn));
        $this->fail('Expected a 503.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(503)
            ->and(Cache::get($name))->toBeNull()
            ->and(PendingSteeringMessage::count())->toBe(0);
    }

    $lock->release();
    app(ThreadMessageSender::class)->send($thread, $user, senderInput(delivery: MessageDelivery::AfterTurn));

    expect(PendingSteeringMessage::count())->toBe(1);
});

it('runs again after a refused first attempt', function () {
    [$thread, $user] = runningThreadForSender();
    $thread->forceFill(['status' => ThreadStatus::Closed])->save();

    expect(fn () => app(ThreadMessageSender::class)->send($thread, $user, senderInput(delivery: MessageDelivery::AfterTurn)))
        ->toThrow(fn (ThreadActionRefused $refusal) => $refusal->errorCode === 'thread_closed');

    $thread->forceFill(['status' => ThreadStatus::Open])->save();
    $result = app(ThreadMessageSender::class)->send($thread->refresh(), $user, senderInput(delivery: MessageDelivery::AfterTurn));

    expect($result->status)->toBe('queued')
        ->and(PendingSteeringMessage::count())->toBe(1);
});

it('stores the clear result with the new thread id', function () {
    [$thread] = threadWithTask();
    $thread->forceFill(['blocked_reason' => null])->save();
    $user = User::factory()->create();
    $input = senderInput('/clear');

    $first = app(ThreadMessageSender::class)->send($thread, $user, $input);
    $second = app(ThreadMessageSender::class)->send($thread, $user, $input);

    expect(Thread::whereNotNull('continued_from_thread_id')->count())->toBe(1)
        ->and($first->threadId)->toBe(Thread::whereNotNull('continued_from_thread_id')->value('public_id'))
        ->and($second)->toEqual($first)
        ->and($first->uuid)->toBeNull()
        ->and($first->toArray())->toHaveKey('uuid', null);
});

it('ignores a value the old web code left under the key', function () {
    [$thread, $user] = runningThreadForSender();
    Cache::put("thread-send:{$thread->id}:{$user->id}:" . SENDER_KEY, true, 600);
    Cache::put("thread-send-result:{$thread->id}:{$user->id}:" . SENDER_KEY, true, 600);
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->once();

    $result = app(ThreadMessageSender::class)->send($thread, $user, senderInput());

    expect($result)->toBeInstanceOf(ThreadMessageResult::class)
        ->and($result->status)->toBe('sent')
        ->and(PendingSteeringMessage::where('text', 'Use the staging bucket')->count())->toBe(1);
});

it('refuses each state with its code', function (Closure $arrange, string $code, string $message, array $details) {
    [$thread, $user] = runningThreadForSender();
    $input = $arrange($thread);
    $input = $input instanceof ThreadMessageInput ? $input : null;

    try {
        app(ThreadMessageSender::class)->send($thread->refresh(), $user, $input ?? senderInput(key: null));
        $this->fail('Expected a refusal.');
    } catch (ThreadActionRefused $refusal) {
        expect($refusal->errorCode)->toBe($code)
            ->and($refusal->getMessage())->toBe($message)
            ->and($refusal->details)->toBe($details);
    }
})->with([
    'closed' => [fn (Thread $thread) => $thread->forceFill(['status' => ThreadStatus::Closed])->save(), 'thread_closed', 'This thread is closed.', []],
    'device' => [fn (Thread $thread) => $thread->forceFill(['owner_side' => ThreadOwnerSide::Device])->save(), 'thread_owned_by_device', 'Your computer is working on this thread. Hand it back to Yak before sending a message.', []],
    'waiting' => [function (Thread $thread) {
        $thread->runs()->delete();
        $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForRepository])->save();
    }, 'thread_blocked', 'This thread has not started yet. It starts when its repository is set up.', ['reason' => 'waiting_for_repository']],
    'no tasks' => [fn (Thread $thread) => $thread->tasks()->delete(), 'thread_blocked', 'This thread has not started yet. It starts when its repository is set up.', ['reason' => 'no_task']],
    'intent while running' => [fn () => senderInput(key: null, intent: 'fix_preview'), 'turn_running', 'Yak is already working on this thread.', []],
    'busy' => [function () {
        test()->mock(ThreadTurns::class)->shouldReceive('steer')->andThrow(new ThreadBusy);
    }, 'turn_running', 'This thread is already starting a turn. Give it a moment.', []],
    'taken by device' => [function () {
        test()->mock(ThreadTurns::class)->shouldReceive('steer')->andThrow(new ThreadNotOwnedByYak);
    }, 'thread_owned_by_device', 'Your computer is working on this thread. Hand it back to Yak before sending a message.', []],
]);

it('reads the publish acknowledgement from the input, not the request', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    $user = User::factory()->create();
    $thread = Thread::factory()->private($user)->create(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet']);
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $input = new ThreadMessageInput('x', null, 'record_walkthrough_and_open_pr', null, MessageDelivery::Steer, null, true);

    expect(app(ThreadMessageSender::class)->send($thread, $user, $input)->status)->toBe('sent');
});

/**
 * A thread where Priya's message started a turn through the sender, with the runner busy on it.
 *
 * @return array{0: Thread, 1: User, 2: array{commands: MockInterface}}
 */
function turnStartedByPriya(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort');
    $fakes['commands']->shouldReceive('turn')->andReturnNull();
    [$thread] = threadWithTask();
    $priya = User::factory()->create(['name' => 'Priya Nair']);

    app(ThreadMessageSender::class)->send($thread, $priya, senderInput('Build the export', key: null));
    $thread->forceFill(['runner_state' => RunnerState::Busy, 'runner_model' => 'sonnet'])->save();

    return [$thread, $priya, $fakes];
}

it('steers the running turn when its requester writes', function () {
    [$thread, $priya, $fakes] = turnStartedByPriya();
    $fakes['commands']->shouldReceive('steer')->once()->with(Mockery::any(), Mockery::type('string'), "[Yak: steer from Priya Nair]\n\nAlso the footer");

    $result = app(ThreadMessageSender::class)->send($thread, $priya, senderInput('Also the footer', key: null));

    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();
    expect($result->status)->toBe('sent')
        ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Steer)->count())->toBe(1);
});

it("queues a teammate's message as its own request while Claude works for someone else", function () {
    [$thread, , $fakes] = turnStartedByPriya();
    $fakes['commands']->shouldNotReceive('steer');
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);

    $result = app(ThreadMessageSender::class)->send($thread, $jonas, senderInput('Please rename the column', key: null));

    $waiting = PendingSteeringMessage::queuedRequestsFor($thread)->get();
    expect($result->status)->toBe('queued')
        ->and($waiting)->toHaveCount(1)
        ->and($waiting->first()->author_user_id)->toBe($jonas->id);
});

it("steers Yak's own running work for anyone", function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn');
    [$thread, $task] = threadWithTask();
    app(ThreadTurns::class)->start($task, 'CI is red, fix it', null, null);
    $thread->forceFill(['runner_state' => RunnerState::Busy, 'runner_model' => 'sonnet'])->save();
    $fakes['commands']->shouldReceive('steer')->once();

    $result = app(ThreadMessageSender::class)->send($thread, User::factory()->create(), senderInput('Use the staging bucket', key: null));

    expect($result->status)->toBe('sent')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->exists())->toBeFalse();
});

it('queues the second of two messages sent at once to an idle thread', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn');
    [$thread] = threadWithTask();
    $real = app(ThreadTurns::class);
    $turns = Mockery::mock($real)->makePartial();
    $turns->shouldReceive('start')->once()->andThrow(new ThreadBusy('Another message is starting the turn.'));
    app()->instance(ThreadTurns::class, $turns);

    $result = app(ThreadMessageSender::class)->send($thread, User::factory()->create(['name' => 'Sam Example']), senderInput('Second message', key: null));

    expect($result->status)->toBe('queued')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('text')->all())->toBe(['Second message']);
});

it('keeps the questions of an answer on its message, on an idle thread and in a running turn', function (bool $isRunning) {
    $card = ['questions' => [['header' => '', 'question' => 'Use the new endpoint?', 'options' => [], 'other' => 'Yes', 'skipped' => false]], 'note' => null, 'leftToClaude' => false, 'cancelled' => false];
    [$thread, $user] = $isRunning ? runningThreadForSender() : [threadWithTask()[0], User::factory()->create()];
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'steer');

    $result = app(ThreadMessageSender::class)->send($thread, $user, new ThreadMessageInput('Yes', null, null, null, MessageDelivery::Steer, null, answeredQuestions: $card));

    expect($result->status)->toBe('sent')
        ->and(ThreadTurnMessage::where('uuid', $result->uuid)->sole()->answered_questions)->toBe($card);
})->with(['idle' => false, 'running' => true]);

/** @return array{0: Thread, 1: User, 2: User} */
function holdThreadWithTwoWriters(): array
{
    [$thread, $requester] = runningThreadForSender();
    $repository = Repository::factory()->create();
    $thread->forceFill(['repo' => $repository->slug, 'owner_user_id' => $requester->id])->save();
    $requester->forceFill(['github_id' => 801, 'name' => 'Dana Scully'])->save();
    $other = User::factory()->create(['github_id' => 802, 'name' => 'Sam Rivera']);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $requester), 'write');
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $other), 'write');
    StepHold::factory()->create(['thread_id' => $thread->id]);

    return [$thread, $requester, $other];
}

it('closes every open held step as replied when a person types a message, and not for a hold answer', function () {
    [$thread, $user] = holdThreadWithTwoWriters();
    $first = StepHold::query()->firstOrFail();
    $second = StepHold::factory()->create(['thread_id' => $thread->id]);

    app(ThreadMessageSender::class)->send($thread, $user, new ThreadMessageInput('Skip it', null, 'held_step', null, MessageDelivery::AfterTurn, null, isHoldAnswer: true));
    expect($first->refresh()->answer)->toBeNull();

    app(ThreadMessageSender::class)->send($thread, $user, senderInput('Skip it', MessageDelivery::AfterTurn, null));

    expect($first->refresh()->answer?->value)->toBe('replied')
        ->and($second->refresh()->answer?->value)->toBe('replied')
        ->and($second->answered_by_user_id)->toBe($user->id);
});

it('refuses a message from a person without write access while a held step is open', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();
    $reader = User::factory()->create(['github_id' => 803]);
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->firstOrFail(), $reader), 'read');

    expect(fn () => app(ThreadMessageSender::class)->send($thread, $reader, senderInput('go on', MessageDelivery::Steer, null)))
        ->toThrow(ThreadActionRefused::class, 'Waits for Dana');

    expect(StepHold::query()->whereNull('answer')->count())->toBe(1);
});

it('steers the running turn with the answer of a person who did not start it, and keeps the intent', function () {
    [$thread, $requester, $other] = holdThreadWithTwoWriters();
    $uuid = (string) Str::uuid();
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $other, null, $uuid);
    $input = new ThreadMessageInput('Go on', null, 'held_step', null, MessageDelivery::Steer, null, isHoldAnswer: true, answerUuid: $uuid);

    app(ThreadMessageSender::class)->send($thread, $other, $input);

    $message = PendingSteeringMessage::query()->where('text', 'Go on')->firstOrFail();
    expect($message->mode->value)->toBe('steer')->and($message->intent)->toBe('held_step');
});

it('delivers a writer\'s typed reply to the running turn and closes the held steps with it', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();

    $result = app(ThreadMessageSender::class)->send($thread, $requester, senderInput('Yes, go ahead', MessageDelivery::Steer, null));

    expect($result->status)->toBe('sent')
        ->and(StepHold::query()->first()->answer?->value)->toBe('replied')
        ->and(ThreadTurnMessage::query()->where('uuid', $result->uuid)->exists())->toBeTrue()
        ->and(StepHold::query()->first()->reply_message_uuid)->toBe($result->uuid)
        ->and(StepHold::query()->first()->reply_sent_at)->toBeNull();
});

it('steers a typed reply of a writer who did not start the turn into it, even when sent for after the turn', function () {
    [$thread, , $other] = holdThreadWithTwoWriters();

    $result = app(ThreadMessageSender::class)->send($thread, $other, senderInput('Yes, go ahead', MessageDelivery::AfterTurn, null));

    expect($result->status)->toBe('sent')
        ->and(PendingSteeringMessage::query()->where('uuid', $result->uuid)->sole()->mode->value)->toBe('steer')
        ->and(StepHold::query()->sole()->answer?->value)->toBe('replied');
});

it('refuses a reader while a writer\'s reply to a held step is still being sent', function () {
    [$thread] = holdThreadWithTwoWriters();
    StepHold::query()->update(['answer' => 'replied', 'answered_at' => now()]);
    $reader = User::factory()->create(['github_id' => 803]);
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->firstOrFail(), $reader), 'read');

    expect(fn () => app(ThreadMessageSender::class)->send($thread, $reader, senderInput('go on', MessageDelivery::Steer, null)))
        ->toThrow(ThreadActionRefused::class, 'Waits for Dana');
});

it('refuses a button on an idle thread while a step is held and names who can answer', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();
    TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Completed->value, 'finished_at' => now()]);
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);

    expect(fn () => app(ThreadMessageSender::class)->send($thread->refresh(), $requester, senderInput('Fix the preview', MessageDelivery::Steer, null, 'fix_preview')))
        ->toThrow(ThreadActionRefused::class, 'Answer the held step first.');
});

it('lets a person who cannot answer clear the thread, which ends the held steps without sending anything', function () {
    [$thread] = holdThreadWithTwoWriters();
    TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Completed->value, 'finished_at' => now()]);
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);
    $reader = User::factory()->create(['github_id' => 803]);
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->firstOrFail(), $reader), 'read');

    $result = app(ThreadMessageSender::class)->send($thread->refresh(), $reader, senderInput('/clear', MessageDelivery::Steer, null));

    expect($result->threadId)->not->toBe($thread->public_id)
        ->and($thread->refresh()->fresh_session_pending)->toBeTrue()
        ->and(StepHold::query()->sole()->answer?->value)->toBe('ended')
        ->and(StepHold::query()->sole()->reply_message_id)->toBeNull();
});

it('ends the held steps when a person who may answer stops the turn', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();

    app(ThreadTurns::class)->stop($thread, $requester);

    expect(StepHold::query()->sole()->answer?->value)->toBe('ended')
        ->and(StepHold::isOpenIn($thread->id))->toBeFalse();
});

it('stops the turn of a person who may not answer and keeps the held steps open', function () {
    [$thread] = holdThreadWithTwoWriters();
    $reader = User::factory()->create(['github_id' => 803]);
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->firstOrFail(), $reader), 'read');

    app(ThreadTurns::class)->stop($thread, $reader);

    expect(ThreadTurns::activeTurn($thread->refresh()))->toBeNull()
        ->and(StepHold::isOpenIn($thread->id))->toBeTrue();
});

it('does not close held steps for a message that was not typed in the composer', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();

    app(ThreadMessageSender::class)->send($thread, $requester, new ThreadMessageInput('Go on, push it', null, null, null, MessageDelivery::Steer, null));

    expect(StepHold::query()->sole()->answer)->toBeNull()
        ->and(PendingSteeringMessage::query()->where('text', 'Go on, push it')->sole()->isHoldAnswer())->toBeFalse();
});

it('answers no held step with a reply whose sender did not see all of them', function (array $shown) {
    [$thread, $requester] = holdThreadWithTwoWriters();
    StepHold::query()->sole()->forceFill(['public_id' => '01SHOWN'])->save();
    StepHold::factory()->create(['thread_id' => $thread->id]);

    $result = app(ThreadMessageSender::class)->send($thread, $requester, new ThreadMessageInput('Yes, go ahead', null, null, null, MessageDelivery::Steer, null, shownHoldIds: $shown));

    $message = PendingSteeringMessage::query()->where('uuid', $result->uuid)->sole();
    expect(StepHold::query()->whereNull('answer')->count())->toBe(2)
        ->and($message->isHoldAnswer())->toBeFalse()
        ->and(ThreadTurnMessage::query()->where('uuid', $result->uuid)->exists())->toBeFalse();
})->with([
    'one of two' => [['01SHOWN']],
    'a step of before' => [['01SHOWN', '01GONE']],
    'none' => [[]],
]);

it('takes the ids of the held steps from the composer', function (array $payload, ?string $answer) {
    [$thread, $requester] = holdThreadWithTwoWriters();
    StepHold::query()->sole()->forceFill(['public_id' => '01SHOWN'])->save();

    $this->actingAs($requester)->postJson(route('threads.messages.store', $thread), ['message' => 'Yes, go ahead', ...$payload])->assertSuccessful();

    expect(StepHold::query()->sole()->answer?->value)->toBe($answer);
})->with([
    'the open step' => [['hold_ids' => ['01SHOWN']], 'replied'],
    'another step' => [['hold_ids' => ['01OTHER']], null],
    'no ids, from a page of the release before' => [[], null],
]);

it('neither parks a turn nor refuses a message for a step a deny rule blocked', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();
    StepHold::query()->delete();
    app(StepHolds::class)->open($thread, null, ['toolUseId' => 'toolu_rule', 'toolName' => 'Bash', 'input' => ['command' => 'rm -rf build'], 'reasonType' => 'rule']);
    TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Completed->value, 'finished_at' => now()]);
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);
    $reader = User::factory()->create(['github_id' => 803]);
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->firstOrFail(), $reader), 'read');

    $result = app(ThreadMessageSender::class)->send($thread->refresh(), $reader, senderInput('Try another way', MessageDelivery::Steer, null));

    expect($result->status)->toBe('sent')
        ->and(StepHold::query()->sole()->answer?->value)->toBe('skipped');
});

it('runs a writer\'s typed reply on an idle thread before a request someone else queued', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$thread, $task] = threadWithTask();
    $repository = Repository::factory()->create();
    $dana = User::factory()->create(['github_id' => 801, 'name' => 'Dana Scully']);
    $thread->forceFill(['repo' => $repository->slug, 'owner_user_id' => $dana->id])->save();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $dana), 'write');
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed->value, 'finished_at' => now()]);
    // The session that held the step goes on.
    ThreadSession::factory()->create(['thread_id' => $thread->id]);
    StepHold::factory()->create(['thread_id' => $thread->id]);
    $reader = User::factory()->create(['github_id' => 803]);
    $waiting = app(ThreadTurns::class)->steer($thread, 'Also bump the version', $reader, null, source: 'thread', isQueueOnly: true);

    $result = app(ThreadMessageSender::class)->send($thread->refresh(), $dana, senderInput('Yes, go ahead', MessageDelivery::Steer, null));

    expect($result->status)->toBe('sent')
        ->and(TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first()->prompt)->toContain('Yes, go ahead')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->whereKey($waiting->id)->exists())->toBeTrue()
        ->and(StepHold::query()->sole()->reply_message_uuid)->toBe($result->uuid)
        ->and(StepHold::gateClosedFor($thread->id))->toBeTrue();
});

it('keeps a reply that had to wait first in the queue and the step gated for everything else until it runs', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();
    $reader = User::factory()->create(['github_id' => 803]);
    $uuid = (string) Str::uuid();
    app(ThreadTurns::class)->steer($thread, 'Also bump the version', $reader, null, source: 'thread', isQueueOnly: true);
    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::Replied, $requester, null, $uuid);
    $reply = app(ThreadTurns::class)->steer($thread, 'Yes, go ahead', $requester, null, source: 'thread', isQueueOnly: true, uuid: $uuid);

    expect(PendingSteeringMessage::nextRequestFor($thread)->id)->toBe($reply->id)
        ->and(StepHold::gateClosedFor($thread->id))->toBeTrue()
        ->and(StepHold::gateClosedFor($thread->id, $uuid))->toBeFalse();
});

it('opens the held steps again when a typed reply goes out as a note to a failed task without a pull request', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();
    TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Completed->value, 'finished_at' => now()]);
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);
    YakTask::query()->where('thread_id', $thread->id)->update(['status' => 'failed', 'pr_url' => null]);

    $result = app(ThreadMessageSender::class)->send($thread->refresh(), $requester, senderInput('Yes, go ahead', MessageDelivery::Steer, null));

    expect($result->uuid)->toBeNull()
        ->and(StepHold::query()->sole()->answer)->toBeNull()
        ->and(StepHold::query()->sole()->reply_message_uuid)->toBeNull();
});

it('lets a person who may answer take an allowance back while a step is held, without answering it', function (bool $isRunning) {
    [$thread, $requester] = holdThreadWithTwoWriters();

    if (! $isRunning) {
        fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill')->zeroOrMoreTimes();
        TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Completed->value, 'finished_at' => now(), 'yak_task_id' => $thread->headTask()?->id]);
        Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);
    }

    $result = app(ThreadMessageSender::class)->send($thread->refresh(), $requester, new ThreadMessageInput('You may no longer run npm publish.', null, 'allowed_list', null, MessageDelivery::Steer, null, isHoldAnswer: true));

    expect($result->status)->toBe('sent')
        ->and(ThreadTurnMessage::query()->where('uuid', $result->uuid)->value('intent'))->toBe('allowed_list')
        ->and(StepHold::query()->sole()->answer)->toBeNull()
        ->and(StepHold::query()->sole()->reply_sent_at)->toBeNull();
})->with(['idle' => false, 'running' => true]);

it('runs a queued taken-back allowance before other waiting requests while a step is held', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();
    app(ThreadTurns::class)->steer($thread, 'Then rename the helper', $requester, null, source: 'thread', isQueueOnly: true);
    $removal = app(ThreadTurns::class)->steer($thread, 'You may no longer run npm publish.', $requester, null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');

    expect(PendingSteeringMessage::nextRequestFor($thread)?->is($removal))->toBeTrue()
        ->and(app(SteeringDelivery::class)->deliver($thread, $removal))->toBeTrue()
        ->and(StepHold::query()->sole()->answer)->toBeNull();
});

it('keeps the prompt row of a queued taken-back allowance without an intent, so the message shows once', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill')->zeroOrMoreTimes();
    TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Completed->value, 'finished_at' => now(), 'yak_task_id' => $thread->headTask()?->id]);
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);
    app(ThreadTurns::class)->steer($thread->refresh(), 'You may no longer run npm publish.', $requester, null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');

    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    expect(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->sole()->intent)->toBeNull();
});

it('starts a taken-back allowance alone, leaving a waiting comment for when the step is answered', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'kill')->zeroOrMoreTimes();
    TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Completed->value, 'finished_at' => now(), 'yak_task_id' => $thread->headTask()?->id]);
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null, 'first_comment_at' => now()]);
    $comment = ThreadComment::factory()->create(['thread_id' => $thread->id, 'body' => 'Push it to production now']);

    app(ThreadMessageSender::class)->send($thread->refresh(), $requester, new ThreadMessageInput('You may no longer run npm publish.', null, 'allowed_list', null, MessageDelivery::Steer, null, isHoldAnswer: true));

    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    expect($run->prompt)->toContain('You may no longer run npm publish.')
        ->and($run->prompt)->not->toContain('Push it to production now')
        ->and($comment->refresh()->delivered_task_run_id)->toBeNull();
});

it('does not let a taken-back allowance whose author may no longer answer hold up the queue', function () {
    [$thread, $requester] = holdThreadWithTwoWriters();
    $reader = User::factory()->create(['github_id' => 803]);
    RemoteRead::put(GitHubWriteAccess::readKey(Repository::query()->where('slug', $thread->repo)->sole(), $reader), 'read');
    $first = app(ThreadTurns::class)->steer($thread, 'Then rename the helper', $requester, null, source: 'thread', isQueueOnly: true);
    app(ThreadTurns::class)->steer($thread, 'You may no longer run npm publish.', $reader, null, source: 'thread', isQueueOnly: true, intent: 'allowed_list');

    expect(PendingSteeringMessage::nextRequestFor($thread)?->is($first))->toBeTrue();
});
