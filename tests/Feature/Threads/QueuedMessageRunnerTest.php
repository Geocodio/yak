<?php

use App\Contracts\SandboxShell;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\SandboxWake;
use App\Enums\QueuePauseReason;
use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Jobs\AfterTurn\FinishThreadTurnJob;
use App\Jobs\AfterTurn\RetryQueuedMessageStartJob;
use App\Jobs\RetryThreadRestoreJob;
use App\Listeners\DispatchAfterTurnWork;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\NothingToStart;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnTracker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FakePushEndpoint;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

/**
 * A finisher with no work of its own.
 */
class IdleFinishJob extends FinishThreadTurnJob
{
    protected function finishTurn(Repository $repository, AgentRunResult $result, SandboxShell $shell, string $container, RunRecorder $recorder): void {}

    protected function reportFailure(string $message, ?Throwable $cause = null): void {}
}

/**
 * A thread whose turn has just completed, with one message queued during it.
 *
 * @return array{0: Thread, 1: TaskRun, 2: YakTask, 3: PendingSteeringMessage}
 */
function completedTurnWithQueuedMessage(string $text = 'Then update the docs', TurnState $state = TurnState::Completed): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort');
    [$thread, $run] = runningTurnFor();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Running]);
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();
    $message = app(ThreadTurns::class)->steer($thread, $text, null, null, null, 'thread', null, true);
    $run->forceFill(['turn_state' => $state, 'finished_at' => now()])->save();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();

    return [$thread, $run->refresh(), $task, $message];
}

function newRunsOf(Thread $thread, TaskRun $finished): int
{
    return TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $finished->id)->count();
}

/**
 * Queues a request behind the running turn through the call the composer uses, so queuing it starts nothing.
 */
function queueRequest(Thread $thread, string $text, ?User $author = null, ?string $model = null, ?string $effort = null): PendingSteeringMessage
{
    return app(ThreadTurns::class)->steer($thread, $text, $author, $model, null, 'thread', null, true, $effort);
}

/**
 * A completed turn with a request from each of two people waiting behind it, the first queued first.
 *
 * @return array{0: Thread, 1: TaskRun, 2: PendingSteeringMessage, 3: PendingSteeringMessage}
 */
function completedTurnWithTwoQueuedPeople(): array
{
    [$thread, $run, , $placeholder] = completedTurnWithQueuedMessage(state: TurnState::Running);
    $placeholder->delete();
    $first = queueRequest($thread, 'Rename the helper', User::factory()->create(['name' => 'Jonas Lund']), 'opus', 'high');
    $second = queueRequest($thread, 'Update the readme', User::factory()->create(['name' => 'Sam Example']));
    completeTurn($run);

    return [$thread, $run->refresh(), $first->refresh(), $second->refresh()];
}

/**
 * Ends a started turn the way a finished one looks.
 */
function completeTurn(TaskRun $run): void
{
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    $run->thread->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();
}

it('starts one turn for a queued message when the turn completes', function () {
    [$thread, $run, , $message] = completedTurnWithQueuedMessage();

    $started = app(QueuedMessageRunner::class)->afterTurn($run);

    expect($started)->not->toBeNull()
        ->and($started->prompt)->toBe("[Yak: request from someone without a Yak account]\n\nThen update the docs")
        ->and($started->kind)->toBe(TaskRunKind::FollowUp)
        ->and(newRunsOf($thread, $run))->toBe(1)
        ->and(PendingSteeringMessage::query()->whereKey($message->id)->exists())->toBeFalse();
});

it('starts nothing the second time', function () {
    [$thread, $run] = completedTurnWithQueuedMessage();

    expect(app(QueuedMessageRunner::class)->afterTurn($run))->not->toBeNull()
        ->and(app(QueuedMessageRunner::class)->afterTurn($run))->toBeNull()
        ->and(newRunsOf($thread, $run))->toBe(1);
});

it('starts nothing without queued thread messages', function () {
    [$thread, $run, , $message] = completedTurnWithQueuedMessage();
    $message->delete();

    expect(app(QueuedMessageRunner::class)->afterTurn($run))->toBeNull()
        ->and(newRunsOf($thread, $run))->toBe(0);
});

