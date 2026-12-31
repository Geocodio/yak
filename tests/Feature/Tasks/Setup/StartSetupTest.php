<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Tasks\TaskActions;
use App\Services\Threads\SetupHistory;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

/** @param array<string, mixed> $attributes */
function tasksG4QueuedSetup(string $state, array $attributes = []): YakTask
{
    return YakTask::factory()->{$state}()->create(['repo' => 'example/app', 'mode' => TaskMode::Setup, ...$attributes]);
}

test('adding a repository starts one setup owned by that person, and a rerun joins it while it runs', function () {
    $this->actingAs($admin = User::factory()->create(['is_admin' => true]));
    offerRepositories($admin, 'acme/new-repo');

    $this->post(route('repos.store'), [
        'name' => 'New Repo',
        'selected_github_repo' => 'acme/new-repo',
        'git_url' => 'https://github.com/acme/new-repo.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
    ])->assertRedirect();

    $repository = Repository::where('slug', 'acme/new-repo')->firstOrFail();
    Queue::assertPushed(SetupYakJob::class, fn (SetupYakJob $job): bool => $job->task->mode === TaskMode::Setup
        && $job->task->repo === 'acme/new-repo'
        && $job->task->started_by_user_id === $admin->id);

    $this->post(route('repos.rerun-setup', $repository))
        ->assertRedirect(route('repos.runs.show', [$repository, $repository->setupTask]))
        ->assertSessionHas('success', 'Setup is already running.');

    Queue::assertPushed(SetupYakJob::class, 1);
    expect(YakTask::where('repo', 'acme/new-repo')->count())->toBe(1);
});

test('a rerun after a finished setup starts a new one for the person who asked', function () {
    $this->actingAs($admin = User::factory()->create(['is_admin' => true]));
    $finished = tasksG4QueuedSetup('failed');
    $repository = Repository::factory()->create(['slug' => 'example/app', 'setup_status' => 'failed', 'setup_task_id' => $finished->id]);

    $this->post(route('repos.rerun-setup', $repository))->assertRedirect();

    expect($repository->fresh()->setup_task_id)->not->toBe($finished->id);
    Queue::assertPushed(SetupYakJob::class, fn (SetupYakJob $job): bool => $job->task->repo === 'example/app'
        && $job->task->started_by_user_id === $admin->id
        && $job->task->responsible_user_id === $admin->id);
});

test('the setup command starts a setup for a known repository only', function () {
    $repository = Repository::factory()->create(['slug' => 'cmd-repo']);

    $this->artisan('yak:setup-repo', ['slug' => 'nonexistent-repo'])->assertFailed();
    Queue::assertNothingPushed();
    $this->artisan('yak:setup-repo', ['slug' => 'cmd-repo'])->assertSuccessful();

    Queue::assertPushed(SetupYakJob::class, fn (SetupYakJob $job): bool => $job->task->repo === 'cmd-repo' && $job->task->mode === TaskMode::Setup);
    expect($repository->fresh()->setup_status)->toBe('pending')
        ->and($repository->fresh()->setup_task_id)->not->toBeNull();
});

