<?php

use App\Console\Commands\ResumeAfterDeployCommand;
use App\Enums\NotificationType;
use App\Enums\StopKind;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\DeployDrain;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Cache::forget(PausesDuringDrain::CACHE_KEY);
    Process::fake(['*' => Process::result(exitCode: 1)]); // no sandbox containers by default
});

test('sets the drain cache flag', function () {
    Queue::fake();

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 1])
        ->assertSuccessful();

    expect(Cache::get(PausesDuringDrain::CACHE_KEY))->toBe(PausesDuringDrain::ALL)
        ->and(DeployDrain::startedAt())->not->toBeNull();
});

test('exits immediately when no Running tasks exist', function () {
    Queue::fake();

    YakTask::factory()->pending()->create();
    YakTask::factory()->success()->create();

    $this->artisan('yak:drain', ['--wait' => 10, '--poll' => 1])
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

test('forces stragglers to Failed after the wait budget is exhausted', function () {
    Queue::fake();

    $task = YakTask::factory()->running()->create([
        'thread_id' => null,
        'source' => 'slack',
        'slack_channel' => 'C1',
        'slack_thread_ts' => '1.1',
    ]);

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 1])
        ->assertSuccessful();

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toContain('Deploy interrupted')
        ->and($task->completed_at)->not->toBeNull();

    Queue::assertPushed(
        SendNotificationJob::class,
        fn ($job) => $job->task->id === $task->id && $job->type === NotificationType::Error
            && $job->personalize === false && $job->stop?->kind === StopKind::YakStopped,
    );
});

test('marks a straggler with interrupted_by_deploy_at', function () {
    Queue::fake();

    $task = YakTask::factory()->running()->create(['thread_id' => null]);

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 1])
        ->assertSuccessful();

    expect($task->fresh()->interrupted_by_deploy_at)->not->toBeNull();
});

test('promises automatic resume for a task claimed by one of the four resumable jobs', function () {
    Queue::fake();

    $task = YakTask::factory()->running()->create([
        'thread_id' => null,
        'claimed_job_class' => RunYakJob::class,
    ]);

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 1])
        ->assertSuccessful();

    expect($task->fresh()->error_log)->toContain('resume automatically')
        ->and($task->fresh()->stop_kind)->toBe(StopKind::YakRetrying);

    Queue::assertPushed(
        SendNotificationJob::class,
        fn ($job) => $job->task->id === $task->id && $job->type === NotificationType::Retry
            && $job->personalize === false && $job->stop?->kind === StopKind::YakRetrying,
    );
});

test('tells the operator to retry manually when the straggler is not resumable', function () {
    Queue::fake();

    $task = YakTask::factory()->running()->create([
        'thread_id' => null,
        'claimed_job_class' => RunFollowUpJob::class,
    ]);

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 1])
        ->assertSuccessful();

    expect($task->fresh()->error_log)->toContain('manual retry')
        ->and($task->fresh()->stop_kind)->toBe(StopKind::YakStopped);

    Queue::assertPushed(
        SendNotificationJob::class,
        fn ($job) => $job->type === NotificationType::Error && $job->stop?->kind === StopKind::YakStopped,
    );
});

test('a Retrying straggler always gets a manual-retry message, even with a resumable claimed_job_class', function () {
    Queue::fake();

    $task = YakTask::factory()->retrying()->create([
        'thread_id' => null,
        // claimed_job_class reflects the original RunYakJob claim from
        // before the task reached AwaitingCi — RetryYakJob never touches
        // it — so status, not claimed_job_class, must be what excludes a
        // Retrying task from the resumable message.
        'claimed_job_class' => RunYakJob::class,
    ]);

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 1])
        ->assertSuccessful();

    expect($task->fresh()->error_log)->toContain('manual retry');
});

test('does not notify system-source stragglers', function () {
    Queue::fake();

    $task = YakTask::factory()->running()->create(['thread_id' => null, 'source' => 'system']);

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 1])
        ->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertNothingPushed();
});

test('ignores AwaitingCi and AwaitingClarification tasks', function () {
    Queue::fake();

    foreach ([TaskStatus::AwaitingCi, TaskStatus::AwaitingClarification, TaskStatus::Pending, TaskStatus::Success] as $status) {
        YakTask::factory()->create(['status' => $status]);
    }

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 1])
        ->assertSuccessful();

    expect(YakTask::where('status', TaskStatus::Failed)->count())->toBe(0);
});

test('covers a Retrying task, not just Running', function () {
    Queue::fake();

    $task = YakTask::factory()->retrying()->create([
        'thread_id' => null,
        'source' => 'slack',
        'slack_channel' => 'C1',
        'slack_thread_ts' => '1.1',
    ]);

    $this->artisan('yak:drain', ['--wait' => 0, '--poll' => 1])
        ->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
});

test('waits while a task keeps logging, then completes once it finishes', function () {
    Queue::fake();
    Sleep::fake(syncWithCarbon: true);

    $task = YakTask::factory()->running()->create(['thread_id' => null]);

    TaskLog::factory()->create([
        'yak_task_id' => $task->id,
        'created_at' => now(),
    ]);

    // On each fake sleep, refresh the task's liveness: keep it logging
    // for the first couple of polls, then let it finish.
    $polls = 0;
    Sleep::whenFakingSleep(function () use ($task, &$polls) {
        $polls++;

        if ($polls < 3) {
            TaskLog::factory()->create([
                'yak_task_id' => $task->id,
                'created_at' => now(),
            ]);
        } else {
            $task->update(['status' => TaskStatus::Success, 'completed_at' => now()]);
        }
    });

    $this->artisan('yak:drain', ['--wait' => 60, '--max-wait' => 2700, '--poll' => 60])
        ->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::Success);
    // It kept waiting instead of force-failing at the first opportunity.
    Sleep::assertSleptTimes(3);
});

