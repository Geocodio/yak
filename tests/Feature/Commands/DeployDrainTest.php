<?php

use App\Channels\GitHub\AppService;
use App\Console\Commands\ResumeAfterDeployCommand;
use App\Enums\NotificationType;
use App\Enums\StopKind;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\Repositories\SyncRepositoryPeopleJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\DeployDrain;
use App\Services\IncusSandboxManager;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

beforeEach(function () {
    $this->sandbox = $this->mock(IncusSandboxManager::class);
    $this->sandbox->shouldReceive('containerName')->andReturnUsing(fn (YakTask $task): string => "task-{$task->id}");
    $this->sandbox->shouldReceive('containerExists')->andReturn(false)->byDefault();
});

/** A running task without a thread, which is what the drain waits for. */
function drainedTask(array $attributes = []): YakTask
{
    return YakTask::factory()->running()->create(['thread_id' => null, ...$attributes]);
}

function drainLog(YakTask $task): void
{
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'created_at' => now()]);
}

it('raises the flag and finishes at once when nothing is in flight', function () {
    Queue::fake();
    YakTask::factory()->pending()->create(['thread_id' => null]);
    YakTask::factory()->success()->create(['thread_id' => null]);
    YakTask::factory()->awaitingCi()->create(['thread_id' => null]);
    YakTask::factory()->awaitingClarification()->create(['thread_id' => null]);

    $this->artisan('yak:drain', ['--wait' => 10, '--poll' => 1])
        ->expectsOutputToContain('Waiting up to 2700s total')
        ->expectsOutputToContain('drain complete')
        ->assertSuccessful();

    expect(Cache::get(PausesDuringDrain::CACHE_KEY))->toBe(PausesDuringDrain::ALL)
        ->and(DeployDrain::startedAt()?->getTimestamp())->toBe(now()->getTimestamp())
        ->and(YakTask::where('status', TaskStatus::Failed)->count())->toBe(0);
    Sleep::assertNeverSlept();
    Queue::assertNotPushed(SendNotificationJob::class);

    $this->travel(599)->seconds();
    expect(Cache::has(PausesDuringDrain::CACHE_KEY))->toBeTrue();
    $this->travel(2)->seconds();
    expect(Cache::has(PausesDuringDrain::CACHE_KEY))->toBeFalse();
});

it('fails a silent task, removes its sandbox and says whether it resumes by itself', function (array $attributes, bool $resumes) {
    Queue::fake();
    $task = drainedTask($attributes);
    $this->sandbox->shouldReceive('containerExists')->with("task-{$task->id}")->andReturn(true);
    $this->sandbox->shouldReceive('destroy')->once()->with("task-{$task->id}");

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 1])->assertSuccessful();

    $task->refresh();
    $kind = $resumes ? StopKind::YakRetrying : StopKind::YakStopped;
    $type = $resumes ? NotificationType::Retry : NotificationType::Error;
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->completed_at)->not->toBeNull()
        ->and($task->interrupted_by_deploy_at)->not->toBeNull()
        ->and($task->error_log)->toContain('Deploy interrupted the task after 0s with no activity.')
        ->and($task->error_log)->toContain($resumes ? 'It will resume automatically' : 'It needs a manual retry')
        ->and($task->stop_kind)->toBe($kind)
        ->and(TaskLog::where('yak_task_id', $task->id)->where('message', 'Task interrupted by deploy drain')->count())->toBe(1);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->task->is($task)
        && $job->type === $type && $job->personalize === false && $job->stop?->kind === $kind);
})->with([
    'claimed by a job that can resume' => [['claimed_job_class' => RunYakJob::class], true],
    'a follow-up' => [['claimed_job_class' => RunFollowUpJob::class], false],
    'retrying, although first claimed by a job that can resume' => [['status' => TaskStatus::Retrying, 'claimed_job_class' => RunYakJob::class], false],
]);

it('sends no notification for a task that Yak started itself', function () {
    Queue::fake();
    $task = drainedTask(['source' => 'system']);

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 1])->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertNotPushed(SendNotificationJob::class);
});