test('retrying an old setup joins the one that runs, also one the repository does not point at', function () {
    $older = tasksG4QueuedSetup('failed');
    $running = tasksG4QueuedSetup('running');
    $repository = Repository::factory()->create(['slug' => 'example/app', 'setup_status' => 'running', 'setup_task_id' => $older->id]);

    expect($repository->inFlightSetupTask()?->id)->toBe($running->id);
    $repository->update(['setup_task_id' => $running->id]);

    $outcome = app(TaskActions::class)->retry($older);

    expect($outcome->sentence)->toBe("Setup #{$running->id} is already running for this repository.")
        ->and($older->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($repository->fresh()->setup_task_id)->toBe($running->id);
    Queue::assertNotPushed(SetupYakJob::class);
});

test('a retried setup becomes the one the repository tracks', function () {
    $older = tasksG4QueuedSetup('failed');
    $later = tasksG4QueuedSetup('failed');
    $repository = Repository::factory()->create(['slug' => 'example/app', 'setup_status' => 'failed', 'setup_task_id' => $later->id]);

    app(TaskActions::class)->retry($older);

    expect($older->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($repository->fresh()->setup_task_id)->toBe($older->id)
        ->and($repository->fresh()->setup_status)->toBe('pending');
    Queue::assertPushed(SetupYakJob::class, 1);
});

test('the next setup gets the last successful report, its commands and later failures of the repository itself', function () {
    $repository = Repository::factory()->create(['slug' => 'example/app']);
    tasksG4QueuedSetup('success', ['result_summary' => 'Too old to matter']);
    $success = tasksG4QueuedSetup('success', ['result_summary' => 'Installed php8.5-intl with apt']);
    foreach ([['⚡ Start DBs → exit 0', 'docker compose up -d', 0], ['⚡ Try npm → exit 1', 'npm ci --wrong-flag', 1], ['Sandbox created', null, 0]] as [$message, $command, $exit]) {
        TaskLog::create(['yak_task_id' => $success->id, 'level' => 'info', 'message' => $message, 'metadata' => $command === null ? null : ['input' => ['command' => $command], 'exit_code' => $exit], 'created_at' => now()]);
    }
    tasksG4QueuedSetup('failed', ['error_log' => '.yak/setup.sh failed (exit 1): missing NODE_AUTH_TOKEN']);
    tasksG4QueuedSetup('failed', ['error_log' => 'The Claude account has reached its usage limit']);
    $current = tasksG4QueuedSetup('pending');

    expect(app(SetupHistory::class)->before($repository, $current))->toBe([
        'report' => 'Installed php8.5-intl with apt',
        'steps' => ['docker compose up -d'],
        'failures' => ['.yak/setup.sh failed (exit 1): missing NODE_AUTH_TOKEN'],
    ]);
});

test('a newer successful setup is handed over when an older one is retried', function () {
    $repository = Repository::factory()->create(['slug' => 'example/app']);
    $older = tasksG4QueuedSetup('failed');
    tasksG4QueuedSetup('success', ['result_summary' => 'Newer report']);

    expect(app(SetupHistory::class)->before($repository, $older)['report'])->toBe('Newer report');
});

test('there is no history for a first setup or after unrelated failures only', function () {
    $repository = Repository::factory()->create(['slug' => 'example/app']);
    tasksG4QueuedSetup('failed', ['error_log' => 'Sandbox task-1 did not become ready within 60s']);

    expect(app(SetupHistory::class)->before($repository, tasksG4QueuedSetup('pending')))->toBeNull();
});

test('the first setup prompt names the repository and its steps, without a manifest or history', function () {
    $task = YakTask::factory()->make(['mode' => TaskMode::Setup, 'repo' => 'test-repo']);

    expect(YakPromptBuilder::taskPrompt($task, ['repo_name' => 'My Project']))
        ->toContain('My Project')
        ->toContain('Set up the development environment')
        ->toContain('docker-compose up -d')
        ->toContain('Install dependencies')
        ->toContain('Run database migrations')
        ->toContain('Do NOT make any code changes')
        ->not->toContain('This repository already has a preview manifest')
        ->and(YakPromptBuilder::setupPrompt('My Project'))->not->toContain('What earlier setups of this repository did');
});

test('a repeated setup prompt carries the preview manifest verbatim and what earlier setups did', function () {
    $refresh = "cd /workspace && sed -i 's|^APP_ENV=.*|APP_ENV=preview|' .env && npm run build";

    $prompt = YakPromptBuilder::setupPrompt('My Project', ['port' => 8090, 'checkout_refresh' => $refresh], [
        'report' => 'Installed php8.5-intl with apt',
        'steps' => ['docker compose up -d'],
        'failures' => ['.yak/setup.sh failed (exit 1): missing NODE_AUTH_TOKEN'],
    ]);

    expect($prompt)
        ->toContain('This repository already has a preview manifest')
        ->toContain(json_encode($refresh, JSON_UNESCAPED_SLASHES))
        ->toContain('"port": 8090')
        ->toContain('What earlier setups of this repository did')
        ->toContain('Installed php8.5-intl with apt')
        ->toContain("```bash\ndocker compose up -d\n")
        ->toContain('- .yak/setup.sh failed (exit 1): missing NODE_AUTH_TOKEN');
});
