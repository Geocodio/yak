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
    Queue::fake();
    $this->sandbox = new FakeSandboxManager;
    $this->app->instance(IncusSandboxManager::class, $this->sandbox);
});

/** @param  array<string, mixed>  $attributes */
function turnsDyingTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create(['repo' => 'acme/widgets', 'status' => TaskStatus::Running, 'source' => 'slack', ...$attributes]);
}

it('fails the task of a job that died, reports it and removes its sandbox', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'setup_status' => 'running']);
    $task = turnsDyingTask(['mode' => TaskMode::Setup]);
    $container = $this->sandbox->containerName($task);
    $this->sandbox->createdContainers[] = $container;

    (new SetupYakJob($task))->failed(new RuntimeException('boom'));

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toBe('boom')
        ->and($task->completed_at?->equalTo(now()))->toBeTrue()
        ->and($repository->refresh()->setup_status)->toBe('failed')
        ->and($this->sandbox->destroyedContainers)->toContain($container);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->task->id === $task->id
        && $job->type === NotificationType::Error
        && $job->personalize === false
        && $job->stop?->kind === StopKind::YakStopped
        && str_contains($job->stop->detail, 'boom'));
});

it('sends no notification for a system task', function () {
    $task = turnsDyingTask(['source' => 'system']);

    (new SetupYakJob($task))->failed(new RuntimeException('boom'));

    expect($task->refresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertNotPushed(SendNotificationJob::class);
});

it('leaves a finished task and its ready repository as they are', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'setup_status' => 'ready']);
    $task = turnsDyingTask(['mode' => TaskMode::Setup, 'status' => TaskStatus::Success, 'completed_at' => now()->subMinute()]);

    (new SetupYakJob($task))->failed(new RuntimeException('late cleanup failure'));

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->error_log)->toBeNull()
        ->and($task->completed_at->equalTo(now()->subMinute()))->toBeTrue()
        ->and($repository->refresh()->setup_status)->toBe('ready');
});

it('cuts an error that is longer than the error log holds between characters', function () {
    $task = turnsDyingTask();

    // Three bytes per character, so the cut must count bytes and keep characters whole.
    (new SetupYakJob($task))->failed(new RuntimeException('Data too long: ' . str_repeat('€', 30_000)));

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toStartWith('Data too long: €')
        ->and(strlen((string) $task->error_log))->toBeLessThanOrEqual(65_535)
        ->and(mb_check_encoding((string) $task->error_log, 'UTF-8'))->toBeTrue();
});
