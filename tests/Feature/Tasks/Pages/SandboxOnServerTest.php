<?php

use App\Console\Commands\DrainForDeployCommand;
use App\Contracts\AgentRunner;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Tasks\TaskActions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    reachableServer('runner-1');
    Process::fake(['*' => Process::result()]);
});

function tasksG6RunningOnRunner(array $attributes = []): YakTask
{
    return YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'runner-1', ...$attributes]);
}

/** The delete a sandbox on a runner gets, and never the one for the plain name. */
function tasksG6DeletedOnRunner(YakTask $task): void
{
    Process::assertRan("incus delete runner-1:task-{$task->id} --force 2>/dev/null");
    Process::assertNotRan("incus delete task-{$task->id} --force 2>/dev/null");
}

it('deletes the sandbox on its server', function (Closure $end, array $attributes = ['thread_id' => null]): void {
    Repository::factory()->create(['slug' => 'Acme/old', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'Acme/widgets', 'is_active' => true]);
    $task = tasksG6RunningOnRunner(['repo' => 'Acme/old', 'pr_url' => null, 'updated_at' => now()->subMinutes(30), ...$attributes]);

    $end($task);

    tasksG6DeletedOnRunner($task);
})->with([
    'a job fails' => [fn (YakTask $task) => (new SetupYakJob($task))->failed(new RuntimeException('timeout'))],
    'the reaper fails it' => [fn (YakTask $task) => test()->artisan('yak:reap-orphaned-tasks', ['--minutes' => 15])->assertSuccessful()],
    'a deploy drain fails it' => [fn (YakTask $task) => (new ReflectionMethod(DrainForDeployCommand::class, 'failStraggler'))->invoke(app(DrainForDeployCommand::class), $task, app(IncusSandboxManager::class), 'drain')],
    'a person cancels it' => [fn (YakTask $task) => app(TaskActions::class)->cancel($task, null, isQuiet: true), []],
    'a person moves it' => [function (YakTask $task): void {
        $task->update(['mode' => TaskMode::Fix]);
        app(TaskActions::class)->reroute($task, 'Acme/widgets');
    }, []],
]);

it('deletes the sandbox on its server when a review fails', function (): void {
    Repository::factory()->create(['slug' => 'acme/widgets', 'pr_review_enabled' => true]);
    $task = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/widgets', 'context' => json_encode(['pr_number' => 1])]);
    $sandbox = Mockery::mock(IncusSandboxManager::class)->makePartial();
    $sandbox->shouldReceive('create')->andReturn("runner-1:task-{$task->id}");
    $sandbox->shouldReceive('injectGitCredentials')->andThrow(new RuntimeException('git failed'));
    app()->instance(IncusSandboxManager::class, $sandbox);

    (new RunYakReviewJob($task))->handle(Mockery::mock(AgentRunner::class));

    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    tasksG6DeletedOnRunner($task);
});

it('waits only a moment for the delete on a paused server', function (): void {
    $task = tasksG6RunningOnRunner();
    app(SandboxServers::class)->pause('runner-1');

    app(TaskActions::class)->cancel($task, null, isQuiet: true);

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled);
    Process::assertRan(fn ($process): bool => $process->command === "incus delete runner-1:task-{$task->id} --force 2>/dev/null" && $process->timeout === 10);
});
