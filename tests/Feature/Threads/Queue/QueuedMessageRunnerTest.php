<?php

use App\Contracts\SandboxShell;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\SandboxWake;
use App\Enums\QueuePauseReason;
use App\Enums\SteeringMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Jobs\AfterTurn\FinishThreadTurnJob;
use App\Jobs\AfterTurn\RetryQueuedMessageStartJob;
use App\Listeners\DispatchAfterTurnWork;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\NothingToStart;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnTracker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FakePushEndpoint;

require_once __DIR__ . '/QueueRewriteHelpers.php';
require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

/**
 * A finisher with no work of its own.
 */
class QueueRewriteFinishJob extends FinishThreadTurnJob
{
    protected function finishTurn(Repository $repository, AgentRunResult $result, SandboxShell $shell, string $container, RunRecorder $recorder): void {}

    protected function reportFailure(string $message, ?Throwable $cause = null): void {}
}

/**
 * A turn that just ended, with a request from Jonas and one from Sam waiting behind it.
 */
function queueRewriteAfterTurn(TurnState $state = TurnState::Completed, bool $shared = true): array
{
    $sent = [];
    $fakes = queueRewriteFakes($sent);
    [$thread, $run, $task] = queueRewriteThread(shared: $shared);
    [$jonas, $sam] = [queueRewritePerson('Jonas Lund'), queueRewritePerson('Sam Example')];
    $first = queueRewriteMessage($task, 'Rename the helper', $jonas);
    $second = queueRewriteMessage($task, 'Update the readme', $sam);
    $run = queueRewriteEnd($run, $state);

    return compact('thread', 'run', 'task', 'jonas', 'sam', 'first', 'second', 'fakes');
}

function queueRewriteRunner(): QueuedMessageRunner
{
    return app(QueuedMessageRunner::class);
}