it('starts nothing for a message that is already delivered', function () {
    [$thread, $run, , $message] = completedTurnWithQueuedMessage();
    ThreadTurnMessage::query()->create([
        'task_run_id' => $run->id,
        'uuid' => $message->uuid,
        'kind' => TurnMessageKind::Steer,
        'state' => TurnMessageState::Started,
        'pending_steering_message_id' => $message->id,
    ]);

    expect(app(QueuedMessageRunner::class)->afterTurn($run))->toBeNull()
        ->and(newRunsOf($thread, $run))->toBe(0)
        ->and(PendingSteeringMessage::query()->whereKey($message->id)->exists())->toBeTrue();
});

it('starts nothing after a failed or interrupted turn', function (TurnState $state) {
    [$thread, $run, , $message] = completedTurnWithQueuedMessage(state: $state);

    expect(app(QueuedMessageRunner::class)->afterTurn($run))->toBeNull()
        ->and(newRunsOf($thread, $run))->toBe(0)
        ->and(PendingSteeringMessage::query()->whereKey($message->id)->exists())->toBeTrue();
})->with([TurnState::Failed, TurnState::Interrupted]);

it('starts nothing on a closed, blocked or device-owned thread, or while the head task waits for answers', function (string $case) {
    [$thread, $run, $task, $message] = completedTurnWithQueuedMessage();

    match ($case) {
        'closed' => $thread->forceFill(['status' => ThreadStatus::Closed])->save(),
        'blocked' => $thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()])->save(),
        'device' => $thread->forceFill(['owner_side' => ThreadOwnerSide::Device])->save(),
        'clarification' => $task->forceFill(['status' => TaskStatus::AwaitingClarification])->save(),
    };

    expect(app(QueuedMessageRunner::class)->afterTurn($run))->toBeNull()
        ->and(newRunsOf($thread, $run))->toBe(0)
        ->and(PendingSteeringMessage::query()->whereKey($message->id)->exists())->toBeTrue();
})->with(['closed', 'blocked', 'device', 'clarification']);

it('starts nothing while another turn runs', function () {
    [$thread, $run, , $message] = completedTurnWithQueuedMessage();
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'claude_account_id' => $run->claude_account_id]);

    expect(app(QueuedMessageRunner::class)->afterTurn($run))->toBeNull()
        ->and(PendingSteeringMessage::query()->whereKey($message->id)->exists())->toBeTrue();
});

it('starts nothing when the lock is held', function () {
    Queue::fake();
    [$thread, $run, , $message] = completedTurnWithQueuedMessage();
    $lock = Cache::lock("thread-queued-start:{$thread->id}", 30);
    $lock->get();

    try {
        $started = app(QueuedMessageRunner::class)->afterTurn($run);
    } finally {
        $lock->release();
    }

    expect($started)->toBeNull()
        ->and(newRunsOf($thread, $run))->toBe(0)
        ->and(PendingSteeringMessage::query()->whereKey($message->id)->exists())->toBeTrue();
});

it('retries later when the lock stays held', function () {
    Queue::fake();
    [$thread, $run] = completedTurnWithQueuedMessage();
    $lock = Cache::lock("thread-queued-start:{$thread->id}", 30);
    $lock->get();

    try {
        app(QueuedMessageRunner::class)->afterTurn($run);
    } finally {
        $lock->release();
    }

    Queue::assertPushed(RetryQueuedMessageStartJob::class, fn ($job) => $job->taskRunId === $run->id && $job->attempt === 2 && $job->delay !== null);
});

it('retries later when the start meets a thread lock timeout and gives up after the last attempt', function () {
    Queue::fake();
    [, $run] = completedTurnWithQueuedMessage();
    $turns = Mockery::mock(ThreadTurns::class);
    $turns->shouldReceive('startRequest')->andThrow(new HttpException(503, 'busy'));
    $runner = new QueuedMessageRunner($turns);

    $runner->afterTurn($run);
    Queue::assertPushed(RetryQueuedMessageStartJob::class, 1);

    $runner->afterTurn($run, 6);
    Queue::assertPushed(RetryQueuedMessageStartJob::class, 1);
});

