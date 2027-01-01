<?php

use App\Console\Commands\ResumeAfterDeployCommand;
use App\DataTransferObjects\TaskStop;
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
use Illuminate\Support\Facades\Queue;

function updateStartedMinutesAgo(int $minutes, string $phase = PausesDuringDrain::ALL): void
{
    Cache::put(PausesDuringDrain::CACHE_KEY, $phase, now()->addMinutes(10));
    Cache::forever(DeployDrain::STARTED_AT_KEY, now()->subMinutes($minutes)->getTimestamp());
}

function updateEndedMinutesAgo(int $minutes): void
{
    Cache::forever(ResumeAfterDeployCommand::RESUMED_AT_KEY, now()->subMinutes($minutes)->getTimestamp());
}

it('shows the update strip only while a drain runs', function () {
    $this->withoutVite();
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('home'))->assertInertia(fn ($page) => $page->where('yakUpdate', null));

    updateStartedMinutesAgo(12);
    $startedAt = now()->subMinutes(12)->toIso8601String();
    $this->actingAs($user)->get(route('home'))->assertInertia(fn ($page) => $page->where('yakUpdate.startedAt', $startedAt));
    $this->actingAs($user)->getJson(route('yak-update'))->assertOk()->assertJsonPath('update.startedAt', $startedAt);

    // A drain that died leaves only its start behind.
    Cache::forget(PausesDuringDrain::CACHE_KEY);
    $this->actingAs($user)->getJson(route('yak-update'))->assertOk()->assertJsonPath('update', null);
});

it('marks a working thread as paused only while every job is held', function () {
    $user = User::factory()->create();
    $busy = Thread::factory()->create(['created_by_user_id' => $user->id]);
    ThreadAgent::factory()->create(['thread_id' => $busy->id]);
    $isPaused = fn (): bool => collect(ThreadList::for($user)['threads'])->firstWhere('id', $busy->public_id)['isPausedForUpdate'];

    expect($isPaused())->toBeFalse();
    updateStartedMinutesAgo(5, PausesDuringDrain::ONE_SHOTS);
    expect($isPaused())->toBeFalse();
    updateStartedMinutesAgo(5);
    expect($isPaused())->toBeTrue();
});

it('does not call a pending action stale during an update or just after it', function () {
    $run = ActionRun::factory()->create(['kind' => 'task.retry', 'status' => 'pending', 'created_at' => now()->subMinutes(30), 'heartbeat_at' => now()->subMinutes(30)]);
    expect(ActionRunData::for($run)['status'])->toBe('failed');

    updateStartedMinutesAgo(30);
    expect(ActionRunData::for($run)['status'])->toBe('pending');

    Cache::forget(PausesDuringDrain::CACHE_KEY);
    updateEndedMinutesAgo(5);
    expect(ActionRunData::for($run)['status'])->toBe('pending');

    updateEndedMinutesAgo(20);
    expect(ActionRunData::for($run)['status'])->toBe('failed');
});

it('says Yak was updated when a restart stopped work without a branch', function () {
    expect(TaskStop::restartedForUpdate(null, now()->toImmutable())->summary)->toBe('Yak was updated while this ran.');
});

it('carries when a stop happened', function () {
    $task = YakTask::factory()->failed()->create(['completed_at' => now()]);
    $task->recordStop(TaskStop::yakSideProblem('x'));

    expect(TaskStopSummary::for($task->fresh())['stoppedAt'])->toBe(now()->toIso8601String());
});

/** @return array{YakTask, Thread} */
function failedTaskWithRetry(?string $message = null): array
{
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    $task = YakTask::factory()->failed()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'pr_url' => null]);
    $thread = Thread::query()->findOrFail($task->thread_id);
    ActionRun::factory()->create(['subject_type' => $thread->getMorphClass(), 'subject_id' => $thread->id, 'kind' => 'task.retry', 'status' => 'pending', 'message' => $message]);

    return [$task, $thread];
}

it('cancels a retry that has not started, so that its queued job does nothing', function () {
    Queue::fake();
    $this->withoutVite();
    [$task, $thread] = failedTaskWithRetry();
    $user = User::factory()->create();
    $run = ActionRun::query()->sole();
    $staleCopy = ActionRun::query()->sole();

    $this->actingAs($user)->delete(route('threads.cancel-retry', $thread))->assertRedirect();

    expect($run->refresh()->status)->toBe('failed')
        ->and($run->message)->toBe(ActionRun::CANCELLED_MESSAGE)
        ->and($run->result)->toBe(['reason' => 'cancelled']);

    $job = new RunThreadTaskActionJob($run->id, $thread->id, $user->id, RunThreadTaskActionJob::RETRY);
    $job->handle();
    // A job that read the run before the cancel loses the race too.
    (new ReflectionMethod($job, 'perform'))->invoke($job, $staleCopy);

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($run->fresh()->status)->toBe('failed')
        ->and($run->fresh()->message)->toBe(ActionRun::CANCELLED_MESSAGE);
});

it('does not cancel a retry that already reported a step', function () {
    $this->withoutVite();
    [, $thread] = failedTaskWithRetry('Checking the pull request on GitHub');

    $this->actingAs(User::factory()->create())->delete(route('threads.cancel-retry', $thread))->assertRedirect();

    $run = ActionRun::query()->sole();
    expect($run->status)->toBe('pending')
        ->and($run->cancel())->toBeFalse()
        ->and($run->fresh()->status)->toBe('pending');
});
