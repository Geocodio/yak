<?php

use App\Enums\TaskMode;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
});

it('creates a task in the default repository and dispatches the job of its mode', function (bool $research, TaskMode $mode, string $job) {
    $owner = User::factory()->create(['name' => 'Repo Owner']);
    Repository::factory()->create(['slug' => 'other']);
    Repository::factory()->default()->create(['slug' => 'main-app', 'name' => 'Main App', 'default_responsible_user_id' => $owner->id]);

    $this->artisan('yak:run', ['id' => 'CLI-1', 'description' => 'Fix the login bug', '--context' => '{"file": "app.php"}', '--research' => $research])
        ->expectsOutputToContain('dispatched for Main App.')
        ->assertSuccessful();

    $task = YakTask::sole();
    expect($task->only(['external_id', 'mode', 'description', 'context', 'repo', 'source', 'responsible_name']))->toBe([
        'external_id' => 'CLI-1', 'mode' => $mode, 'description' => 'Fix the login bug', 'context' => '{"file": "app.php"}',
        'repo' => 'main-app', 'source' => 'cli', 'responsible_name' => 'Repo Owner',
    ])->and($task->dispatched_at)->not->toBeNull();
    $this->assertDatabaseHas('task_logs', ['yak_task_id' => $task->id, 'message' => 'Task created']);
    Queue::assertPushed($job, fn ($pushed): bool => $pushed->task->is($task) && $pushed->connection !== 'sync');
    expect(Queue::pushedJobs())->toHaveCount(1);
})->with([
    'a fix' => [false, TaskMode::Fix, RunYakJob::class],
    'research' => [true, TaskMode::Research, ResearchYakJob::class],
]);

it('works in the repository given with --repo', function () {
    Repository::factory()->default()->create();
    Repository::factory()->create(['slug' => 'my-repo']);

    $this->artisan('yak:run', ['id' => 'CLI-2', 'description' => 'Fix something', '--repo' => 'my-repo'])->assertSuccessful();

    expect(YakTask::sole()->repo)->toBe('my-repo');
});

it('runs the job in this process with --sync', function () {
    Repository::factory()->default()->create();

    $this->artisan('yak:run', ['id' => 'CLI-3', 'description' => 'Fix now', '--sync' => true])
        ->expectsOutputToContain('synchronously')
        ->assertSuccessful();

    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job): bool => $job->connection === 'sync');
});

it('fails and creates nothing without a repository to work in', function (array $options, string $message) {
    Repository::factory()->create();

    $this->artisan('yak:run', ['id' => 'CLI-4', 'description' => 'Fix something', ...$options])
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'an unknown --repo' => [['--repo' => 'nonexistent'], "Repository 'nonexistent' not found."],
    'no default repository' => [[], 'No default repository configured.'],
]);
