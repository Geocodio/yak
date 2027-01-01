<?php

use App\Enums\RunnerState;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Events\TurnFailed;
use App\Exceptions\ThreadSandboxNotDestroyed;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\Sandboxes\DeleteUnnamedSandboxJob;
use App\Jobs\StartChildThreadJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\YakTask;
use App\Services\Automations\Events\ThreadEventSource;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Stacks\ChildCardPublisher;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

function openThreadWithSandbox(array $attributes = []): Thread
{
    $thread = Thread::factory()->create([
        'sandbox_container' => 'yak-thread-' . fake()->unique()->numberBetween(1, 99999),
        'sandbox_state' => ThreadSandboxState::Running,
        ...$attributes,
    ]);
    app(BrokerStreams::class)->register("threads:{$thread->id}");

    return $thread;
}

it('destroys the sandbox, marks the thread closed and forgets its channel', function () {
    $thread = openThreadWithSandbox();

    app(ThreadCloser::class)->close($thread, 'pr_merged');

    $thread->refresh();
    expect($thread->status)->toBe(ThreadStatus::Closed)
        ->and($thread->close_reason)->toBe('pr_merged')
        ->and($thread->closed_at)->not->toBeNull()
        ->and($thread->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and(app(SandboxManager::class)->state($thread))->toBe(ThreadSandboxState::Destroyed)
        ->and(app(BrokerStreams::class)->channels('threads:'))->not->toContain("threads:{$thread->id}");
});

it('stops, closes and deletes a thread of another server on the channel of that server', function () {
    $streams = app(BrokerStreams::class);
    [$stopped, $closed, $deleted] = array_map(function () use ($streams): Thread {
        $thread = openThreadWithSandbox(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHour()]);
        $streams->register("threads:{$thread->id}@runner-1");

        return $thread;
    }, range(1, 3));

    app(ThreadSandbox::class)->stop($stopped, false);

    expect(array_column($streams->commands("threads:{$stopped->id}@runner-1"), 'type'))->toContain('end')
        ->and($streams->commands("threads:{$stopped->id}"))->toBe([]);

    app(ThreadCloser::class)->close($closed, 'manual');
    app(ThreadDeleter::class)->delete($deleted);

    // The channel on the main server goes too: the next runner there counts its lines from a new clock.
    expect($streams->channels('threads:'))
        ->not->toContain("threads:{$closed->id}@runner-1")
        ->not->toContain("threads:{$deleted->id}@runner-1")
        ->not->toContain("threads:{$closed->id}")
        ->not->toContain("threads:{$deleted->id}");
});

/** A sub-thread whose copy on another server could not be deleted, so it waits with the name of that container. */
function childWithUndeletedCopy(): Thread
{
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class)));

    return Thread::factory()->child(Thread::factory()->create())->create([
        'sandbox_container' => 'yak-thread-77', 'sandbox_host' => 'runner-1', 'sandbox_state' => ThreadSandboxState::None, 'queued_for_slot_at' => now(),
    ]);
}

it('deletes the leftover copy on another server when the waiting sub-thread is closed or deleted', function (string $action) {
    reachableServer('runner-1');
    Process::fake();
    $child = childWithUndeletedCopy();

    $action === 'close' ? app(ThreadCloser::class)->close($child, 'manual') : app(ThreadDeleter::class)->delete($child);

    Process::assertRan(fn ($process): bool => $process->command === ['incus', 'delete', 'runner-1:yak-thread-77', '--force']);
    expect($child->fresh()?->status)->toBe($action === 'close' ? ThreadStatus::Closed : null);
})->with(['close', 'delete']);

it('leaves a leftover copy that cannot be deleted now to a job, with the server and the name of the container', function () {
    Queue::fake([DeleteUnnamedSandboxJob::class]);
    Process::fake();
    $child = childWithUndeletedCopy();

    app(ThreadDeleter::class)->delete($child);

    Process::assertNothingRan();
    expect($child->fresh())->toBeNull();
    Queue::assertPushed(DeleteUnnamedSandboxJob::class, fn (DeleteUnnamedSandboxJob $job): bool => [$job->server, $job->container] === ['runner-1', 'yak-thread-77']);
});

