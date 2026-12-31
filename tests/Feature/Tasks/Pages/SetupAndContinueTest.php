<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Support\TaskPageUrl;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->actingAs(User::factory()->create());
});

function tasksG6UnreadyRepository(string $setupStatus, array $attributes = []): Repository
{
    return Repository::factory()->create(['setup_status' => $setupStatus, 'sandbox_snapshot' => null, ...$attributes]);
}

it('marks the task to continue and starts setup unless one is already running', function (string $setupStatus, int $setups, string $statusAfter) {
    $repository = tasksG6UnreadyRepository($setupStatus);
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'status' => TaskStatus::Failed]);

    $this->post(route('threads.setup-and-continue', $task->thread))
        ->assertRedirect(TaskPageUrl::forOrLog($task))
        ->assertSessionHas('success');

    Queue::assertPushed(SetupYakJob::class, $setups);
    expect($task->fresh()->resume_after_setup_at)->not->toBeNull()
        ->and($repository->fresh()->setup_status)->toBe($statusAfter);
})->with([
    'setup failed before' => ['failed', 1, 'pending'],
    'setup running' => ['running', 0, 'running'],
]);

it('refuses a repository that is already set up', function () {
    $repository = Repository::factory()->create();
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'status' => TaskStatus::Failed]);

    $this->post(route('threads.setup-and-continue', $task->thread))->assertSessionHas('error');

    Queue::assertNotPushed(SetupYakJob::class);
    expect($task->fresh()->resume_after_setup_at)->toBeNull();
});

it('retries the waiting tasks once setup is ready', function () {
    $repository = tasksG6UnreadyRepository('running');
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'status' => TaskStatus::Failed, 'resume_after_setup_at' => now()]);

    $repository->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl-x/ready']);

    Queue::assertPushed(RunYakJob::class, 1);
    expect($task->fresh())->status->toBe(TaskStatus::Pending)->resume_after_setup_at->toBeNull();
});

it('tells each waiting starter once, with the setup error, when setup fails', function (?string $errorLog, string $expected) {
    $setupTask = YakTask::factory()->create(['mode' => TaskMode::Setup, 'source' => 'system', 'error_log' => $errorLog]);
    $repository = tasksG6UnreadyRepository('running', ['setup_task_id' => $setupTask->id]);
    $waiting = fn (string $source, TaskStatus $status = TaskStatus::Failed): YakTask => YakTask::factory()->create(['repo' => $repository->slug, 'source' => $source, 'status' => $status, 'resume_after_setup_at' => now()]);
    [$slack, , , $movedOn] = [$waiting('slack'), $waiting('linear'), $waiting('system'), $waiting('slack', TaskStatus::Cancelled)];

    $repository->update(['setup_status' => 'failed']);

    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, 2);
    Queue::assertNotPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->task->is($movedOn));
    expect($slack->fresh())->status->toBe(TaskStatus::Failed)->error_log->toBe($expected)->resume_after_setup_at->toBeNull()
        ->and($movedOn->fresh()->resume_after_setup_at)->toBeNull();
})->with([
    ['composer install exited 1', 'composer install exited 1'],
    [null, 'Setup failed'],
]);