it('gives a silent task the whole wait before it fails it', function () {
    Queue::fake();
    $task = drainedTask();

    $this->artisan('yak:drain', ['--wait' => 10, '--poll' => 5])->assertSuccessful();

    Sleep::assertSleptTimes(2);
    expect($task->fresh()->error_log)->toContain('after 10s with no activity');
});

it('keeps waiting while the task logs, holding only one-shot jobs', function () {
    Queue::fake();
    $task = drainedTask();
    drainLog($task);
    $phases = [];
    Sleep::whenFakingSleep(function () use ($task, &$phases) {
        $phases[] = Cache::get(PausesDuringDrain::CACHE_KEY);
        if (count($phases) < 3) {
            drainLog($task);
        } else {
            $task->update(['status' => TaskStatus::Success]);
        }
    });

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 60])->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($phases)->toBe(array_fill(0, 3, PausesDuringDrain::ONE_SHOTS))
        ->and(Cache::get(PausesDuringDrain::CACHE_KEY))->toBe(PausesDuringDrain::ALL);
});

it('keeps the flag up for a wait longer than the life of the flag', function () {
    Queue::fake();
    $task = drainedTask();
    drainLog($task);
    $held = [];
    Sleep::whenFakingSleep(function () use ($task, &$held) {
        $held[] = Cache::has(PausesDuringDrain::CACHE_KEY);
        drainLog($task);
        if (count($held) === 3) {
            $task->update(['status' => TaskStatus::Success]);
        }
    });

    $this->artisan('yak:drain', ['--wait' => 0, '--max-wait' => 2700, '--poll' => 400])->assertSuccessful();

    expect($held)->toBe([true, true, true]);
});

it('fails even a logging task at the ceiling', function () {
    Queue::fake();
    $task = drainedTask();
    drainLog($task);

    $this->artisan('yak:drain', ['--wait' => 999999, '--max-wait' => 0, '--poll' => 5])->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->fresh()->error_log)->toContain('hitting the 0s drain ceiling');
});

it('leaves the turns of threads to their runners', function (TurnState $state) {
    Queue::fake();
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->running()->create(['thread_id' => $thread->id, 'claimed_job_class' => RunYakJob::class]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $state]);

    $this->artisan('yak:drain', ['--wait' => 0, '--max-wait' => 0, '--poll' => 1])->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($task->interrupted_by_deploy_at)->toBeNull();
    Queue::assertNotPushed(SendNotificationJob::class);
})->with([TurnState::Running, TurnState::StoppedByGuard]);

it('waits for workers that took a job since the last resume, for at most five minutes', function (int $takenSecondsBeforeResume, int $expectedPolls) {
    $retryAfter = (int) config('queue.connections.redis.retry_after');
    $resumedAt = now()->subMinutes(5)->getTimestamp();
    Cache::forever(ResumeAfterDeployCommand::RESUMED_AT_KEY, $resumedAt);
    $expiry = $resumedAt - $takenSecondsBeforeResume + $retryAfter;
    $redis = Mockery::mock();
    $redis->shouldReceive('zcount')->andReturnUsing(
        fn (string $key, string $min): int => $key === 'queues:yak-claude:reserved' && $expiry >= (int) $min ? 1 : 0,
    );
    $queue = Mockery::mock(RedisQueue::class);
    $queue->shouldReceive('getConnection')->andReturn($redis);
    Queue::partialMock()->shouldReceive('connection')->andReturn($queue);

    $this->artisan('yak:drain', ['--wait' => 0, '--max-wait' => 0, '--poll' => 5])->assertSuccessful();

    Sleep::assertSleptTimes($expectedPolls);
})->with([
    'left by the old container' => [60, 0],
    'held by a worker now' => [-60, 60],
]);