it('starts the queued turn from the retry job', function () {
    [$thread, $run] = completedTurnWithQueuedMessage();

    (new RetryQueuedMessageStartJob($run->id, 2))->handle(app(QueuedMessageRunner::class));

    expect(newRunsOf($thread, $run))->toBe(1);
});

it('starts the queued turn from the after-turn job', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    fakeAfterTurnCollaborators();
    [$task, $run, $thread] = endedTurn();
    $account = ClaudeAccount::factory()->create();
    $thread->forceFill(['claude_account_id' => $account->id, 'model' => 'sonnet'])->save();
    app(ThreadTurns::class)->steer($thread, 'Then update the docs', null, null, null, 'thread', null, true);

    runFinisher($run, IdleFinishJob::class);

    $new = TaskRun::query()->where('thread_id', $thread->id)->where('id', '>', $run->id)->get();
    expect($new)->toHaveCount(1)
        ->and($new->first()->prompt)->toContain('Then update the docs');
});

it('keeps the sandbox awake between two requests and pauses it when nothing waits', function (bool $requestWaits) {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    $sandboxes = fakeAfterTurnCollaborators();
    $sandboxes['sandbox']->shouldReceive('pauseIfIdle')->times($requestWaits ? 0 : 1);
    [$task, $run, $thread] = endedTurn(state: TurnState::Running);
    $thread->forceFill(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet'])->save();

    if ($requestWaits) {
        queueRequest($thread, 'Then update the docs', User::factory()->create());
    }

    completeTurn($run);
    runFinisher($run, IdleFinishJob::class);

    expect(newRunsOf($thread, $run))->toBe($requestWaits ? 1 : 0);
})->with(['a request waits' => true, 'nothing waits' => false]);

it('starts nothing while the after-turn job waits for the sandbox', function () {
    fakeAfterTurnCollaborators(new SandboxWake(false, false, false));
    [$task, $run, $thread] = endedTurn();
    $account = ClaudeAccount::factory()->create();
    $thread->forceFill(['claude_account_id' => $account->id, 'model' => 'sonnet'])->save();
    app(ThreadTurns::class)->steer($thread, 'Then update the docs', null, null, null, 'thread', null, true);

    runFinisher($run, IdleFinishJob::class);

    expect(newRunsOf($thread, $run))->toBe(0)
        ->and(PendingSteeringMessage::query()->count())->toBe(1);
});

it('starts the queued turn for a run without a finisher', function () {
    Queue::fake();
    [$thread, $run, $task] = completedTurnWithQueuedMessage();
    $run->forceFill(['kind' => TaskRunKind::Review])->save();

    (new DispatchAfterTurnWork)->handle(new TurnCompleted($run->refresh()));
    (new DispatchAfterTurnWork)->handle(new TurnCompleted($run->refresh()));

    expect(newRunsOf($thread, $run))->toBe(1);
});

it('lets the person who queued the message drive the turn it starts', function () {
    [$thread, $run, , $message] = completedTurnWithQueuedMessage();
    $author = User::factory()->create();
    $message->forceFill(['author_user_id' => $author->id])->save();

    $started = app(QueuedMessageRunner::class)->afterTurn($run);

    expect($started->driver_user_id)->toBe($author->id);
});

it('leaves two queued requests queued when a direct message starts a turn on the idle thread', function () {
    [$thread, , $first, $second] = completedTurnWithTwoQueuedPeople();
    $sender = User::factory()->create(['name' => 'Priya Nair']);

    $started = app(ThreadTurns::class)->start($thread->headTask(), 'Try again', $sender, null, shownText: 'Try again');

    expect($started->prompt)->toContain('Try again')->not->toContain($first->text)->not->toContain($second->text)
        ->and($started->driver_user_id)->toBe($sender->id)
        ->and(PendingSteeringMessage::query()->whereKey([$first->id, $second->id])->count())->toBe(2);
});

it("still hands a direct message Yak's own notes", function () {
    [$thread, , $first] = completedTurnWithTwoQueuedPeople();
    $note = app(ThreadTurns::class)->steer($thread, 'The build is red', null, null, null, 'ci', null, true);

    $started = app(ThreadTurns::class)->start($thread->headTask(), 'Try again', User::factory()->create(), null);

    expect($started->prompt)->toContain('- The build is red')->toContain('Try again')->not->toContain($first->text)
        ->and(PendingSteeringMessage::query()->whereKey($note->id)->exists())->toBeFalse()
        ->and(PendingSteeringMessage::query()->whereKey($first->id)->exists())->toBeTrue();
});

it('startRequest drives the turn from the request it takes', function () {
    [$thread, , $first, $second] = completedTurnWithTwoQueuedPeople();

    $started = app(ThreadTurns::class)->startRequest($thread->headTask(), $second->id);

    $prompt = ThreadTurnMessage::query()->where('task_run_id', $started->id)->where('kind', TurnMessageKind::Prompt)->sole();
    expect($started->driver_user_id)->toBe($second->author_user_id)
        ->and($started->prompt)->toBe("[Yak: request from Sam Example]\n\nUpdate the readme")
        ->and($prompt->author_user_id)->toBe($second->author_user_id)
        ->and($prompt->author_name)->toBe('Sam Example')
        ->and($prompt->text)->toBe('')
        ->and(PendingSteeringMessage::query()->whereKey($first->id)->exists())->toBeTrue()
        ->and(PendingSteeringMessage::query()->whereKey($second->id)->exists())->toBeFalse();
});

it("startRequest takes the request's model and effort", function () {
    [$thread, , $first] = completedTurnWithTwoQueuedPeople();

    $started = app(ThreadTurns::class)->startRequest($thread->headTask(), $first->id);

    expect($started->model)->toBe('opus')
        ->and($started->effort)->toBe('high');
});

it('startRequest throws when the request was withdrawn', function () {
    [$thread, , $first] = completedTurnWithTwoQueuedPeople();
    $first->withdraw();
    $before = TaskRun::query()->where('thread_id', $thread->id)->count();

    expect(fn () => app(ThreadTurns::class)->startRequest($thread->headTask(), $first->id))->toThrow(NothingToStart::class)
        ->and(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe($before);
});

it('startRequest throws ThreadBusy while a turn runs and leaves the request queued', function () {
    [$thread, , $first, $second] = completedTurnWithTwoQueuedPeople();
    app(ThreadTurns::class)->startRequest($thread->headTask(), $first->id);

    expect(fn () => app(ThreadTurns::class)->startRequest($thread->headTask(), $second->id))->toThrow(ThreadBusy::class)
        ->and(PendingSteeringMessage::query()->whereKey($second->id)->exists())->toBeTrue();
});

it('starts one turn per queued person, oldest first', function () {
    [$thread, $run, $first, $second] = completedTurnWithTwoQueuedPeople();

    $next = app(QueuedMessageRunner::class)->afterTurn($run);

    expect($next->prompt)->toContain($first->text)->not->toContain($second->text)
        ->and($next->driver_user_id)->toBe($first->author_user_id)
        ->and(PendingSteeringMessage::query()->whereKey($second->id)->exists())->toBeTrue();
});

it("starts the second person's turn when the first one completes", function () {
    [$thread, $run, $first, $second] = completedTurnWithTwoQueuedPeople();
    $next = app(QueuedMessageRunner::class)->afterTurn($run);
    completeTurn($next);

    $last = app(QueuedMessageRunner::class)->afterTurn($next->refresh());

    expect($last->prompt)->toContain($second->text)->not->toContain($first->text)
        ->and($last->driver_user_id)->toBe($second->author_user_id)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('drives the turn from the queued request, not an older steered message', function () {
    [$thread, $run, , $steered] = completedTurnWithQueuedMessage('Steered note', TurnState::Running);
    $steered->forceFill(['mode' => SteeringMode::Steer, 'author_user_id' => User::factory()->create()->id, 'model' => 'opus'])->save();
    $author = User::factory()->create();
    $request = app(ThreadTurns::class)->steer($thread, 'The real request', $author, 'sonnet', null, 'thread', null, true);
    completeTurn($run);

    $next = app(QueuedMessageRunner::class)->afterTurn($run);

    expect($next->driver_user_id)->toBe($author->id)
        ->and($next->model)->toBe('sonnet')
        ->and($next->prompt)->toContain($request->text)->not->toContain('Steered note');
});

it('drives the turn from the request it takes when the first queued request is withdrawn before the start', function () {
    [$thread, $run, $first, $second] = completedTurnWithTwoQueuedPeople();
    $first->withdraw();

    $started = app(QueuedMessageRunner::class)->afterTurn($run);

    expect($started->prompt)->toContain($second->text)->not->toContain($first->text)
        ->and($started->driver_user_id)->toBe($second->author_user_id);
});

it('starts nothing when the only queued request was withdrawn before the start', function () {
    [$thread, $run, $first, $second] = completedTurnWithTwoQueuedPeople();
    $first->withdraw();
    $second->withdraw();

    expect(app(QueuedMessageRunner::class)->afterTurn($run))->toBeNull()
        ->and(newRunsOf($thread, $run))->toBe(0);
});

it('starts nothing for a repeated afterTurn of an older run', function () {
    [$thread, $run, , $second] = completedTurnWithTwoQueuedPeople();
    $next = app(QueuedMessageRunner::class)->afterTurn($run);
    $next->forceFill(['turn_state' => TurnState::Interrupted, 'finished_at' => now()])->save();
    $thread->refresh()->forceFill(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null])->save();

    $again = app(QueuedMessageRunner::class)->afterTurn($run->refresh());

    expect($again)->toBeNull()
        ->and(newRunsOf($thread, $run))->toBe(1)
        ->and(PendingSteeringMessage::query()->whereKey($second->id)->exists())->toBeTrue();
});

it('starts the request once from the retry job after the lock was held', function () {
    Queue::fake();
    [$thread, $run, , $second] = completedTurnWithTwoQueuedPeople();
    $lock = Cache::lock("thread-queued-start:{$thread->id}", 30);
    expect($lock->get())->toBeTrue();
    $runner = new QueuedMessageRunner(app(ThreadTurns::class));

    try {
        $runner->startNext($thread);
    } finally {
        $lock->release();
    }

    Queue::assertPushed(RetryQueuedMessageStartJob::class, fn ($job) => $job->threadId === $thread->id && $job->attempt === 2);

    (new RetryQueuedMessageStartJob($run->id, 2, false, $thread->id))->handle(app(QueuedMessageRunner::class));
    (new RetryQueuedMessageStartJob($run->id, 2, false, $thread->id))->handle(app(QueuedMessageRunner::class));

    expect(newRunsOf($thread, $run))->toBe(1)
        ->and(PendingSteeringMessage::query()->whereKey($second->id)->exists())->toBeTrue();
});

it('starts nothing for a thread that is paused or blocked unless the person asks for it', function () {
    [$thread, , $first] = completedTurnWithTwoQueuedPeople();
    $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save();

    expect(app(QueuedMessageRunner::class)->startNext($thread->refresh()))->toBeNull();

    $thread->forceFill(['queue_paused_reason' => null, 'blocked_reason' => ThreadBlockReason::UsageLimit])->save();

    expect(app(QueuedMessageRunner::class)->startNext($thread->refresh(), ignoresPause: true))->toBeNull();

    $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped, 'blocked_reason' => null])->save();

    expect(app(QueuedMessageRunner::class)->startNext($thread->refresh(), ignoresPause: true, requestId: $first->id)?->prompt)->toContain($first->text);
});

it('starts nothing while the head is a follow-up task that has not started its own turn', function () {
    [$thread, $run, $head] = completedTurnWithQueuedMessage();
    YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $head->id, 'status' => TaskStatus::Running]);

    expect(app(QueuedMessageRunner::class)->afterTurn($run))->toBeNull()
        ->and(newRunsOf($thread, $run))->toBe(0);
});

