<?php

use App\Console\Commands\DrainForDeployCommand;
use App\Enums\TaskStatus;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Tasks\TaskActions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    reachableServer('runner-1');
    Process::fake(['*' => Process::result()]);
});

/** The delete a sandbox on a runner gets, and never the one for the plain name. */
function assertDeletedOnRunner(int $taskId): void
{
    Process::assertRan("incus delete runner-1:task-{$taskId} --force 2>/dev/null");
    Process::assertNotRan("incus delete task-{$taskId} --force 2>/dev/null");
}

it('deletes the sandbox on its server when a job fails', function (): void {
    Repository::factory()->create(['slug' => 'acme/widgets']);
    $task = YakTask::factory()->create(['repo' => 'acme/widgets', 'status' => TaskStatus::Running, 'sandbox_host' => 'runner-1']);

    (new SetupYakJob($task))->failed(new RuntimeException('timeout'));

    assertDeletedOnRunner($task->id);
});

it('deletes the sandbox on its server when the reaper fails a task', function (): void {
    $task = YakTask::factory()->running()->create(['thread_id' => null, 'sandbox_host' => 'runner-1', 'updated_at' => now()->subMinutes(30)]);

    $this->artisan('yak:reap-orphaned-tasks', ['--minutes' => 15])->assertSuccessful();

    assertDeletedOnRunner($task->id);
});

it('deletes the sandbox on its server when a deploy drain fails a task', function (): void {
    $task = YakTask::factory()->running()->create(['sandbox_host' => 'runner-1']);
    $method = new ReflectionMethod(DrainForDeployCommand::class, 'failStraggler');

    $method->invoke(app(DrainForDeployCommand::class), $task, app(IncusSandboxManager::class), 'drain');

    assertDeletedOnRunner($task->id);
});

it('deletes the sandbox on its server when a task is cancelled', function (): void {
    $task = YakTask::factory()->running()->create(['sandbox_host' => 'runner-1']);

    app(TaskActions::class)->cancel($task, null, isQuiet: true);

    assertDeletedOnRunner($task->id);
});

it('deletes the sandbox on its server when a running task is rerouted', function (): void {
    Repository::factory()->create(['slug' => 'Acme/widgets', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'Acme/old', 'is_active' => true]);
    $task = YakTask::factory()->running()->create(['repo' => 'Acme/old', 'pr_url' => null, 'sandbox_host' => 'runner-1']);

    app(TaskActions::class)->reroute($task->fresh(), 'Acme/widgets');

    assertDeletedOnRunner($task->id);
});
