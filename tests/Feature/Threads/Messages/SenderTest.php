<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadMessagesData;
use App\Jobs\Threads\PrepareThreadTurnJob;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Devices\ShortLockWait;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

require_once __DIR__ . '/Helpers.php';

beforeEach(function () {
    Queue::fake();
});

function messageRewriteLockTimeout(): QueryException
{
    $timeout = new QueryException('sqlite', 'select 1', [], new PDOException('lock wait timeout'));
    $timeout->errorInfo = [null, 1205, 'Lock wait timeout exceeded'];

    return $timeout;
}

it('starts a turn for the sender on an idle thread, with the model the composer picked', function (MessageDelivery $delivery) {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$thread] = threadWithTask();
    $user = User::factory()->create();

    $this->actingAs($user)->postJson(route('threads.messages.store', $thread), ['message' => 'Hello', 'model' => 'opus', 'delivery' => $delivery->value])
        ->assertOk()->assertJsonPath('status', 'sent');

    $run = TaskRun::query()->sole();
    expect($run->driver_user_id)->toBe($user->id)
        ->and($run->prompt)->toContain('Hello')
        ->and($thread->refresh()->model)->toBe('opus');
})->with([MessageDelivery::Steer, MessageDelivery::AfterTurn]);

it('steers the running turn by default and queues for after it when the composer asks', function (?string $delivery, string $status, SteeringMode $mode) {
    [$thread, $user] = messageRewriteBusyThread();
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->times($delivery === null ? 1 : 0);

    $this->actingAs($user)->postJson(route('threads.messages.store', $thread), array_filter(['message' => 'Use the staging bucket', 'delivery' => $delivery]))
        ->assertOk()->assertJsonPath('status', $status);

    expect(PendingSteeringMessage::query()->sole()->mode)->toBe($mode);
})->with([
    'default' => [null, 'sent', SteeringMode::Steer],
    'after the turn' => ['after_turn', 'queued', SteeringMode::Queue],
]);

it('rejects an unknown delivery', function () {
    [$thread, $user] = messageRewriteBusyThread();

    $this->actingAs($user)->postJson(route('threads.messages.store', $thread), ['message' => 'Hi', 'delivery' => 'later'])
        ->assertUnprocessable()->assertJsonValidationErrors('delivery');
});

it('says queued when the delivery refuses', function () {
    [$thread, $user] = messageRewriteBusyThread();
    fakeTurnCollaborators();
    $this->mock(SteeringDelivery::class)->shouldReceive('deliver')->andReturn(false);

    expect(app(ThreadMessageSender::class)->send($thread, $user, messageRewriteSendInput(key: null))->status)->toBe('queued');
});

it('refuses each state with its code', function (string $state, string $code, string $message, array $details) {
    [$thread, $user, $run, $task] = messageRewriteBusyThread();

    match ($state) {
        'closed' => $thread->forceFill(['status' => ThreadStatus::Closed])->save(),
        'device' => $thread->forceFill(['owner_side' => ThreadOwnerSide::Device])->save(),
        'waiting' => $run->delete() && $thread->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForRepository])->save(),
        'no tasks' => $task->delete(),
        'busy' => $this->mock(ThreadTurns::class)->shouldReceive('steer')->andThrow(new ThreadBusy),
        'taken' => $this->mock(ThreadTurns::class)->shouldReceive('steer')->andThrow(new ThreadNotOwnedByYak),
        'intent' => null,
    };

    expect(fn () => app(ThreadMessageSender::class)->send($thread->refresh(), $user, messageRewriteSendInput(key: null, intent: $state === 'intent' ? 'fix_preview' : null)))
        ->toThrow(fn (ThreadActionRefused $refusal) => expect($refusal->errorCode)->toBe($code)
            ->and($refusal->getMessage())->toBe($message)
            ->and($refusal->details)->toBe($details))
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
})->with([
    'closed' => ['closed', 'thread_closed', 'This thread is closed.', []],
    'on a computer' => ['device', 'thread_owned_by_device', 'Your computer is working on this thread. Hand it back to Yak before sending a message.', []],
    'waiting for its repository' => ['waiting', 'thread_blocked', 'This thread has not started yet. It starts when its repository is set up.', ['reason' => 'waiting_for_repository']],
    'without tasks' => ['no tasks', 'thread_blocked', 'This thread has not started yet. It starts when its repository is set up.', ['reason' => 'no_task']],
    'a button while a turn runs' => ['intent', 'turn_running', 'Yak is already working on this thread.', []],
    'starting a turn already' => ['busy', 'turn_running', 'This thread is already starting a turn. Give it a moment.', []],
    'moved to a computer meanwhile' => ['taken', 'thread_owned_by_device', 'Your computer is working on this thread. Hand it back to Yak before sending a message.', []],
]);

