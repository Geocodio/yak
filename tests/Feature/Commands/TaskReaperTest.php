<?php

use App\Console\Commands\ResumeAfterDeployCommand;
use App\Enums\NotificationType;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\Reviews\PickReviewCasesJob;
use App\Jobs\Reviews\RecordReviewVideoJob;
use App\Jobs\RunYakJob;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\DeployDrain;
use App\Services\IncusSandboxManager;
use App\Services\Tasks\TaskStopSummary;
use App\Services\Threads\ThreadTurns;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

function silentTask(array $attributes = []): YakTask
{
    return YakTask::factory()->running()->create(['thread_id' => null, 'updated_at' => now()->subMinutes(30), ...$attributes]);
}

function sandboxThatExpects(int $destroys): void
{
    $sandbox = test()->mock(IncusSandboxManager::class);
    $sandbox->shouldReceive('containerName')->andReturn('task-container');
    $sandbox->shouldReceive('containerExists')->andReturn(true);
    $sandbox->shouldReceive('destroy')->times($destroys)->with('task-container');
}

it('fails a running or retrying task without activity, removes its sandbox and tells the starter', function (TaskStatus $status) {
    Queue::fake();
    sandboxThatExpects(1);
    $task = silentTask(['status' => $status, 'source' => 'slack']);

    $this->artisan('yak:reap-orphaned-tasks')->expectsOutputToContain('Reaped 1 orphaned task(s)')->assertSuccessful();

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->completed_at)->not->toBeNull()
        ->and($task->error_log)->toContain('Worker crashed mid-run. No activity for 15+ minutes')
        ->and($task->stop_kind)->toBe(StopKind::YakStopped);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->task->is($task)
        && $job->type === NotificationType::Error && $job->personalize === false && $job->stop?->kind === StopKind::YakStopped);
})->with([TaskStatus::Running, TaskStatus::Retrying]);

it('spares a task that is alive or waits on purpose', function (Closure $arrange) {
    Queue::fake();
    sandboxThatExpects(0);
    $task = $arrange();
    $status = $task->status;

    $this->artisan('yak:reap-orphaned-tasks', ['--minutes' => 15])->assertSuccessful();

    expect($task->fresh()->status)->toBe($status);
    Queue::assertNotPushed(SendNotificationJob::class);
})->with([
    'updated five minutes ago' => fn () => silentTask(['updated_at' => now()->subMinutes(5)]),
    'logged five minutes ago' => fn () => tap(silentTask(['status' => TaskStatus::Retrying]), fn (YakTask $task) => TaskLog::factory()->create(['yak_task_id' => $task->id, 'created_at' => now()->subMinutes(5)])),
    'waits for CI' => fn () => silentTask(['status' => TaskStatus::AwaitingCi]),
    'waits for an answer' => fn () => silentTask(['status' => TaskStatus::AwaitingClarification]),
    'pending' => fn () => silentTask(['status' => TaskStatus::Pending]),
    'asked a live question' => fn () => silentTask(['thread_id' => Thread::factory()->create()->id, 'clarification_rounds' => [['questions' => [], 'answers' => null, 'live' => true]]]),
]);

it('leaves a turn that waits for the Claude API until its next try is long overdue', function () {
    $task = silentTask(['updated_at' => now()->subMinutes(19), 'source' => 'system']);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'turn_state' => TurnState::Running, 'claude_wait' => ['cause' => 'overloaded', 'since' => now()->subMinutes(34)->toIso8601String(), 'waits' => 3, 'retryAt' => now()->addMinute()->toIso8601String()]]);

    $this->artisan('yak:reap-orphaned-tasks')->assertSuccessful();
    expect($task->refresh()->status)->toBe(TaskStatus::Running);

    $this->travel(17)->minutes();
    $this->artisan('yak:reap-orphaned-tasks')->assertSuccessful();
    expect($task->refresh()->status)->toBe(TaskStatus::Failed);
});

it('stops the turn of a reaped thread task and leaves its sandbox alone', function () {
    Queue::fake();
    sandboxThatExpects(0);
    $thread = Thread::factory()->create();
    $task = silentTask(['thread_id' => $thread->id]);
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldReceive('stop')->once()->with(Mockery::on(fn (Thread $stopped): bool => $stopped->is($thread)), null, true, true, false, true);

    $this->artisan('yak:reap-orphaned-tasks')->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
});

