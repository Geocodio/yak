<?php

use App\DataTransferObjects\StreamEntry;
use App\DataTransferObjects\TurnTrackerChange;
use App\Enums\NotificationType;
use App\Enums\QueuePauseReason;
use App\Enums\TurnMessageKind;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\SendNotificationJob;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\GuardStopNotifier;
use App\Services\Threads\RunawayGuard;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnTracker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

it('stops a runaway turn', function () {
    Event::fake([TurnFailed::class]);
    [$thread, $run] = runningTurnFor();

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::StoppedByGuard)
        ->and(TaskLog::query()->where('message', 'turn_stopped_by_guard')->exists())->toBeTrue()
        ->and(collect(app(BrokerStreams::class)->commands('threads:' . $thread->id))->pluck('type')->all())->toContain('interrupt');
    Event::assertDispatchedTimes(TurnFailed::class, 1);
});

it('ends the messages of a guard-stopped turn so none stays started and the prompt stays visible', function () {
    [$thread, $run] = runningTurnFor();
    $started = ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => TurnMessageState::Started, 'text' => 'Go']);
    $unread = ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Steer, 'state' => TurnMessageState::Sent, 'text' => 'Also this']);

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();

    expect($started->refresh()->state)->toBe(TurnMessageState::Completed)
        ->and($unread->refresh()->state)->toBe(TurnMessageState::Cancelled)
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'message.state')->where('payload->uuid', $started->uuid)->latest('sequence')->first()->payload)
        ->toBe(['uuid' => $started->uuid, 'state' => 'completed']);
});

it('counts only the time the agent ran, not the wait for a slot', function () {
    $this->freezeSecond();
    [, $run] = runningTurnFor(['agent_started_at' => null, 'started_at' => now()->subHours(3), 'total_ms' => null]);

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->total_ms)->toBe(0);
});

it('ends a turn when the grace window closes', function () {
    Event::fake([TurnCompleted::class]);
    bindTrackerChanges([new TurnTrackerChange], fn (): TurnTrackerChange => now()->diffInSeconds($this->startedAt, true) > 30 ? new TurnTrackerChange(ended: true) : new TurnTrackerChange);
    $this->startedAt = now();
    [$thread, $run] = runningTurnFor();

    app(ThreadDriver::class)->tick();
    expect($run->refresh()->turn_state)->toBe(TurnState::Running);

    $this->travel(31)->seconds();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed);
    Event::assertDispatchedTimes(TurnCompleted::class, 1);
});

it('lets one failing tick step not stop the others', function () {
    [, $first] = runningTurnFor();
    [, $second] = runningTurnFor();
    $guard = Mockery::mock(RunawayGuard::class);
    $guard->shouldReceive('check')->andReturnUsing(function ($run) use ($first): ?string {
        if ($run->id === $first->id) {
            throw new RuntimeException('boom');
        }

        return 'wall_clock';
    });
    app()->instance(RunawayGuard::class, $guard);

    app(ThreadDriver::class)->tick();

    expect($first->refresh()->turn_state)->toBe(TurnState::Running)
        ->and($second->refresh()->turn_state)->toBe(TurnState::StoppedByGuard);
});

it('fails only the turn of the entry that keeps failing', function () {
    [$threadOne, $runOne] = runningTurnFor();
    [, $runTwo] = runningTurnFor();

    app(ThreadDriver::class)->failTurnOf(new StreamEntry('threads:' . $threadOne->id, '1-0', 1, 1, ['type' => 'bad']));

    expect($runOne->refresh()->turn_state)->toBe(TurnState::Failed)
        ->and($runTwo->refresh()->turn_state)->toBe(TurnState::Running);
});

it('asks the driver to continue after a guard stop', function () {
    $driver = User::factory()->create();
    [, $run] = runningTurnFor(['driver_user_id' => $driver->id]);
    $notifier = Mockery::mock(GuardStopNotifier::class);
    $notifier->shouldReceive('ask')->once()->with(Mockery::on(fn ($given) => $given->id === $run->id), 'wall_clock', Mockery::any());
    app()->instance(GuardStopNotifier::class, $notifier);

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();
});

it('tells the task channel when no one drives', function () {
    Bus::fake([SendNotificationJob::class]);
    [, $run] = runningTurnFor(['driver_user_id' => null]);

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();

    Bus::assertDispatched(SendNotificationJob::class, fn ($job) => $job->type === NotificationType::Error && $job->personalize === false);
});

it('leaves the turn stopped when the notifier fails', function () {
    [, $run] = runningTurnFor();
    $notifier = Mockery::mock(GuardStopNotifier::class);
    $notifier->shouldReceive('ask')->andThrow(new RuntimeException('boom'));
    app()->instance(GuardStopNotifier::class, $notifier);

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::StoppedByGuard);
});

it('stores how long a turn ran and how many steps it took when it ends', function () {
    $this->freezeSecond();
    [, $run] = runningTurnFor(['assistant_turns' => 42, 'agent_started_at' => now(), 'total_ms' => null, 'num_turns' => 0]);

    $this->travel(241)->minutes();
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->total_ms)->toBe(241 * 60_000)
        ->and($run->num_turns)->toBe(42);
});

/**
 * A running turn whose last result arrived three seconds ago, on a thread with a root task.
 *
 * @return array{0: Thread, 1: TaskRun, 2: YakTask}
 */
function settledTurnFor(): array
{
    $tracker = new TurnTracker(30);
    $tracker->apply(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'session_id' => 's1'], CarbonImmutable::now()->subSeconds(3));
    [$thread, $run] = runningTurnFor(['tracker_state' => json_encode($tracker->state())]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run->forceFill(['yak_task_id' => $task->id])->save();

    return [$thread, $run, $task];
}

it('ends a settled turn at once only while a person\'s request waits behind it', function () {
    Event::fake([TurnCompleted::class]);
    [$thread, $run] = settledTurnFor();

    app(ThreadDriver::class)->tick();
    expect($run->refresh()->turn_state)->toBe(TurnState::Running);

    app(ThreadTurns::class)->steer($thread, 'Next request', User::factory()->create(), null, source: 'thread', isQueueOnly: true);
    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed);
});

it('looks for a waiting request on the thread\'s message root, also for a run of a child task', function () {
    Event::fake([TurnCompleted::class]);
    [$thread, $run, $root] = settledTurnFor();
    $child = YakTask::factory()->create(['thread_id' => $thread->id, 'parent_task_id' => $root->id]);
    $run->forceFill(['yak_task_id' => $child->id])->save();
    app(ThreadTurns::class)->steer($thread, 'Next request', User::factory()->create(), null, source: 'thread', isQueueOnly: true);

    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Completed);
});

it('does not shorten the turn while the queue is paused', function () {
    Event::fake([TurnCompleted::class]);
    [$thread, $run] = settledTurnFor();
    app(ThreadTurns::class)->steer($thread, 'Next request', User::factory()->create(), null, source: 'thread', isQueueOnly: true);
    $thread->forceFill(['queue_paused_reason' => QueuePauseReason::Stopped])->save();

    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running);
});

it('does not shorten the turn for Yak\'s own notes', function () {
    Event::fake([TurnCompleted::class]);
    [$thread, $run] = settledTurnFor();
    app(ThreadTurns::class)->steer($thread, 'The build is red', null, null, source: 'ci', isQueueOnly: true);

    app(ThreadDriver::class)->tick();

    expect($run->refresh()->turn_state)->toBe(TurnState::Running);
});