it('steers the running turn when its requester writes, and queues a teammate as their own request', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn');
    [$thread] = threadWithTask();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    app(ThreadMessageSender::class)->send($thread, $priya, messageRewriteSendInput('Build the export', key: null));
    Queue::pushed(PrepareThreadTurnJob::class)->each(fn (PrepareThreadTurnJob $job) => app()->call([$job, 'handle']));
    $thread->refresh()->forceFill(['runner_state' => RunnerState::Busy, 'runner_model' => 'sonnet'])->save();
    $fakes['commands']->shouldReceive('steer')->once()->with(Mockery::any(), Mockery::type('string'), "[Yak: steer from Priya Nair]\n\nAlso the footer");

    $own = app(ThreadMessageSender::class)->send($thread, $priya, messageRewriteSendInput('Also the footer', key: null));
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $other = app(ThreadMessageSender::class)->send($thread, $jonas, messageRewriteSendInput('Please rename the column', key: null));

    expect($own->status)->toBe('sent')
        ->and($other->status)->toBe('queued')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('author_user_id')->all())->toBe([$jonas->id])
        ->and(ThreadTurnMessage::query()->where('kind', TurnMessageKind::Steer)->sole()->text)->toBe('Also the footer');
});

it('steers Yak\'s own running work for anyone', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort', 'turn');
    [$thread, $task] = threadWithTask();
    app(ThreadTurns::class)->start($task, 'CI is red, fix it', null, null);
    $thread->forceFill(['runner_state' => RunnerState::Busy, 'runner_model' => 'sonnet'])->save();
    $fakes['commands']->shouldReceive('steer')->once();

    expect(app(ThreadMessageSender::class)->send($thread, User::factory()->create(), messageRewriteSendInput(key: null))->status)->toBe('sent')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->exists())->toBeFalse();
});

it('queues the second of two messages sent at once to an idle thread', function () {
    fakeTurnCollaborators();
    [$thread] = threadWithTask();
    $turns = Mockery::mock(app(ThreadTurns::class))->makePartial();
    $turns->shouldReceive('start')->once()->andThrow(new ThreadBusy('Another message is starting the turn.'));
    app()->instance(ThreadTurns::class, $turns);

    expect(app(ThreadMessageSender::class)->send($thread, User::factory()->create(), messageRewriteSendInput('Second message', key: null))->status)->toBe('queued')
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('text')->all())->toBe(['Second message']);
});

it('keeps the questions of an answer on its message, on an idle thread and in a running turn', function (bool $isRunning) {
    $card = ['questions' => [['header' => '', 'question' => 'Use the new endpoint?', 'options' => [], 'other' => 'Yes', 'skipped' => false]], 'note' => null, 'leftToClaude' => false, 'cancelled' => false];
    [$thread, $user] = $isRunning ? messageRewriteBusyThread() : [threadWithTask()[0], User::factory()->create()];
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'steer');

    $result = app(ThreadMessageSender::class)->send($thread, $user, new ThreadMessageInput('Yes', null, null, null, MessageDelivery::Steer, null, answeredQuestions: $card));

    expect($result->status)->toBe('sent')
        ->and(ThreadTurnMessage::query()->where('uuid', $result->uuid)->sole()->answered_questions)->toBe($card);
})->with(['idle' => false, 'running' => true]);

it('keeps the send key on a started turn\'s message and on a steer', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'steer');
    [$idle, $task] = threadWithTask();
    [$busy] = messageRewriteBusyThread();

    app(ThreadTurns::class)->start($task, 'Do it', User::factory()->create(), null, sendKey: MESSAGE_REWRITE_KEY);
    $steer = app(ThreadTurns::class)->steer($busy, 'Use the staging bucket', null, null, null, 'thread', MESSAGE_REWRITE_KEY);

    expect(ThreadMessagesData::for($idle)[0])->toMatchArray(['sendKey' => MESSAGE_REWRITE_KEY, 'mode' => null])
        ->and(ThreadTurnMessage::query()->where('uuid', $steer->uuid)->value('send_key'))->toBe(MESSAGE_REWRITE_KEY);
});

it('queues without delivering when asked, and does not start a turn while one runs', function () {
    [$thread] = messageRewriteBusyThread();
    fakeTurnCollaborators()['commands']->shouldNotReceive('steer');

    $message = app(ThreadTurns::class)->steer($thread, 'Then update the docs', User::factory()->create(), null, null, 'thread', MESSAGE_REWRITE_KEY, true);

    expect($message->mode)->toBe(SteeringMode::Queue)
        ->and(TaskRun::query()->count())->toBe(1)
        ->and(ThreadTurnMessage::query()->count())->toBe(0)
        ->and(collect(ThreadMessagesData::for($thread))->firstWhere('uuid', $message->uuid))->toMatchArray(['state' => 'pending', 'mode' => 'queue', 'sendKey' => MESSAGE_REWRITE_KEY]);
});