it('is idempotent', function () {
    $thread = openThreadWithSandbox();
    $closer = app(ThreadCloser::class);

    $closer->close($thread, 'manual');
    $closedAt = $thread->refresh()->closed_at;
    $this->travel(1)->hour();
    $closer->close($thread, 'pr_merged');

    expect($thread->refresh()->close_reason)->toBe('manual')
        ->and($thread->closed_at->equalTo($closedAt))->toBeTrue();
});

/**
 * A thread whose turn is running and waits on a question to a person.
 *
 * @return array{0: Thread, 1: TaskRun}
 */
function threadWaitingInItsTurn(array $attributes = []): array
{
    $thread = openThreadWithSandbox(['runner_state' => RunnerState::Busy, 'lock_holder' => ThreadLockHolder::Sandbox, ...$attributes]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::AwaitingClarification]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'finished_at' => null]);
    $thread->update(['lock_turn_id' => (string) $run->id]);

    return [$thread, $run];
}

it('ends the running turn, so the sandbox is destroyed', function () {
    [$thread, $run] = threadWaitingInItsTurn();

    app(ThreadCloser::class)->close($thread, 'manual');

    expect($thread->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($thread->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($thread->lock_holder)->toBe(ThreadLockHolder::None)
        ->and($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and(app(BrokerStreams::class)->channels('threads:'))->not->toContain("threads:{$thread->id}");
});

it('kills the runner of a thread that something still works in', function () {
    [$thread] = threadWaitingInItsTurn();

    app(ThreadTurns::class)->endForRemoval($thread);

    expect(array_column(app(BrokerStreams::class)->commands("threads:{$thread->id}"), 'type'))->toBe(['interrupt', 'kill']);
});

it('ends agents that run on after the reply, so the sandbox is destroyed', function () {
    $thread = openThreadWithSandbox();
    ThreadAgent::factory()->create(['thread_id' => $thread->id]);

    app(ThreadCloser::class)->close($thread, 'manual');

    expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and(ThreadAgent::hasRunning($thread->id))->toBeFalse();
});

it('does not announce a reply that was held back for the agents it ends', function () {
    Queue::fake();
    $thread = openThreadWithSandbox();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'kind' => TaskRunKind::AgentFollowUp, 'turn_state' => TurnState::Completed, 'quiet_unannounced_at' => now()]);
    ThreadAgent::factory()->create(['thread_id' => $thread->id]);

    app(ThreadCloser::class)->close($thread, 'manual');

    Queue::assertNotPushed(FinishFollowUpTurnJob::class);
    expect($run->refresh()->completion_dispatched_at)->toBeNull();
});

it('deletes a thread whose turn is still running, open or closed', function (ThreadStatus $status) {
    [$thread, $run] = threadWaitingInItsTurn(['status' => $status]);

    app(ThreadDeleter::class)->delete($thread);

    expect(Thread::query()->whereKey($thread->id)->exists())->toBeFalse()
        ->and(TaskRun::query()->whereKey($run->id)->exists())->toBeFalse()
        ->and(app(SandboxManager::class)->state($thread))->toBe(ThreadSandboxState::Destroyed);
})->with([ThreadStatus::Open, ThreadStatus::Closed]);

it('the sweep ends the turn left in a closed thread and destroys its sandbox, and leaves open threads alone', function () {
    [$closed, $run] = threadWaitingInItsTurn(['status' => ThreadStatus::Closed, 'closed_at' => now()]);
    [$open, $openRun] = threadWaitingInItsTurn();
    app(BrokerStreams::class)->unregister("threads:{$closed->id}");

    $this->artisan('yak:thread-sandboxes')->assertSuccessful();

    expect($closed->refresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($run->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and(app(BrokerStreams::class)->channels('threads:'))->not->toContain("threads:{$closed->id}")
        ->and($open->refresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($openRun->refresh()->turn_state)->toBe(TurnState::Running);
});

dataset('ways a thread goes away', [
    'close' => [fn (Thread $thread) => app(ThreadCloser::class)->close($thread, 'manual')],
    'delete' => [fn (Thread $thread) => app(ThreadDeleter::class)->delete($thread)],
    'sweep' => [function (Thread $thread): void {
        $thread->update(['status' => ThreadStatus::Closed, 'closed_at' => now()]);
        test()->artisan('yak:thread-sandboxes')->assertSuccessful();
    }],
]);

it('announces the turn it ends as a removal, on which no work starts', function (Closure $goesAway) {
    [$thread, $run] = threadWaitingInItsTurn();
    $announced = [];
    Event::listen(TurnFailed::class, function (TurnFailed $event) use (&$announced): void {
        $announced[] = [$event->run->id, $event->isRemoval];
    });
    $this->mock(ThreadEventSource::class)->shouldReceive('closed')->shouldNotReceive('failed');
    $this->mock(QueuedMessageRunner::class)->shouldNotReceive('afterTurn');

    $goesAway($thread);

    expect($announced)->toBe([[$run->id, true]])
        ->and(app(SandboxManager::class)->state($thread))->toBe(ThreadSandboxState::Destroyed);
})->with('ways a thread goes away');

it('updates the card of a removed sub-thread and tells its parent nothing else', function (Closure $goesAway) {
    $root = openThreadWithSandbox();
    [$child] = threadWaitingInItsTurn(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $this->mock(ChildOutcomeRecorder::class)->shouldNotReceive('recordFailed');
    $cards = $this->spy(ChildCardPublisher::class);

    $goesAway($child);

    $cards->shouldHaveReceived('publish')->withArgs(fn (Thread $published): bool => $published->is($child));
})->with('ways a thread goes away');

it('starts no sub-thread that waits for a place when its main thread goes away', function (Closure $goesAway) {
    $root = openThreadWithSandbox();
    [$working] = threadWaitingInItsTurn(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id]);
    $queued = Thread::factory()->child($root)->create(['queued_for_slot_at' => now(), 'sandbox_state' => ThreadSandboxState::None, 'sandbox_container' => null]);
    Queue::fake();

    $goesAway($root);

    Queue::assertNotPushed(StartChildThreadJob::class);
    expect(app(SandboxManager::class)->state($working))->toBe(ThreadSandboxState::Destroyed)
        ->and($queued->fresh()?->start_requested_at)->toBeNull();
})->with([
    'close' => [fn (Thread $thread) => app(ThreadCloser::class)->close($thread, 'manual')],
    'delete' => [fn (Thread $thread) => app(ThreadDeleter::class)->delete($thread)],
]);

it('a delete that fails leaves its sub-threads waiting for a place', function () {
    $root = openThreadWithSandbox();
    $queued = Thread::factory()->child($root)->create(['queued_for_slot_at' => '2026-12-01 10:00:00', 'sandbox_state' => ThreadSandboxState::None, 'sandbox_container' => null]);
    $this->partialMock(ThreadSandbox::class)->shouldReceive('destroy');

    expect(fn () => app(ThreadDeleter::class)->delete($root))->toThrow(ThreadSandboxNotDestroyed::class);

    expect($queued->refresh()->queued_for_slot_at?->toDateTimeString())->toBe('2026-12-01 10:00:00');
});

it('the sweep leaves a thread alone that a person opened again meanwhile', function () {
    [$first] = threadWaitingInItsTurn(['status' => ThreadStatus::Closed, 'closed_at' => now()]);
    [$reopened, $run] = threadWaitingInItsTurn(['status' => ThreadStatus::Closed, 'closed_at' => now()]);
    Thread::updated(function (Thread $changed) use ($first, $reopened): void {
        if ($changed->is($first) && $changed->sandbox_state === ThreadSandboxState::Destroyed) {
            Thread::query()->whereKey($reopened->id)->update(['status' => ThreadStatus::Open]);
        }
    });

    $this->artisan('yak:thread-sandboxes')->assertSuccessful();

    expect($first->refresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($reopened->refresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($run->refresh()->turn_state)->toBe(TurnState::Running);
});