it('a queued start on a paused sandbox waits for the wake and sends the request exactly once', function () {
    $fakes = fakeTurnCollaborators(wake: new SandboxWake(false, false, false));
    $sent = [];
    $fakes['commands']->shouldReceive('startRunner', 'setModel', 'setEffort');
    $fakes['commands']->shouldReceive('turn')->andReturnUsing(function ($thread, $uuid, $text) use (&$sent): void {
        $sent[] = $text;
    });
    [$thread, $run] = runningTurnFor();
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Running]);
    $thread->forceFill(['runner_state' => RunnerState::Idle])->save();
    $request = queueRequest($thread, 'Rename the helper', User::factory()->create(['name' => 'Jonas Lund']));
    completeTurn($run);

    $started = app(QueuedMessageRunner::class)->afterTurn($run->refresh());

    expect($started->turn_state)->toBe(TurnState::WaitingForSandbox)
        ->and($sent)->toBe([])
        ->and(PendingSteeringMessage::query()->whereKey($request->id)->exists())->toBeFalse();

    $fakes['sandbox']->shouldReceive('ensureAwake')->andReturn(SandboxWake::ready());
    app(ThreadTurns::class)->resumeWaiting();
    app(ThreadTurns::class)->resumeWaiting();

    expect($sent)->toBe(["[Yak: request from Jonas Lund]\n\nRename the helper"])
        ->and($started->refresh()->turn_state)->toBe(TurnState::Running)
        ->and(newRunsOf($thread, $run))->toBe(1);
});

