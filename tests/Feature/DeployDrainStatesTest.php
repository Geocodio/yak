<?php

use App\Console\Commands\ResumeAfterDeployCommand;
use App\DataTransferObjects\TaskStop;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Http\Resources\ActionRunData;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DeployDrain;
use App\Services\Tasks\TaskStopSummary;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Process::fake(['*' => Process::result(exitCode: 1)]);
    Cache::flush();
});

function drainStartedMinutesAgo(int $minutes, string $phase = PausesDuringDrain::ALL): void
{
    Cache::put(PausesDuringDrain::CACHE_KEY, $phase, now()->addMinutes(10));
    Cache::forever(DeployDrain::STARTED_AT_KEY, now()->subMinutes($minutes)->getTimestamp());
}

function silentRunningTask(): YakTask
{
    return YakTask::factory()->running()->create(['updated_at' => now()->subMinutes(30)]);
}

test('the reaper leaves a silent task alone while Yak is updating', function () {
    Queue::fake();
    drainStartedMinutesAgo(40);
    $task = silentRunningTask();

    $this->artisan('yak:reap-orphaned-tasks', ['--minutes' => 15])->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::Running);
});

test('the reaper gives silent work the grace period after the update, then reaps it as a restart', function () {
    Queue::fake();
    $task = silentRunningTask();
    $this->travelTo(now()->setSecond(0));
    Cache::forever(ResumeAfterDeployCommand::RESUMED_AT_KEY, now()->subMinutes(5)->getTimestamp());

    $this->artisan('yak:reap-orphaned-tasks', ['--minutes' => 15])->assertSuccessful();
    expect($task->fresh()->status)->toBe(TaskStatus::Running);

    $this->travel(11)->minutes();
    $this->artisan('yak:reap-orphaned-tasks', ['--minutes' => 15])->assertSuccessful();

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->stop_kind)->toBe(StopKind::YakStopped)
        ->and($task->stop_summary)->toBe("Your changes are saved on {$task->branch_name}.")
        ->and($task->error_log)->toBe('A Yak update at ' . now()->subMinutes(16)->utc()->format('H:i') . ' UTC stopped this run.')
        ->and(TaskStopSummary::for($task))->toMatchArray(['isRestartedForUpdate' => true, 'nextStep' => 'Press Continue and Yak picks up from the saved changes.']);
});

test('the reaper keeps the crash message for silence that began after the last update', function () {
    Queue::fake();
    Cache::forever(ResumeAfterDeployCommand::RESUMED_AT_KEY, now()->subHours(2)->getTimestamp());
    $task = silentRunningTask();

    $this->artisan('yak:reap-orphaned-tasks', ['--minutes' => 15])->assertSuccessful();

    expect($task->fresh()->error_log)->toContain('Worker crashed mid-run')
        ->and(TaskStopSummary::for($task->fresh())['isRestartedForUpdate'])->toBeFalse();
});

test('a restart stop without a branch says Yak was updated', function () {
    $stop = TaskStop::restartedForUpdate(null, now()->toImmutable());

    expect($stop->summary)->toBe('Yak was updated while this ran.');
});

test('a pending run is not stale while Yak is updating or just after', function () {
    $run = ActionRun::factory()->create(['kind' => 'task.retry', 'status' => 'pending', 'created_at' => now()->subMinutes(30), 'heartbeat_at' => now()->subMinutes(30)]);

    expect(ActionRunData::for($run)['status'])->toBe('failed');

    drainStartedMinutesAgo(30);
    expect(ActionRunData::for($run)['status'])->toBe('pending');

    Cache::forget(PausesDuringDrain::CACHE_KEY);
    Cache::forever(ResumeAfterDeployCommand::RESUMED_AT_KEY, now()->subMinutes(5)->getTimestamp());
    expect(ActionRunData::for($run)['status'])->toBe('pending');

    Cache::forever(ResumeAfterDeployCommand::RESUMED_AT_KEY, now()->subMinutes(20)->getTimestamp());
    expect(ActionRunData::for($run)['status'])->toBe('failed');
});

test('the update strip prop is present only while a drain runs', function () {
    $this->freezeSecond();
    $this->withoutVite();
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('home'))->assertInertia(fn ($page) => $page->where('yakUpdate', null));

    drainStartedMinutesAgo(12);
    $this->actingAs($user)->get(route('home'))->assertInertia(fn ($page) => $page->where('yakUpdate.startedAt', now()->subMinutes(12)->toIso8601String()));
    $this->actingAs($user)->getJson(route('yak-update'))->assertOk()->assertJsonPath('update.startedAt', now()->subMinutes(12)->toIso8601String());

    $this->artisan('yak:resume')->assertSuccessful();
    $this->actingAs($user)->getJson(route('yak-update'))->assertOk()->assertJsonPath('update', null);
});