it('lifts the flag on resume and syncs the people of repositories at once', function () {
    Queue::fake();
    $this->mock(AppService::class)->shouldReceive('isConfigured')->andReturn(true);
    Repository::factory()->create(['is_active' => true]);
    Cache::put(PausesDuringDrain::CACHE_KEY, PausesDuringDrain::ALL, 600);
    Cache::forever(DeployDrain::STARTED_AT_KEY, now()->getTimestamp());

    $this->artisan('yak:resume')->assertSuccessful();

    expect(Cache::has(PausesDuringDrain::CACHE_KEY))->toBeFalse()
        ->and(Cache::has(DeployDrain::STARTED_AT_KEY))->toBeFalse()
        ->and(Cache::get(ResumeAfterDeployCommand::RESUMED_AT_KEY))->toBe(now()->getTimestamp());
    Queue::assertPushed(SyncRepositoryPeopleJob::class);
});

/** A task that the drain force-failed. */
function interruptedTask(array $attributes = []): YakTask
{
    return YakTask::factory()->failed()->create([
        'claimed_job_class' => RunYakJob::class,
        'interrupted_by_deploy_at' => now(),
        'error_log' => 'Deploy interrupted the task.',
        'completed_at' => now(),
        ...$attributes,
    ]);
}

it('queues an interrupted task again with the job that had claimed it, without costing an attempt', function (string $job) {
    Queue::fake();
    $repository = Repository::factory()->create();
    $task = interruptedTask(['repo' => $repository->slug, 'claimed_job_class' => $job, 'attempts' => 1, 'sandbox_host' => 'local', 'source' => 'slack']);

    $this->artisan('yak:resume-interrupted-tasks')->expectsOutputToContain('Resumed 1 interrupted task(s), left 0')->assertSuccessful();

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Pending)
        ->and($task->sandbox_host)->toBeNull()
        ->and($task->error_log)->toBeNull()
        ->and($task->completed_at)->toBeNull()
        ->and($task->interrupted_by_deploy_at)->toBeNull()
        ->and($task->attempts)->toBe(0)
        ->and($task->deploy_resume_count)->toBe(1);
    Queue::assertPushed($job, fn (object $pushed): bool => $pushed->task->is($task));
    Queue::assertPushed($job === RunYakJob::class ? ResearchYakJob::class : RunYakJob::class, 0);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->task->is($task) && $job->type === NotificationType::Retry);
})->with([RunYakJob::class, ResearchYakJob::class]);

it('leaves a task it cannot resume failed and drops the marker', function (array $attributes) {
    Queue::fake();
    $task = interruptedTask($attributes);

    $this->artisan('yak:resume-interrupted-tasks')->expectsOutputToContain('left 1 for a manual retry')->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->interrupted_by_deploy_at)->toBeNull()
        ->and($task->error_log)->toBe('Deploy interrupted the task.');
    Queue::assertNothingPushed();
})->with([
    'a follow-up' => [['claimed_job_class' => RunFollowUpJob::class]],
    'a retry' => [['claimed_job_class' => RetryYakJob::class]],
    'never claimed' => [['claimed_job_class' => null]],
]);

it('tells the starter when deploys interrupted the task too often', function () {
    Queue::fake();
    $task = interruptedTask(['deploy_resume_count' => 3, 'source' => 'slack']);

    $this->artisan('yak:resume-interrupted-tasks', ['--max-resumes' => 3])->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->interrupted_by_deploy_at)->toBeNull()
        ->and($task->deploy_resume_count)->toBe(3)
        ->and($task->stop_kind)->toBe(StopKind::YakStopped)
        ->and($task->error_log)->toContain('interrupted this task 3 time')
        ->and($task->error_log)->toContain('manual retry');
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error && $job->personalize === false);
});

it('resumes nothing while a drain runs or for a task without the marker', function (bool $isDraining, array $attributes) {
    Queue::fake();
    if ($isDraining) {
        Cache::put(PausesDuringDrain::CACHE_KEY, PausesDuringDrain::ALL, 600);
    }
    $task = interruptedTask($attributes);

    $this->artisan('yak:resume-interrupted-tasks')->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->interrupted_by_deploy_at !== null)->toBe($isDraining);
    Queue::assertNothingPushed();
})->with([
    'draining' => [true, []],
    'not interrupted' => [false, ['interrupted_by_deploy_at' => null]],
]);