it("runs three people's queued requests in order through tick, listener and finisher", function () {
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort');
    [$thread, $first] = runningTurnFor(['kind' => TaskRunKind::Review]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Running]);
    $first->forceFill(['yak_task_id' => $task->id])->save();
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();
    $people = User::factory()->count(3)->create();
    $texts = ['Rename the helper', 'Update the readme', 'Fix the footer'];

    foreach ($people as $index => $person) {
        queueRequest($thread, $texts[$index], $person);
    }

    $settle = function (TaskRun $run): void {
        $tracker = new TurnTracker(30);
        $tracker->apply(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'session_id' => 's1'], CarbonImmutable::now()->subSeconds(60));
        $run->forceFill(['tracker_state' => json_encode($tracker->state())])->save();
        app(ThreadDriver::class)->tick();
    };

    $settle($first);
    $second = ThreadTurns::activeTurn($thread->refresh());
    expect($second->driver_user_id)->toBe($people[0]->id)
        ->and($second->prompt)->toContain($texts[0])->not->toContain($texts[1])->not->toContain($texts[2]);

    $settle($second);
    runFinisher($second->refresh(), IdleFinishJob::class);
    $third = ThreadTurns::activeTurn($thread->refresh());
    expect($third->driver_user_id)->toBe($people[1]->id)
        ->and($third->prompt)->toContain($texts[1])->not->toContain($texts[0])->not->toContain($texts[2]);

    $settle($third);
    runFinisher($third->refresh(), IdleFinishJob::class);
    $fourth = ThreadTurns::activeTurn($thread->refresh());

    expect($fourth->driver_user_id)->toBe($people[2]->id)
        ->and($fourth->prompt)->toContain($texts[2])->not->toContain($texts[1])
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('records the handover with how long the request waited', function () {
    [$thread, $run, $first] = completedTurnWithTwoQueuedPeople();
    $this->travel(3)->minutes();

    app(QueuedMessageRunner::class)->afterTurn($run);

    $event = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->where('payload->kind', 'queue.started')->sole();

    expect($event->payload['actor']['name'])->toBe('Jonas Lund')
        ->and($event->payload['forPerson'])->toBeNull()
        ->and($event->payload['text'])->toBeNull()
        ->and($event->payload['waitedSeconds'])->toBeGreaterThanOrEqual(180)->toBeLessThan(200);
});

