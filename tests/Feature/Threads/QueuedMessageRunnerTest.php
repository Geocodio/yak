<?php

use App\Contracts\SandboxShell;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\SandboxWake;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Jobs\AfterTurn\FinishThreadTurnJob;
use App\Jobs\AfterTurn\RetryQueuedMessageStartJob;
use App\Listeners\DispatchAfterTurnWork;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\NothingToStart;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
