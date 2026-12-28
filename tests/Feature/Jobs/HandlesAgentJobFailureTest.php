<?php

use App\Enums\NotificationType;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\SendNotificationJob;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;

beforeEach(function () {
    $this->fakeSandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $this->fakeSandbox);
});

it('marks task as failed and records the error when a job times out', function () {
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $task = YakTask::factory()->create([
        'repo' => 'acme/widgets',
        'status' => TaskStatus::Running,
    ]);

    $job = new SetupYakJob($task);
    $job->failed(new RuntimeException('Job has been attempted too many times or run too long'));

    $task->refresh();

    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toBe('Job has been attempted too many times or run too long')
        ->and($task->completed_at)->not->toBeNull();
});

it('reaps the sandbox container if one still exists when the job fails', function () {
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $task = YakTask::factory()->create([
        'repo' => 'acme/widgets',
        'status' => TaskStatus::Running,
    ]);

    // Simulate the sandbox having been created by a prior step in handle()
    $containerName = $this->fakeSandbox->containerName($task);
    $this->fakeSandbox->createdContainers[] = $containerName;

    $job = new SetupYakJob($task);
    $job->failed(new RuntimeException('timeout'));

    expect($this->fakeSandbox->destroyedContainers)->toContain($containerName);
});

it('dispatches a failure notification for non-system tasks', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $task = YakTask::factory()->create([
        'repo' => 'acme/widgets',
        'status' => TaskStatus::Running,
        'source' => 'slack',
    ]);

    $job = new SetupYakJob($task);
    $job->failed(new RuntimeException('boom'));

    Queue::assertPushed(SendNotificationJob::class, function (SendNotificationJob $dispatched) use ($task) {
        return $dispatched->task->id === $task->id
            && $dispatched->type === NotificationType::Error
            && $dispatched->personalize === false
            && $dispatched->stop?->kind === StopKind::YakStopped
            && str_contains($dispatched->stop->detail, 'boom');
    });
});

it('does not dispatch a failure notification for system-source tasks', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $task = YakTask::factory()->create([
        'repo' => 'acme/widgets',
        'status' => TaskStatus::Running,
        'source' => 'system',
    ]);

    $job = new SetupYakJob($task);
    $job->failed(new RuntimeException('boom'));

    Queue::assertNotPushed(SendNotificationJob::class);
});

it('marks the repository setup_status failed when a setup job dies on timeout', function () {
    // The worker's hard kill lands in failed(), which never went through
    // handleError() — without this, setup_status stays 'running' forever
    // (repo Acme/acme got stuck this way after task 5431 timed out).
    $repository = Repository::factory()->create([
        'slug' => 'acme/widgets',
        'setup_status' => 'running',
    ]);
    $task = YakTask::factory()->create([
        'repo' => 'acme/widgets',
        'mode' => TaskMode::Setup,
        'status' => TaskStatus::Running,
    ]);

    $job = new SetupYakJob($task);
    $job->failed(new RuntimeException('App\Jobs\SetupYakJob has timed out.'));

    expect($repository->refresh()->setup_status)->toBe('failed');
});

it('does not downgrade repository setup_status when the task already succeeded', function () {
    // failed() can fire after a successful run if only post-success cleanup
    // blew up; a promoted, ready template must not be re-marked failed.
    $repository = Repository::factory()->create([
        'slug' => 'acme/widgets',
        'setup_status' => 'ready',
    ]);
    $task = YakTask::factory()->create([
        'repo' => 'acme/widgets',
        'mode' => TaskMode::Setup,
        'status' => TaskStatus::Success,
        'completed_at' => now()->subMinute(),
    ]);

    $job = new SetupYakJob($task);
    $job->failed(new RuntimeException('late cleanup failure'));

    expect($repository->refresh()->setup_status)->toBe('ready');
});

it('does not clobber a task that is already in a terminal state', function () {
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $task = YakTask::factory()->create([
        'repo' => 'acme/widgets',
        'status' => TaskStatus::Success,
        'completed_at' => now()->subMinute(),
    ]);

    $originalCompletedAt = $task->completed_at;

    $job = new SetupYakJob($task);
    $job->failed(new RuntimeException('late failure after success'));

    $task->refresh();

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->error_log)->toBeNull()
        ->and($task->completed_at->equalTo($originalCompletedAt))->toBeTrue();
});

it('still marks the task as failed when the error is longer than the error log holds', function () {
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $task = YakTask::factory()->create(['repo' => 'acme/widgets', 'status' => TaskStatus::Running]);

    // Three bytes per character, so the cut must count bytes and keep characters whole.
    (new SetupYakJob($task))->failed(new RuntimeException('Data too long: ' . str_repeat('€', 30_000)));

    $task->refresh();

    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toStartWith('Data too long: €')
        ->and(strlen((string) $task->error_log))->toBeLessThanOrEqual(65_535)
        ->and(mb_check_encoding((string) $task->error_log, 'UTF-8'))->toBeTrue();
});

it('stores an agent report longer than 64 KB', function () {
    $report = str_repeat('Checked the import. ', 4000);
    $task = YakTask::factory()->create();

    $task->update(['result_summary' => $report, 'pr_body_update' => $report]);

    expect($task->refresh()->result_summary)->toBe($report)
        ->and($task->pr_body_update)->toBe($report);
});