it('runs the waiting requests oldest first, one turn each, for the person who wrote it', function () {
    ['thread' => $thread, 'run' => $run, 'jonas' => $jonas, 'sam' => $sam, 'first' => $first, 'second' => $second] = queueRewriteAfterTurn();
    $first->forceFill(['model' => 'opus', 'effort' => 'high'])->save();

    $next = queueRewriteRunner()->afterTurn($run);
    $row = ThreadTurnMessage::query()->where('task_run_id', $next->id)->where('kind', TurnMessageKind::Prompt)->sole();

    expect($next->prompt)->toBe("[Yak: request from Jonas Lund]\n\nRename the helper")
        ->and($next->kind)->toBe(TaskRunKind::FollowUp)
        ->and($next->driver_user_id)->toBe($jonas->id)
        ->and($next->model)->toBe('opus')
        ->and($next->effort)->toBe('high')
        ->and($row->author_user_id)->toBe($jonas->id)
        ->and($row->author_name)->toBe('Jonas Lund')
        ->and($row->text)->toBe('')
        ->and(queueRewriteWaiting($thread))->toBe([$second->id]);

    // The same turn reported twice starts nothing more, also while the new turn runs.
    expect(queueRewriteRunner()->afterTurn($run))->toBeNull();

    $last = queueRewriteRunner()->afterTurn(queueRewriteEnd($next));

    expect($last->prompt)->toBe("[Yak: request from Sam Example]\n\nUpdate the readme")
        ->and($last->driver_user_id)->toBe($sam->id)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('starts nothing when an older turn is reported again after the newer one was interrupted', function () {
    ['thread' => $thread, 'run' => $run, 'second' => $second] = queueRewriteAfterTurn();
    queueRewriteEnd(queueRewriteRunner()->afterTurn($run), TurnState::Interrupted);

    expect(queueRewriteRunner()->afterTurn($run->refresh()))->toBeNull()
        ->and(queueRewriteRunsAfter($run))->toHaveCount(1)
        ->and(queueRewriteWaiting($thread))->toBe([$second->id]);
});

it('follows the order a person gave the queue', function () {
    ['run' => $run, 'first' => $first, 'second' => $second, 'sam' => $sam] = queueRewriteAfterTurn();
    $second->forceFill(['position' => 1])->save();
    $first->forceFill(['position' => 2])->save();

    expect(queueRewriteRunner()->afterTurn($run)->driver_user_id)->toBe($sam->id);
});

it('names a sender without an account as such', function () {
    ['run' => $run, 'first' => $first] = queueRewriteAfterTurn();
    $first->forceFill(['author_user_id' => null, 'author_name' => null])->save();

    $next = queueRewriteRunner()->afterTurn($run);

    expect($next->prompt)->toBe("[Yak: request from someone without a Yak account]\n\nRename the helper")
        ->and($next->driver_user_id)->toBeNull();
});

it('takes the next request when the first one was withdrawn before the start', function () {
    ['run' => $run, 'first' => $first, 'sam' => $sam] = queueRewriteAfterTurn();
    $first->withdraw();

    $next = queueRewriteRunner()->afterTurn($run);

    expect($next->driver_user_id)->toBe($sam->id)
        ->and($next->prompt)->toBe("[Yak: request from Sam Example]\n\nUpdate the readme");
});

it('starts nothing when every waiting request was withdrawn', function () {
    ['run' => $run, 'first' => $first, 'second' => $second] = queueRewriteAfterTurn();
    $first->withdraw();
    $second->withdraw();

    expect(queueRewriteRunner()->afterTurn($run))->toBeNull()
        ->and(queueRewriteRunsAfter($run))->toBe([]);
});

it('never drives a turn from a message that was steered and not queued', function () {
    ['run' => $run, 'first' => $first, 'sam' => $sam] = queueRewriteAfterTurn();
    $first->forceFill(['mode' => SteeringMode::Steer, 'model' => 'opus'])->save();

    $next = queueRewriteRunner()->afterTurn($run);

    expect($next->driver_user_id)->toBe($sam->id)
        ->and($next->model)->toBe('sonnet')
        ->and($next->prompt)->not->toContain('Rename the helper');
});

it('starts nothing and keeps the requests when the thread is not free', function (Closure $block) {
    ['thread' => $thread, 'task' => $task, 'first' => $first, 'second' => $second] = queueRewriteAfterTurn();
    $block($thread, $task);
    $runs = TaskRun::query()->where('thread_id', $thread->id)->count();

    expect(queueRewriteRunner()->startNext($thread->refresh()))->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe($runs)
        ->and(PendingSteeringMessage::query()->whereKey([$first->id, $second->id])->count())->toBe(2);
})->with([
    'closed' => [fn (Thread $thread) => $thread->forceFill(['status' => ThreadStatus::Closed])->save()],
    'blocked' => [fn (Thread $thread) => $thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()])->save()],
    'owned by a device' => [fn (Thread $thread) => $thread->forceFill(['owner_side' => ThreadOwnerSide::Device])->save()],
    'paused' => [fn (Thread $thread) => $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save()],
    'waits for answers' => [fn (Thread $thread, YakTask $task) => $task->forceFill(['status' => TaskStatus::AwaitingClarification])->save()],
    'a follow-up has not started its turn' => [fn (Thread $thread, YakTask $task) => YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $task->id, 'status' => TaskStatus::Running])],
    'another turn runs' => [fn (Thread $thread, YakTask $task) => TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running])],
    'a step is held' => [fn (Thread $thread) => StepHold::factory()->create(['thread_id' => $thread->id])],
]);

it('starts nothing after a failed or interrupted turn', function (TurnState $state) {
    ['thread' => $thread, 'run' => $run, 'first' => $first, 'second' => $second] = queueRewriteAfterTurn($state);

    expect(queueRewriteRunner()->afterTurn($run))->toBeNull()
        ->and(queueRewriteWaiting($thread))->toBe([$first->id, $second->id]);
})->with([TurnState::Failed, TurnState::Interrupted]);