it('sends no notification for a reaped task that Yak started itself', function () {
    Queue::fake();
    $task = silentTask(['source' => 'system']);

    $this->artisan('yak:reap-orphaned-tasks')->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertNotPushed(SendNotificationJob::class);
});

it('fails the repository setup of a reaped setup task and releases the tasks parked on it', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['slug' => 'acme/parked-setup', 'setup_status' => 'running', 'sandbox_snapshot' => null]);
    $setupTask = silentTask(['repo' => $repository->slug, 'mode' => TaskMode::Setup, 'source' => 'dashboard']);
    $repository->update(['setup_task_id' => $setupTask->id]);
    $parked = YakTask::factory()->failed()->create(['repo' => $repository->slug, 'source' => 'linear', 'resume_after_setup_at' => now()]);

    $this->artisan('yak:reap-orphaned-tasks')->assertSuccessful();

    expect($repository->fresh()->setup_status)->toBe('failed')
        ->and($parked->fresh()->resume_after_setup_at)->toBeNull()
        ->and($parked->fresh()->stop_summary)->toContain("couldn't get its workspace for acme/parked-setup ready");
});

it('reaps nothing while Yak is updating', function () {
    Queue::fake();
    Cache::put(PausesDuringDrain::CACHE_KEY, PausesDuringDrain::ALL, 600);
    Cache::forever(DeployDrain::STARTED_AT_KEY, now()->subMinutes(40)->getTimestamp());
    $task = silentTask();

    $this->artisan('yak:reap-orphaned-tasks')->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::Running);
});

it('gives silent work a grace period after an update, then reaps it as stopped by the update', function () {
    Queue::fake();
    $task = silentTask();
    Cache::forever(ResumeAfterDeployCommand::RESUMED_AT_KEY, now()->subMinutes(5)->getTimestamp());

    $this->artisan('yak:reap-orphaned-tasks')->assertSuccessful();
    expect($task->fresh()->status)->toBe(TaskStatus::Running);

    $this->travel(11)->minutes();
    $this->artisan('yak:reap-orphaned-tasks')->assertSuccessful();

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->stop_kind)->toBe(StopKind::YakStopped)
        ->and($task->stop_summary)->toBe("Your changes are saved on {$task->branch_name}.")
        ->and($task->error_log)->toBe('A Yak update at ' . now()->subMinutes(16)->utc()->format('H:i') . ' UTC stopped this run.')
        ->and(TaskStopSummary::for($task))->toMatchArray(['isRestartedForUpdate' => true, 'nextStep' => 'Press Continue and Yak picks up from the saved changes.']);
});

it('keeps the crash message for silence that began after the last update', function () {
    Queue::fake();
    Cache::forever(ResumeAfterDeployCommand::RESUMED_AT_KEY, now()->subHours(2)->getTimestamp());
    $task = silentTask();

    $this->artisan('yak:reap-orphaned-tasks')->assertSuccessful();

    expect($task->fresh()->error_log)->toContain('Worker crashed mid-run')
        ->and(TaskStopSummary::for($task->fresh())['isRestartedForUpdate'])->toBeFalse();
});

/** A pending task whose job was dispatched and is in no queue. */
function lostTask(array $attributes = []): YakTask
{
    return YakTask::factory()->pending()->create(['dispatched_at' => now()->subMinutes(15), 'queue_job_uuid' => (string) Str::uuid(), ...$attributes]);
}

it('dispatches lost pending work again as what it was', function (TaskMode $mode, string $jobClass) {
    Queue::fake();
    $task = lostTask(['mode' => $mode, 'repo' => Repository::factory()->create()->slug]);

    $this->artisan('yak:reap-lost-pending')->expectsOutputToContain('Re-dispatched 1 lost pending task(s) (checked 1).')->assertSuccessful();

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Pending)
        ->and($task->dispatched_at?->getTimestamp())->toBe(now()->getTimestamp())
        ->and(TaskLog::where('yak_task_id', $task->id)->where('message', 'like', '%dispatched job appears lost')->sole()->metadata)
        ->toHaveKeys(['dispatched_at', 'queue_job_uuid', 'redispatched_as']);
    Queue::assertPushed($jobClass, 1);
    Queue::assertPushed($jobClass === RunYakJob::class ? RunYakReviewJob::class : RunYakJob::class, 0);
})->with([
    'a fix' => [TaskMode::Fix, RunYakJob::class],
    'a review' => [TaskMode::Review, RunYakReviewJob::class],
    'the cases of a review' => [TaskMode::ReviewCases, PickReviewCasesJob::class],
    'the video of a review' => [TaskMode::ReviewVideo, RecordReviewVideoJob::class],
]);

