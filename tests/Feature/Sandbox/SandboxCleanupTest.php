<?php

use App\Enums\DeploymentStatus;
use App\Enums\TaskStatus;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * Incus with these `name,status` rows on each server. A server with null rows does not answer the listing.
 *
 * @param  array<string, list<string>|null>  $rows
 * @return ArrayObject<int, string> the name of every deleted container
 */
function cleanupIncus(array $rows, ?string $hangs = null, ?string $breaks = null): ArrayObject
{
    foreach (array_keys($rows) as $server) {
        if ($server !== 'local') {
            reachableServer($server);
        }
    }
    config(['yak.sandbox.servers' => implode(',', array_diff(array_keys($rows), ['local']))]);

    $deleted = new ArrayObject;
    Process::fake(function ($process) use ($rows, $deleted, $hangs, $breaks) {
        // Only the main server runs through a shell, with names that it reads itself.
        $words = is_array($process->command) ? $process->command : explode(' ', $process->command);

        if ($words[1] === 'list') {
            $server = is_array($process->command) ? rtrim($words[2], ':') : 'local';

            return $rows[$server] === null
                ? Process::result('task-9,STOPPED', exitCode: 1)
                : Process::result(implode("\n", $rows[$server]) . "\n");
        }

        $name = $words[2];

        if ($name === $hangs) {
            throw new ProcessTimedOutException(
                new SymfonyTimeout((new SymfonyProcess(['incus']))->setTimeout(1), SymfonyTimeout::TYPE_GENERAL),
                new ProcessResult(new SymfonyProcess(['incus'])),
            );
        }

        if ($name === $breaks) {
            throw new RuntimeException('broken pipe');
        }

        $deleted[] = $name;

        return Process::result();
    });

    return $deleted;
}

function cleanupTask(int $id, TaskStatus $status, ?string $server): void
{
    YakTask::factory()->create(['id' => $id, 'status' => $status, 'sandbox_host' => $server]);
}

it('deletes on the main server what nothing uses any more', function () {
    $repository = Repository::factory()->create();
    foreach ([
        'deploy-running' => DeploymentStatus::Running,
        'deploy-hibernated' => DeploymentStatus::Hibernated,
        'deploy-starting' => DeploymentStatus::Starting,
        'deploy-failed' => DeploymentStatus::Failed,
        'deploy-dead' => DeploymentStatus::Destroyed,
    ] as $name => $status) {
        BranchDeployment::factory()->for($repository)->create(['container_name' => $name, 'status' => $status]);
    }
    cleanupTask(1, TaskStatus::Success, 'local');
    cleanupTask(2, TaskStatus::Failed, null);
    cleanupTask(3, TaskStatus::Expired, 'local');
    cleanupTask(4, TaskStatus::Cancelled, 'local');
    cleanupTask(5, TaskStatus::Running, null);
    cleanupTask(6, TaskStatus::Success, 'local');
    $old = 'script-' . now()->subMinutes(16)->getTimestamp() . '-abcd';
    $edge = 'script-' . now()->subMinutes(15)->getTimestamp() . '-abcd';

    $deleted = cleanupIncus(['local' => [
        'deploy-orphan,STOPPED', 'deploy-running,RUNNING', 'deploy-hibernated,STOPPED', 'deploy-starting,RUNNING', 'deploy-failed,STOPPED', 'deploy-dead,STOPPED',
        'task-1,STOPPED', 'task-2,RUNNING', 'task-3,STOPPED', 'task-4,RUNNING', 'task-5,RUNNING', 'task-6,FROZEN', 'task-99,STOPPED',
        "{$old},RUNNING", "{$edge},RUNNING", 'yak-thread-3,STOPPED', 'yak-base,STOPPED',
    ]]);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(8)
        ->and($deleted->getArrayCopy())->toBe(['deploy-orphan', 'deploy-dead', 'task-1', 'task-2', 'task-3', 'task-4', 'task-99', $old]);
});

it('deletes on a runner only finished sandboxes with exact task names', function () {
    cleanupTask(8, TaskStatus::Running, 'runner-1');
    cleanupTask(7, TaskStatus::Failed, 'runner-1');

    $deleted = cleanupIncus(['local' => [], 'runner-1' => [
        'task-9,STOPPED', 'task-8,RUNNING', 'task-7 , RUNNING', 'task-10,FROZEN', 'deploy-1,STOPPED', 'yak-thread-3,STOPPED',
        'task-11; touch /tmp/x,STOPPED', 'task-12$(id),STOPPED', 'script-1-abcd,STOPPED',
    ]]);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(2)
        ->and($deleted->getArrayCopy())->toBe(['runner-1:task-9', 'runner-1:task-7']);
});

it('sends no command to a runner that is not reachable', function () {
    $deleted = cleanupIncus(['local' => [], 'runner-1' => ['task-9,STOPPED'], 'runner-2' => ['task-10,STOPPED']]);
    unset(app('test.reachable-servers')['broker:host@runner-2']);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(1)
        ->and($deleted->getArrayCopy())->toBe(['runner-1:task-9']);
    Process::assertDidntRun(fn ($process) => str_contains(implode(' ', (array) $process->command), 'runner-2'));
});

it('takes no name with a line break in it from a runner', function () {
    $deleted = cleanupIncus(['local' => [], 'runner-1' => ["\"task-9\n\",STOPPED"]]);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(0)
        ->and($deleted->getArrayCopy())->toBe([]);
});

it('goes on with the next server when a listing or a delete fails', function () {
    Exceptions::fake();
    $deleted = cleanupIncus([
        'local' => null,
        'runner-1' => null,
        'runner-2' => ['task-1,STOPPED', 'task-2,STOPPED', 'task-3,STOPPED'],
        'runner-3' => ['task-4,STOPPED', 'task-5,STOPPED'],
        'runner-4' => ['task-6,STOPPED'],
    ], hangs: 'runner-3:task-4', breaks: 'runner-2:task-2');

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(3)
        ->and($deleted->getArrayCopy())->toBe(['runner-2:task-1', 'runner-2:task-3', 'runner-4:task-6']);
    Exceptions::assertReportedCount(2);
});

it('deletes the sandbox of a task that moved to another server and keeps the current one', function (?string $current, string $leftover) {
    cleanupTask(8, TaskStatus::Running, $current);
    $deleted = cleanupIncus(['local' => ['task-8,RUNNING'], 'runner-1' => ['task-8,RUNNING']]);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(1)
        ->and($deleted->getArrayCopy())->toBe([$leftover]);
})->with([
    'moved to the main server' => ['local', 'runner-1:task-8'],
    'an empty server is the main server' => [null, 'runner-1:task-8'],
    'moved to a runner' => ['runner-1', 'task-8'],
]);

it('keeps a stopped sandbox that a task still makes on that server', function (string $server) {
    cleanupTask(8, TaskStatus::Running, $server);
    cleanupIncus(['local' => [], 'runner-1' => [], $server => ['task-8,STOPPED']]);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(0);
})->with(['local', 'runner-1']);