it('starts a paused queue only when a person asks, and never a blocked one', function () {
    ['thread' => $thread, 'second' => $second] = queueRewriteAfterTurn();
    $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped, 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()])->save();

    expect(queueRewriteRunner()->startNext($thread->refresh(), ignoresPause: true))->toBeNull();

    $thread->forceFill(['blocked_reason' => null])->save();

    expect(queueRewriteRunner()->startNext($thread->refresh()))->toBeNull()
        ->and(queueRewriteRunner()->startNext($thread->refresh(), ignoresPause: true, requestId: $second->id)?->prompt)->toContain('Update the readme');
});

it('refuses to start a request that was withdrawn, or a second one while a turn runs', function () {
    ['thread' => $thread, 'task' => $task, 'first' => $first, 'second' => $second] = queueRewriteAfterTurn();
    $turns = app(ThreadTurns::class);
    $first->withdraw();

    expect(fn () => $turns->startRequest($task, $first->id))->toThrow(NothingToStart::class);

    $turns->startRequest($task, $second->id);
    $third = queueRewriteMessage($task, 'Fix the footer');

    expect(fn () => $turns->startRequest($task, $third->id))->toThrow(ThreadBusy::class)
        ->and(queueRewriteWaiting($thread))->toBe([$third->id]);
});

it('leaves the waiting requests queued when a direct message starts a turn, and hands it Yak\'s own notes', function () {
    ['thread' => $thread, 'task' => $task, 'first' => $first, 'second' => $second] = queueRewriteAfterTurn();
    $note = queueRewriteMessage($task, 'The build is red', source: 'ci');
    $priya = queueRewritePerson('Priya Nair');

    $started = app(ThreadTurns::class)->start($task, 'Try again', $priya, null, shownText: 'Try again');

    expect($started->driver_user_id)->toBe($priya->id)
        ->and($started->prompt)->toContain('- The build is red')
        ->and($started->prompt)->toContain('Try again')
        ->and($started->prompt)->not->toContain('Rename the helper')
        ->and($note->fresh())->toBeNull()
        ->and(queueRewriteWaiting($thread))->toBe([$first->id, $second->id]);
});

it('retries a start that meets a held lock later, a little later each time, and gives up after six', function () {
    Queue::fake();
    Exceptions::fake();
    ['thread' => $thread, 'run' => $run, 'first' => $first] = queueRewriteAfterTurn();
    Cache::lock("thread-queued-start:{$thread->id}", 600)->get();

    expect(queueRewriteRunner()->afterTurn($run))->toBeNull();
    queueRewriteRunner()->afterTurn($run, 5);
    queueRewriteRunner()->afterTurn($run, 6);
    queueRewriteRunner()->startNext($thread, ignoresPause: true, requestId: $first->id);
    queueRewriteRunner()->startNext($thread, attempt: 6);

    $jobs = Queue::pushed(RetryQueuedMessageStartJob::class)->values();

    expect($jobs)->toHaveCount(3)
        ->and([$jobs[0]->taskRunId, $jobs[0]->attempt, $jobs[0]->threadId])->toBe([$run->id, 2, null])
        ->and($jobs[1]->attempt)->toBe(6)
        ->and([$jobs[2]->threadId, $jobs[2]->attempt, $jobs[2]->startAfterAnyTurn, $jobs[2]->requestId])->toBe([$thread->id, 2, true, $first->id])
        ->and(queueRewriteRunsAfter($run))->toBe([]);
    Exceptions::assertReported(fn (RuntimeException $gaveUp): bool => $gaveUp->getMessage() === "Queued messages of thread {$thread->id} still could not start after 6 attempts.");
});

