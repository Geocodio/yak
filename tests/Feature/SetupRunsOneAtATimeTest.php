<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\YakTask;
use App\Services\Tasks\TaskActions;
use App\Services\Threads\SetupHistory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    $this->repository = Repository::factory()->create(['slug' => 'example/app', 'setup_status' => 'failed']);
});

function repositorySetupTask(string $state, array $attributes = []): YakTask
{
    return YakTask::factory()->{$state}()->create(['repo' => 'example/app', 'mode' => TaskMode::Setup, ...$attributes]);
}

it('joins the setup already running when an older failed setup is retried', function () {
    $older = repositorySetupTask('failed');
    $running = repositorySetupTask('running');
    $this->repository->update(['setup_task_id' => $running->id, 'setup_status' => 'running']);

    $outcome = app(TaskActions::class)->retry($older);

    expect($outcome->sentence)->toBe("Setup #{$running->id} is already running for this repository.")
        ->and($older->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($this->repository->fresh()->setup_task_id)->toBe($running->id);
    Queue::assertNotPushed(SetupYakJob::class);
});

it('makes a retried setup the one the repository tracks', function () {
    $older = repositorySetupTask('failed');
    $later = repositorySetupTask('failed');
    $this->repository->update(['setup_task_id' => $later->id]);

    app(TaskActions::class)->retry($older);

    expect($older->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($this->repository->fresh()->setup_task_id)->toBe($older->id)
        ->and($this->repository->fresh()->setup_status)->toBe('pending')
        ->and($this->repository->fresh()->inFlightSetupTask()?->id)->toBe($older->id);
    Queue::assertPushed(SetupYakJob::class, 1);
});

it('counts an active setup the repository does not point at as in flight', function () {
    $running = repositorySetupTask('running');
    $this->repository->update(['setup_task_id' => repositorySetupTask('failed')->id]);

    expect($this->repository->fresh()->inFlightSetupTask()?->id)->toBe($running->id);
});

it('hands the next setup the last successful report, its commands and later repository failures', function () {
    repositorySetupTask('success', ['result_summary' => 'Too old to matter']);
    $success = repositorySetupTask('success', ['result_summary' => 'Installed php8.5-intl with apt']);
    TaskLog::create(['yak_task_id' => $success->id, 'level' => 'info', 'message' => '⚡ Start DBs → exit 0', 'metadata' => ['input' => ['command' => 'docker compose up -d', 'description' => 'Start DBs'], 'exit_code' => 0], 'created_at' => now()]);
    TaskLog::create(['yak_task_id' => $success->id, 'level' => 'warning', 'message' => '⚡ Try npm → exit 1', 'metadata' => ['input' => ['command' => 'npm ci --wrong-flag'], 'exit_code' => 1], 'created_at' => now()]);
    TaskLog::create(['yak_task_id' => $success->id, 'level' => 'info', 'message' => 'Sandbox created', 'created_at' => now()]);
    repositorySetupTask('failed', ['error_log' => '.yak/setup.sh failed (exit 1): missing NODE_AUTH_TOKEN']);
    repositorySetupTask('failed', ['error_log' => 'The Claude account has reached its usage limit']);
    $current = repositorySetupTask('pending');

    expect(app(SetupHistory::class)->before($this->repository, $current))->toBe([
        'report' => 'Installed php8.5-intl with apt',
        'steps' => ['docker compose up -d'],
        'failures' => ['.yak/setup.sh failed (exit 1): missing NODE_AUTH_TOKEN'],
    ]);
});

it('still hands over a newer successful setup when an older setup is retried', function () {
    $older = repositorySetupTask('failed');
    repositorySetupTask('success', ['result_summary' => 'Newer report']);

    expect(app(SetupHistory::class)->before($this->repository, $older)['report'])->toBe('Newer report');
});

it('has no history for a first setup or one with only unrelated failures', function () {
    repositorySetupTask('failed', ['error_log' => 'Sandbox task-1 did not become ready within 60s']);

    expect(app(SetupHistory::class)->before($this->repository, repositorySetupTask('pending')))->toBeNull();
});