it('records why the queue resumed on the handover line', function () {
    [$thread] = completedTurnWithTwoQueuedPeople();

    app(QueuedMessageRunner::class)->startNext($thread->refresh(), resumedBecause: 'resumed after the usage limit reset');

    $event = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->where('payload->kind', 'queue.started')->sole();

    expect($event->payload['text'])->toBe('resumed after the usage limit reset');
});

it('pushes to the requester when their waiting request starts', function () {
    $push = FakePushEndpoint::install();
    [$thread, $run, $first] = completedTurnWithTwoQueuedPeople();
    $device = $push->subscription(User::query()->findOrFail($first->author_user_id));
    $push->subscription(User::query()->findOrFail(PendingSteeringMessage::query()->whereKeyNot($first->id)->value('author_user_id')));
    $push->respondWith();

    app(QueuedMessageRunner::class)->afterTurn($run);

    $push->assertSentTo($device->endpoint);
    expect($push->requests())->toHaveCount(1)
        ->and((string) $push->requests()[0]->getBody())->not->toBe('');
});

it('sends no push and records no handover in a thread with one person', function () {
    $push = FakePushEndpoint::install();
    [$thread, $run, , $message] = completedTurnWithQueuedMessage(state: TurnState::Running);
    $message->delete();
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    queueRequest($thread, 'Rename the helper', $jonas);
    $push->subscription($jonas);
    completeTurn($run);

    $started = app(QueuedMessageRunner::class)->afterTurn($run);

    expect($started)->not->toBeNull()
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->count())->toBe(0);
    $push->assertNothingSent();
});