it('leaves work that is not lost', function (Closure $arrange) {
    Queue::fake();
    $task = $arrange();

    $this->artisan('yak:reap-lost-pending', ['--minutes' => 10])->expectsOutputToContain('(checked 0)')->assertSuccessful();

    expect($task->fresh()->status)->toBe($task->status);
    Queue::assertNothingPushed();
})->with([
    'dispatched two minutes ago' => fn () => lostTask(['dispatched_at' => now()->subMinutes(2)]),
    'never dispatched' => fn () => lostTask(['dispatched_at' => null]),
    'already started' => fn () => lostTask(['started_at' => now()->subMinutes(30)]),
    'running' => fn () => lostTask(['status' => TaskStatus::Running]),
    'waits for CI' => fn () => lostTask(['status' => TaskStatus::AwaitingCi]),
    'retrying' => fn () => lostTask(['status' => TaskStatus::Retrying]),
    'failed' => fn () => lostTask(['status' => TaskStatus::Failed]),
]);

it('dispatches nothing while a drain runs', function () {
    Queue::fake();
    Cache::put(PausesDuringDrain::CACHE_KEY, PausesDuringDrain::ALL, 600);
    lostTask();

    $this->artisan('yak:reap-lost-pending')->assertSuccessful();

    Queue::assertNothingPushed();
});

it('trusts the queue: a job still waiting stays, a vanished one is dispatched again', function (bool $isVanished) {
    config(['queue.default' => 'database']);
    $task = YakTask::factory()->pending()->create(['repo' => Repository::factory()->create()->slug]);
    app(AgentJobDispatcher::class)->dispatch($task, RunYakJob::class);
    $uuid = $task->refresh()->queue_job_uuid;
    expect($uuid)->not->toBeNull();
    if ($isVanished) {
        DB::table('jobs')->delete();
        (new UniqueLock(app(CacheRepository::class)))->release(new RunYakJob($task));
    }
    $task->forceFill(['dispatched_at' => now()->subMinutes(30)])->save();

    $this->artisan('yak:reap-lost-pending')->assertSuccessful();

    expect(DB::table('jobs')->count())->toBe(1)
        ->and($task->fresh()->queue_job_uuid === $uuid)->toBe(! $isVanished);
})->with(['still queued' => false, 'vanished' => true]);

it('cancels a pending task of a closed thread that no job will pick up', function () {
    Queue::fake();
    $waiting = fn (ThreadStatus $status): YakTask => tap(
        YakTask::factory()->pending()->create(['thread_id' => Thread::factory()->create(['status' => $status])->id, 'dispatched_at' => null, 'started_at' => null]),
        fn (YakTask $task) => $task->forceFill(['updated_at' => now()->subHour()])->saveQuietly(),
    );
    $closed = $waiting(ThreadStatus::Closed);
    $open = $waiting(ThreadStatus::Open);

    $this->artisan('yak:reap-lost-pending')->expectsOutputToContain('Cancelled 1 pending task(s) of closed threads.')->assertSuccessful();

    expect($closed->refresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($closed->error_log)->toContain('thread was closed')
        ->and($closed->completed_at)->not->toBeNull()
        ->and($open->refresh()->status)->toBe(TaskStatus::Pending);
});

// The sweep can be wrong about a job being lost. The claim of the task, not the unique lock, then keeps it to one run.
it('runs a task once when both the original job and the one of the sweep run', function () {
    Queue::fake();
    $task = pendingRunYak()['task'];
    $original = new RunYakJob($task);
    $again = new RunYakJob($task->fresh());

    $original->handle();
    $again->handle();

    expect(TaskRun::query()->count())->toBe(1)
        ->and($again->taskClaimLost)->toBeTrue()
        ->and($task->fresh()->status)->not->toBe(TaskStatus::Pending)
        ->and($task->fresh()->attempts)->toBe(1);
});