test('force-fails a silent task only once --wait has elapsed, not immediately', function () {
    Queue::fake();
    Sleep::fake();

    $task = YakTask::factory()->running()->create(['thread_id' => null]);

    $this->artisan('yak:drain', ['--wait' => 10, '--max-wait' => 2700, '--poll' => 5])
        ->assertSuccessful();

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toContain('Deploy interrupted the task after 10s with no activity');

    // Two 5s polls elapsed (0s, 5s) before the task was declared past its
    // wait budget at 10s — it wasn't failed on the very first check.
    Sleep::assertSleptTimes(2);
});

test('force-fails everything at --max-wait regardless of liveness', function () {
    Queue::fake();
    Sleep::fake();

    $task = YakTask::factory()->running()->create(['thread_id' => null]);

    TaskLog::factory()->create([
        'yak_task_id' => $task->id,
        'created_at' => now(),
    ]);

    $this->artisan('yak:drain', ['--wait' => 999999, '--max-wait' => 0, '--poll' => 5])
        ->assertSuccessful();

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toContain('drain ceiling');
});

test('keeps the flag ten minutes past the drain, so a deploy that dies stops holding jobs', function () {
    Queue::fake();

    $this->artisan('yak:drain', ['--wait' => 0, '--max-wait' => 2700, '--poll' => 1])
        ->assertSuccessful();

    $this->travel(599)->seconds();
    expect(Cache::has(PausesDuringDrain::CACHE_KEY))->toBeTrue();

    $this->travel(2)->seconds();
    expect(Cache::has(PausesDuringDrain::CACHE_KEY))->toBeFalse();
});

test('holds only one-shot jobs while it waits for a one-shot task', function () {
    Queue::fake();
    Sleep::fake();
    $phases = [];
    Sleep::whenFakingSleep(function () use (&$phases) {
        $phases[] = Cache::get(PausesDuringDrain::CACHE_KEY);
        YakTask::query()->update(['status' => TaskStatus::Success]);
    });

    $task = YakTask::factory()->running()->create(['thread_id' => null]);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'created_at' => now()]);

    $this->artisan('yak:drain', ['--wait' => 999, '--max-wait' => 999, '--poll' => 1])
        ->assertSuccessful();

    expect($phases)->toBe([PausesDuringDrain::ONE_SHOTS]);
});

test('leaves a thread task alone while it waits for someone to continue a guard-stopped turn', function () {
    Queue::fake();

    $thread = Thread::factory()->create();
    $task = YakTask::factory()->running()->create([
        'thread_id' => $thread->id,
        'claimed_job_class' => RunYakJob::class,
    ]);
    TaskRun::factory()->create([
        'yak_task_id' => $task->id,
        'thread_id' => $thread->id,
        'turn_state' => TurnState::StoppedByGuard,
        'finished_at' => now()->subMinutes(20),
    ]);

    $this->artisan('yak:drain', ['--wait' => 0, '--max-wait' => 0, '--poll' => 1])
        ->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($task->interrupted_by_deploy_at)->toBeNull()
        ->and(TaskLog::where('yak_task_id', $task->id)->where('message', 'Task interrupted by deploy drain')->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

test('leaves a thread task alone while its turn runs on the runner', function () {
    Queue::fake();

    $thread = Thread::factory()->create();
    $task = YakTask::factory()->running()->create([
        'thread_id' => $thread->id,
        'claimed_job_class' => RunYakJob::class,
    ]);
    TaskRun::factory()->create([
        'yak_task_id' => $task->id,
        'thread_id' => $thread->id,
        'turn_state' => TurnState::Running,
    ]);

    $this->artisan('yak:drain', ['--wait' => 0, '--max-wait' => 0, '--poll' => 1])
        ->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($task->interrupted_by_deploy_at)->toBeNull();
});

test('refreshes the flag while a one-shot task keeps it waiting past the flag lifetime', function () {
    Queue::fake();
    Sleep::fake(syncWithCarbon: true);

    $task = YakTask::factory()->running()->create(['thread_id' => null]);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'created_at' => now()]);
    $flagHeld = [];
    Sleep::whenFakingSleep(function () use ($task, &$flagHeld) {
        $flagHeld[] = Cache::has(PausesDuringDrain::CACHE_KEY);
        TaskLog::factory()->create(['yak_task_id' => $task->id, 'created_at' => now()]);

        if (count($flagHeld) === 140) {
            $task->update(['status' => TaskStatus::Success]);
        }
    });

    $this->artisan('yak:drain', ['--wait' => 0, '--max-wait' => 2700, '--poll' => 5])
        ->assertSuccessful();

    expect($flagHeld)->toHaveCount(140)
        ->and(array_unique($flagHeld))->toBe([true]);
});

test('ignores reservations left by workers of a container from before the last resume', function (int $takenSecondsBeforeResume, int $expectedPolls) {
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

    Sleep::fake();
    $polls = 0;
    Sleep::whenFakingSleep(function () use (&$polls) {
        $polls++;
    });

    $this->artisan('yak:drain', ['--wait' => 0, '--max-wait' => 0, '--poll' => 5])
        ->assertSuccessful();

    expect($polls)->toBe($expectedPolls);
})->with([
    'left by the old container' => [60, 0],
    'held by a worker now' => [-60, 60],
]);