/**
 * The thread a block lifted from, with two people's requests waiting behind a finished turn.
 *
 * @return array{0: Thread, 1: TaskRun}
 */
function blockedThreadWithWaitingRequests(ThreadBlockReason $reason, ?QueuePauseReason $pause = null): array
{
    [$thread, $run] = completedTurnWithTwoQueuedPeople();
    $thread->forceFill(['blocked_reason' => $reason, 'blocked_at' => now(), 'queue_paused_reason' => $pause, 'queue_paused_at' => $pause === null ? null : now()])->save();

    return [$thread->refresh(), $run];
}

function liftRepositoryBlock(Thread $thread): void
{
    $repository = Repository::factory()->create(['slug' => $thread->repo, 'setup_status' => 'running', 'sandbox_snapshot' => null]);
    $repository->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl/ready']);
}

function liftSandboxSlotBlock(Thread $thread): void
{
    config(['yak.threads.awake_cap' => 3, 'yak.threads.person_awake_cap' => 3]);
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Stopped, 'sandbox_container' => null, 'last_activity_at' => now()])->save();
    test()->artisan('yak:thread-sandboxes')->assertSuccessful();
}

function liftRestoreBlock(Thread $thread): void
{
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('restoreIfNeeded')->andReturnUsing(function (Thread $restored): SandboxWake {
        Thread::query()->whereKey($restored->id)->update(['blocked_reason' => null, 'blocked_at' => null]);

        return SandboxWake::ready();
    });
    (new RetryThreadRestoreJob($thread))->handle($sandbox);
}

it('starts the next waiting request when a block is lifted, and says why', function (ThreadBlockReason $reason, Closure $lift, string $because) {
    [$thread, $run] = blockedThreadWithWaitingRequests($reason);

    $lift($thread);

    $event = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->where('payload->kind', 'queue.started')->sole();

    expect(newRunsOf($thread, $run))->toBe(1)
        ->and(TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first()->prompt)->toContain('Rename the helper')
        ->and($thread->refresh()->blocked_reason)->toBeNull()
        ->and($event->payload['text'])->toBe($because);
})->with([
    'repository' => [ThreadBlockReason::WaitingForRepository, liftRepositoryBlock(...), 'resumed after the repository was ready'],
    'sandbox slot' => [ThreadBlockReason::WaitingForSandbox, liftSandboxSlotBlock(...), 'resumed after a sandbox slot freed'],
    'restore finished' => [ThreadBlockReason::WaitingForSandbox, liftRestoreBlock(...), 'resumed after the sandbox was ready'],
    'restore failed, then fixed' => [ThreadBlockReason::RestoreFailed, liftRestoreBlock(...), 'resumed after the sandbox was ready'],
]);

it('keeps waiting for Resume when a person stopped the queue or a turn failed, even if the block lifts', function (ThreadBlockReason $reason, Closure $lift, QueuePauseReason $pause) {
    [$thread, $run] = blockedThreadWithWaitingRequests($reason, $pause);

    $lift($thread);

    expect(newRunsOf($thread, $run))->toBe(0)
        ->and($thread->refresh()->queue_paused_reason)->toBe($pause);
})->with([
    'repository, stopped' => [ThreadBlockReason::WaitingForRepository, liftRepositoryBlock(...), QueuePauseReason::Stopped],
    'sandbox slot, stopped' => [ThreadBlockReason::WaitingForSandbox, liftSandboxSlotBlock(...), QueuePauseReason::Stopped],
    'restore, failed' => [ThreadBlockReason::RestoreFailed, liftRestoreBlock(...), QueuePauseReason::Failed],
]);