it('delays a retry by ten seconds for each attempt made', function (int $attempt, int $seconds) {
    Queue::fake();
    ['thread' => $thread, 'run' => $run] = queueRewriteAfterTurn();
    Cache::lock("thread-queued-start:{$thread->id}", 600)->get();
    queueRewriteRunner()->afterTurn($run, $attempt);

    Queue::assertPushed(RetryQueuedMessageStartJob::class, fn (RetryQueuedMessageStartJob $job): bool => (int) round(now()->diffInSeconds($job->delay)) === $seconds);
})->with([[1, 10], [5, 50]]);

it('retries a start that meets a busy thread lock, and only reports any other failure', function (Throwable $failure, int $retries) {
    Queue::fake();
    Exceptions::fake();
    ['run' => $run] = queueRewriteAfterTurn();
    $turns = Mockery::mock(ThreadTurns::class);
    $turns->shouldReceive('startRequest')->andThrow($failure);

    expect((new QueuedMessageRunner($turns))->afterTurn($run))->toBeNull();

    Queue::assertPushed(RetryQueuedMessageStartJob::class, $retries);
})->with([
    'busy' => [new HttpException(503, 'busy'), 1],
    'broken' => [new RuntimeException('broken'), 0],
]);

it('checks again inside the lock that the reported turn is still the latest', function () {
    ['thread' => $thread, 'run' => $run, 'task' => $task, 'first' => $first, 'second' => $second] = queueRewriteAfterTurn();
    $lock = Cache::lock("thread-queued-start:{$thread->id}", 600);
    $lock->get();
    $isOvertaken = false;
    // While this start waits for the lock, another one runs a whole turn and lets go.
    Sleep::whenFakingSleep(function () use (&$isOvertaken, $lock, $thread, $task): void {
        if (! $isOvertaken) {
            $isOvertaken = true;
            TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()]);
            $lock->release();
        }
    });

    expect(queueRewriteRunner()->afterTurn($run))->toBeNull()
        ->and($isOvertaken)->toBeTrue()
        ->and(queueRewriteWaiting($thread))->toBe([$first->id, $second->id]);
});

it('starts one request from a retry job that runs twice', function (bool $byThread) {
    ['thread' => $thread, 'run' => $run, 'second' => $second] = queueRewriteAfterTurn();
    $job = new RetryQueuedMessageStartJob($run->id, 2, false, $byThread ? $thread->id : null);

    $job->handle(queueRewriteRunner());
    $job->handle(queueRewriteRunner());

    expect(queueRewriteRunsAfter($run))->toHaveCount(1)
        ->and(queueRewriteWaiting($thread))->toBe([$second->id]);
})->with(['after the turn' => [false], 'for the thread' => [true]]);

it('starts the next request once for a turn that has no finisher', function () {
    Queue::fake();
    ['run' => $run] = queueRewriteAfterTurn();
    $run->forceFill(['kind' => TaskRunKind::Review])->save();

    (new DispatchAfterTurnWork)->handle(new TurnCompleted($run->refresh()));
    (new DispatchAfterTurnWork)->handle(new TurnCompleted($run->refresh()));

    expect(queueRewriteRunsAfter($run))->toHaveCount(1);
});

it('starts the next request from the tick that completes a turn', function () {
    Queue::fake();
    queueRewriteFakes();
    [$thread, $run, $task] = queueRewriteThread();
    $run->forceFill(['kind' => TaskRunKind::Review])->save();
    queueRewriteMessage($task, 'Rename the helper', $jonas = queueRewritePerson('Jonas Lund'));
    $tracker = new TurnTracker(30);
    $tracker->apply(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'session_id' => 's1'], CarbonImmutable::now()->subSeconds(60));
    $run->forceFill(['tracker_state' => json_encode($tracker->state())])->save();

    app(ThreadDriver::class)->tick();

    expect(ThreadTurns::activeTurn($thread->refresh())?->driver_user_id)->toBe($jonas->id);
});