test('a drain that died leaves no update behind', function () {
    Cache::forever(DeployDrain::STARTED_AT_KEY, now()->subHour()->getTimestamp());

    expect(DeployDrain::startedAt())->toBeNull();
});

test('the thread list marks a working thread as paused only while every job is held', function () {
    $user = User::factory()->create();
    $busy = Thread::factory()->create(['created_by_user_id' => $user->id]);
    ThreadAgent::factory()->create(['thread_id' => $busy->id]);
    $isPaused = fn (): bool => collect(ThreadList::for($user)['threads'])->firstWhere('id', $busy->public_id)['isPausedForUpdate'];

    expect($isPaused())->toBeFalse();

    drainStartedMinutesAgo(5, PausesDuringDrain::ONE_SHOTS);
    expect($isPaused())->toBeFalse();

    drainStartedMinutesAgo(5);
    expect($isPaused())->toBeTrue();
});

test('cancelling a retry ends the pending run and its queued job does nothing', function () {
    Queue::fake();
    $this->withoutVite();
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    $user = User::factory()->create();
    $task = YakTask::factory()->failed()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'pr_url' => null]);
    $thread = Thread::query()->findOrFail($task->thread_id);
    $run = ActionRun::factory()->create(['subject_type' => $thread->getMorphClass(), 'subject_id' => $thread->id, 'kind' => 'task.retry', 'status' => 'pending']);

    $this->actingAs($user)->delete(route('threads.cancel-retry', $thread))->assertRedirect();

    $run->refresh();
    expect($run->status)->toBe('failed')
        ->and($run->message)->toBe(ActionRun::CANCELLED_MESSAGE)
        ->and($run->result)->toBe(['reason' => 'cancelled']);

    (new RunThreadTaskActionJob($run->id, $thread->id, $user->id, RunThreadTaskActionJob::RETRY))->handle();

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($run->fresh()->status)->toBe('failed');
});

test('cancelling a retry leaves a run that already started', function () {
    Queue::fake();
    $this->withoutVite();
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    $task = YakTask::factory()->failed()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'pr_url' => null]);
    $thread = Thread::query()->findOrFail($task->thread_id);
    $run = ActionRun::factory()->create(['subject_type' => $thread->getMorphClass(), 'subject_id' => $thread->id, 'kind' => 'task.retry', 'status' => 'pending', 'message' => 'Checking the pull request on GitHub']);

    $this->actingAs(User::factory()->create())->delete(route('threads.cancel-retry', $thread))->assertRedirect();

    expect($run->fresh()->status)->toBe('pending');
});

test('a stop carries when it happened', function () {
    $task = YakTask::factory()->failed()->create(['completed_at' => now()]);
    $task->recordStop(TaskStop::yakSideProblem('x'));

    expect(TaskStopSummary::for($task->fresh())['stoppedAt'])->toBe($task->completed_at->toIso8601String());
});

test('cancel refuses a run that already reported a step', function () {
    $run = ActionRun::factory()->create(['kind' => 'task.retry', 'status' => 'pending', 'message' => 'Checking the pull request on GitHub']);

    expect($run->cancel())->toBeFalse()
        ->and($run->fresh()->status)->toBe('pending');

    $fresh = ActionRun::factory()->create(['kind' => 'task.retry', 'status' => 'pending']);

    expect($fresh->cancel())->toBeTrue()
        ->and($fresh->fresh()->status)->toBe('failed');
});

test('a job that loses the race to a cancel does not retry', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    $run = ActionRun::factory()->create(['subject_type' => $thread->getMorphClass(), 'subject_id' => $thread->id, 'kind' => 'task.retry', 'status' => 'pending']);
    $staleCopy = ActionRun::query()->find($run->id);
    $run->cancel();
    // The thread has no task, so a retry that ran would refuse and throw.
    $perform = new ReflectionMethod(RunThreadTaskActionJob::class, 'perform');
    $perform->invoke(new RunThreadTaskActionJob($run->id, $thread->id, $user->id, RunThreadTaskActionJob::RETRY), $staleCopy);

    expect($run->fresh()->message)->toBe(ActionRun::CANCELLED_MESSAGE);
});