it('keeps a delivered steer out of the next prompt and drains a queued message into it', function () {
    [$thread, , $run, $task] = messageRewriteBusyThread();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('steer')->once();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    $steer = app(ThreadTurns::class)->steer($thread, 'Use the staging bucket', null, null, null, 'thread');
    ThreadTurnMessage::query()->where('uuid', $steer->uuid)->update(['state' => 'started']);
    $queued = app(ThreadTurns::class)->steer($thread, 'Then update the docs', null, null, isQueueOnly: true);
    messageRewriteEndTurn($thread, $run);

    $next = app(ThreadTurns::class)->start($task, 'Next step', null, null);

    expect($next->prompt)->toContain('Then update the docs')
        ->and($next->prompt)->not->toContain('Use the staging bucket')
        ->and(PendingSteeringMessage::query()->whereKey($queued->id)->exists())->toBeFalse()
        ->and(PendingSteeringMessage::query()->whereKey($steer->id)->exists())->toBeTrue()
        ->and(array_column(ThreadMessagesData::for($thread), 'text'))->toContain('Use the staging bucket');
});

it('starts a turn for a person\'s message that found the last turn completed, and says it was sent', function (bool $isQueueOnly) {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    [$thread, , $run] = messageRewriteBusyThread();
    messageRewriteEndTurn($thread, $run);

    $message = app(ThreadTurns::class)->steer($thread, 'Then update the docs', User::factory()->create(), null, null, 'thread', null, $isQueueOnly);

    expect(TaskRun::query()->latest('id')->first()->prompt)->toContain('Then update the docs')
        ->and(PendingSteeringMessage::query()->whereKey($message->id)->exists())->toBeFalse()
        ->and($message->mode)->toBe($isQueueOnly ? SteeringMode::Queue : SteeringMode::Steer);
})->with(['a steer that fell back' => false, 'queued on purpose' => true]);

it('never starts a turn from a steer that is not a person\'s thread message', function (string $source, bool $hasSender, bool $isQueueOnly) {
    fakeTurnCollaborators()['commands']->shouldReceive('steer')->andThrow(new RuntimeException('runner gone'));
    [$thread, , $run] = messageRewriteBusyThread();
    messageRewriteEndTurn($thread, $run);

    $message = app(ThreadTurns::class)->steer($thread, 'Framed note', $hasSender ? User::factory()->create() : null, null, null, $source, null, $isQueueOnly);

    expect(TaskRun::query()->count())->toBe(1)
        ->and($message->mode)->toBe(SteeringMode::Queue)
        ->and(PendingSteeringMessage::query()->whereKey($message->id)->exists())->toBeTrue();
})->with([
    'system without a sender' => ['system', false, false],
    'system with a sender' => ['system', true, false],
    'thread without a sender' => ['thread', false, false],
    'thread without a sender queued on purpose' => ['thread', false, true],
]);

it('does not steer a message that a new prompt already drained', function () {
    [$thread, , , $task] = messageRewriteBusyThread();
    fakeTurnCollaborators()['commands']->shouldNotReceive('steer');
    $message = PendingSteeringMessage::query()->create(['root_task_id' => $task->rootTask()->id, 'text' => 'Use the staging bucket', 'source' => 'thread', 'mode' => SteeringMode::Steer, 'uuid' => (string) Str::uuid()]);
    $stale = PendingSteeringMessage::query()->findOrFail($message->id);
    $message->delete();

    expect(app(SteeringDelivery::class)->deliver($thread, $stale))->toBeTrue()
        ->and(ThreadTurnMessage::query()->count())->toBe(0);
});

it('answers 503 when start or stop meets a thread lock that does not free up', function (string $method) {
    fakeTurnCollaborators();
    [$thread, $task] = threadWithTask();
    $user = User::factory()->create();
    Thread::retrieved(fn () => throw messageRewriteLockTimeout());

    $call = $method === 'start'
        ? fn () => app(ThreadTurns::class)->start($task, 'Do it', $user, null)
        : fn () => app(ThreadTurns::class)->stop($thread);

    expect($call)->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(503));
})->with(['start', 'stop']);

it('says what to do when a thread lock wait runs out', function () {
    expect(fn () => ShortLockWait::threadTransaction(fn () => throw messageRewriteLockTimeout()))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(503)->and($exception->getMessage())->toContain('Try again'));
});

it('queues a message when the thread lock wait of its delivery runs out', function () {
    [$thread] = messageRewriteBusyThread();
    fakeTurnCollaborators()['commands']->shouldNotReceive('steer');
    $this->mock(SteeringDelivery::class)->shouldReceive('deliver')->andReturnUsing(fn () => ShortLockWait::threadTransaction(fn () => throw messageRewriteLockTimeout()));

    $message = app(ThreadTurns::class)->steer($thread, 'Use the staging bucket', null, null, null, 'thread');

    expect($message->mode)->toBe(SteeringMode::Queue)
        ->and(PendingSteeringMessage::query()->count())->toBe(1);
});