it('starts the next request from the after-turn job and keeps the sandbox awake', function (bool $requestWaits) {
    queueRewriteFakes();
    $sandboxes = fakeAfterTurnCollaborators();
    $sandboxes['sandbox']->shouldNotReceive('pauseIfIdle');
    [, $run, $thread] = endedTurn();
    $thread->forceFill(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet'])->save();

    if ($requestWaits) {
        app(ThreadTurns::class)->steer($thread, 'Then update the docs', null, null, null, 'thread', null, true);
    }

    runFinisher($run, QueueRewriteFinishJob::class);

    expect(queueRewriteRunsAfter($run))->toHaveCount($requestWaits ? 1 : 0);
})->with(['a request waits' => [true], 'nothing waits' => [false]]);

it('starts nothing while the after-turn job waits for the sandbox', function () {
    queueRewriteFakes();
    fakeAfterTurnCollaborators(new SandboxWake(false, false, false));
    [$task, $run, $thread] = endedTurn();
    $thread->forceFill(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet'])->save();
    queueRewriteMessage($task, 'Then update the docs');

    runFinisher($run, QueueRewriteFinishJob::class);

    expect(queueRewriteRunsAfter($run))->toBe([])
        ->and(PendingSteeringMessage::query()->count())->toBe(1);
});

it('holds a request on a paused sandbox until it wakes and then sends it exactly once', function () {
    $sent = [];
    $fakes = queueRewriteFakes($sent);
    $fakes['sandbox']->shouldReceive('ensureAwake')->andReturn(new SandboxWake(false, false, false))->byDefault();
    [$thread, $run, $task] = queueRewriteThread();
    queueRewriteMessage($task, 'Rename the helper', queueRewritePerson('Jonas Lund'));

    $started = queueRewriteRunner()->afterTurn(queueRewriteEnd($run));

    expect($started->turn_state)->toBe(TurnState::WaitingForSandbox)
        ->and($sent)->toBe([])
        ->and(queueRewriteWaiting($thread))->toBe([]);

    $fakes['sandbox']->shouldReceive('ensureAwake')->andReturn(SandboxWake::ready());
    app(ThreadTurns::class)->resumeWaiting();
    app(ThreadTurns::class)->resumeWaiting();

    expect($sent)->toBe(["[Yak: request from Jonas Lund]\n\nRename the helper"])
        ->and($started->refresh()->turn_state)->toBe(TurnState::Running);
});

it('tells the thread and the requester who Yak works for now', function () {
    $push = FakePushEndpoint::install();
    ['thread' => $thread, 'run' => $run, 'jonas' => $jonas, 'sam' => $sam] = queueRewriteAfterTurn();
    $device = $push->subscription($jonas);
    $push->subscription($sam);
    $push->respondWith();
    $this->travel(3)->minutes();

    queueRewriteRunner()->afterTurn($run);
    $event = queueRewriteActions($thread)[0];

    expect($event['kind'])->toBe('queue.started')
        ->and($event['actor']['name'])->toBe('Jonas Lund')
        ->and($event['forPerson'])->toBeNull()
        ->and($event['text'])->toBeNull()
        ->and($event['waitedSeconds'])->toBe(180)
        ->and($push->requests())->toHaveCount(1);
    $push->assertSentTo($device->endpoint);
});

it('says why the queue went on', function () {
    ['thread' => $thread] = queueRewriteAfterTurn();

    queueRewriteRunner()->startNext($thread, resumedBecause: 'resumed after the usage limit reset');

    expect(queueRewriteActions($thread)[0]['text'])->toBe('resumed after the usage limit reset');
});

it('records no handover for one person alone or for text Yak wrote between threads', function (bool $shared, string $source) {
    ['thread' => $thread, 'run' => $run, 'first' => $first] = queueRewriteAfterTurn(shared: $shared);
    $first->forceFill(['source' => $source])->save();

    expect(queueRewriteRunner()->afterTurn($run))->not->toBeNull()
        ->and(queueRewriteActions($thread))->toBe([]);
})->with(['one person' => [false, 'thread'], 'a stack message' => [true, 'stack']]);
