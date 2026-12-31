<?php

use App\Enums\GitHubVisibility;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxNotCreated;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\Repository;
use App\Models\SandboxTemplateCopy;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\TemplateCopies;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;

beforeEach(function () {
    reachableServer('runner-1');
    config([
        'yak.sandbox.base_version' => 2,
        'yak.sandbox.base_extras_hash' => '',
        'yak.agent_passthrough_env' => 'YAK_TEST_TOKEN',
    ]);
    putenv('YAK_TEST_TOKEN=secret');
});

afterEach(fn () => putenv('YAK_TEST_TOKEN'));

/** @return array{YakTask, Repository} a task and a repository with a template that runner-1 holds */
function runnerTask(): array
{
    $repository = Repository::factory()->create(['slug' => 'demo', 'sandbox_snapshot' => 'yak-tpl-demo/ready-v1', 'sandbox_base_version' => 2]);
    runnerCopy($repository, 1);

    return [YakTask::factory()->create(['repo' => 'demo']), $repository];
}

function runnerCopy(Repository $repository, int $version): void
{
    SandboxTemplateCopy::factory()->ready()->create([
        'repository_id' => $repository->id,
        'source' => "yak-tpl-demo/ready-v{$version}",
        'container' => "yak-tpl-demo-r{$repository->id}-v{$version}",
    ]);
}

/**
 * @param  array<string, Closure>  $answers  keyed by a part of the command
 * @return ArrayObject<int, string> every command so far, without quotes
 */
function runnerIncus(array $answers = []): ArrayObject
{
    $log = new ArrayObject;
    Process::fake(function (PendingProcess $process) use ($log, $answers) {
        $command = str_replace("'", '', is_array($process->command) ? implode(' ', $process->command) : $process->command);
        $log[] = $command;

        foreach ($answers as $part => $answer) {
            if (str_contains($command, $part)) {
                return $answer($process);
            }
        }

        return match (true) {
            str_starts_with($command, 'incus info') => Process::result(exitCode: 1),
            str_contains($command, 'is-system-running') => Process::result('running'),
            default => Process::result(),
        };
    });

    return $log;
}

/** The commands of a log that hold one of these parts. */
function commandsHolding(ArrayObject $log, string ...$parts): array
{
    return array_values(array_filter($log->getArrayCopy(), fn (string $command): bool => Str::contains($command, $parts)));
}

function incusHang(): Closure
{
    return fn () => throw new ProcessTimedOutException(
        new SymfonyTimeout((new SymfonyProcess(['incus']))->setTimeout(1), SymfonyTimeout::TYPE_GENERAL),
        new ProcessResult(new SymfonyProcess(['incus'])),
    );
}

function incusError(string $text = 'bad value secret'): Closure
{
    return fn () => Process::result(errorOutput: $text, exitCode: 1);
}

function runnerError(Repository $repository, YakTask $task, string $server = 'runner-1'): Throwable
{
    try {
        app(IncusSandboxManager::class)->create($task, $repository, false, $server);
    } catch (Throwable $exception) {
        return $exception;
    }

    throw new RuntimeException('The sandbox was made.');
}

it('clones from the copy of a runner and names the sandbox there in every command', function () {
    [$task, $repository] = runnerTask();
    $log = runnerIncus();

    $name = app(IncusSandboxManager::class)->create($task, $repository, false, 'runner-1');

    expect($name)->toBe("runner-1:task-{$task->id}")
        ->and($task->fresh()->sandbox_host)->toBe('runner-1')
        ->and($log->getArrayCopy())->toContain("incus copy runner-1:yak-tpl-demo-r{$repository->id}-v1/ready {$name}", "incus start {$name}")
        ->and(array_filter($log->getArrayCopy(), fn (string $command): bool => ! str_contains($command, $name)))->toBe([]);
});

it('copies nothing to a runner without a usable copy', function () {
    [$task, $repository] = runnerTask();
    SandboxTemplateCopy::query()->delete();
    $log = runnerIncus();

    expect(fn () => app(IncusSandboxManager::class)->create($task, $repository, false, 'runner-1'))
        ->toThrow(SandboxCommandFailed::class, 'No template copy of demo is ready on runner-1.');

    expect(commandsHolding($log, 'incus copy'))->toBe([]);
});

it('starts no command for a sandbox on a server that does not answer', function () {
    [$task, $repository] = runnerTask();
    Process::fake();
    $manager = app(IncusSandboxManager::class);

    expect(fn () => $manager->create($task, $repository, false, 'runner-9'))->toThrow(SandboxServerUnreachable::class)
        ->and($manager->containerExists('runner-9:task-1'))->toBeFalse();

    $manager->destroy('runner-9:task-1');

    Process::assertNothingRan();
    expect($task->fresh()->sandbox_host)->toBeNull();
});

it('destroys a sandbox on its server and waits only briefly for a paused one', function (bool $isPaused, int $limit) {
    $isPaused && Cache::put('sandbox-server-paused:runner-1', true, 60);
    Process::fake();

    app(IncusSandboxManager::class)->destroy('runner-1:task-55');

    Process::assertRan(fn ($process): bool => $process->command === 'incus delete runner-1:task-55 --force 2>/dev/null' && $process->timeout === $limit);
})->with(['in use' => [false, 300], 'paused' => [true, 10]]);

it('destroys the sandbox when its copy is revoked or replaced while Incus clones it', function (string $change, string $message) {
    [$task, $repository] = runnerTask();
    $log = runnerIncus(['incus copy' => function () use ($repository, $change) {
        if ($change === 'revoked') {
            app(TemplateCopies::class)->revoke($repository);
        } else {
            Repository::query()->whereKey($repository->id)->update(['sandbox_snapshot' => 'yak-tpl-demo/ready-v2']);
            runnerCopy($repository, 2);
        }

        return Process::result();
    }]);

    $exception = runnerError($repository, $task);

    expect($exception)->toBeInstanceOf(SandboxNotCreated::class)
        ->and($exception->getMessage())->toBe($message)
        ->and($exception->isServerFault)->toBeFalse()
        ->and(commandsHolding($log, 'incus delete'))->toContain("incus delete runner-1:task-{$task->id} --force 2>/dev/null")
        ->and(commandsHolding($log, 'incus start', 'environment.'))->toBe([]);
})->with([
    'revoked' => ['revoked', 'No template copy of demo is ready on runner-1.'],
    'replaced' => ['replaced', 'The template copy on runner-1 changed during the clone.'],
]);

it('gives no private access on a runner to a repository that is public now', function (bool $duringCopy) {
    [$task, $repository] = runnerTask();
    $publish = fn () => Repository::query()->whereKey($repository->id)->update(['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => true]);
    $duringCopy || $publish();
    $log = runnerIncus($duringCopy ? ['incus copy' => function () use ($publish) {
        $publish();

        return Process::result();
    }] : []);

    $exception = runnerError($repository, $task);

    expect($exception)->toBeInstanceOf(SandboxNotCreated::class)
        ->and($exception->getMessage())->toBe('demo is public now, so it gets no sandbox with private access.')
        ->and($exception->isServerFault)->toBeFalse()
        ->and(commandsHolding($log, 'incus start', 'environment.'))->toBe([]);
})->with(['before the copy' => false, 'during the copy' => true]);

it('keeps what Incus wrote on a runner out of the error and cuts it short', function (string $failing) {
    [$task, $repository] = runnerTask();
    runnerIncus([$failing => incusError(str_repeat('x', 50_000))]);
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        if ($message->message === 'Could not make a sandbox') {
            $logged[] = strlen($message->context['error']);
        }
    });

    $exception = runnerError($repository, $task);

    expect($exception->getMessage())->toBe('The sandbox could not be made on runner-1.')
        ->and($exception->getPrevious()?->getMessage())->toStartWith("Incus command failed: {$failing}")->toContain('xxx')
        ->and(substr_count((string) $exception->getPrevious()?->getMessage(), 'x'))->toBeBetween(10_000, 10_010)
        ->and($logged)->toBe([10_000]);
})->with(['incus copy', 'incus start']);

it('names only the variable and the place when setting it fails or hangs', function (string $server, Closure $failure, bool $isTimeout) {
    [$task, $repository] = runnerTask();
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message . json_encode($message->context);
    });
    $log = runnerIncus(['environment.YAK_TEST_TOKEN' => $failure]);

    $exception = runnerError($repository, $task, $server);
    $chain = '';
    for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
        $chain .= $current->getMessage() . "\n";
    }
    $place = $server === 'local' ? "task-{$task->id}" : $server;

    expect($exception)->toBeInstanceOf(SandboxNotCreated::class)
        ->and($exception->isTimeout)->toBe($isTimeout)
        ->and($exception->isServerFault)->toBeTrue()
        ->and($chain)->toContain('YAK_TEST_TOKEN', $place, $isTimeout ? 'reached its time limit' : 'failed')
        ->not->toContain('secret')
        ->and($chain)->not->toContain('config set')
        ->and(implode("\n", $logged))->not->toContain('secret')
        // A sandbox on the main server is always removed; a runner that hangs gets no second command.
        ->and(count(commandsHolding($log, 'incus delete')))->toBe($server !== 'local' && $isTimeout ? 0 : 1);
})->with(['local', 'runner-1'])->with([
    'failing' => [incusError(), false],
    'hanging' => [incusHang(), true],
]);

it('wraps a hang and sends no delete to a server that hangs', function (string $part) {
    [$task, $repository] = runnerTask();
    $log = runnerIncus([$part => incusHang()]);

    $exception = runnerError($repository, $task);

    expect($exception)->toBeInstanceOf(SandboxNotCreated::class)
        ->and($exception->isTimeout)->toBeTrue()
        ->and(commandsHolding($log, 'incus delete'))->toBe([]);
})->with(['incus info', 'incus copy', 'incus start']);

it('removes the half copy a failed copy or start left, and keeps the error when that delete hangs', function (string $part) {
    [$task, $repository] = runnerTask();
    $log = runnerIncus([$part => incusError(), 'incus delete' => incusHang()]);

    $exception = runnerError($repository, $task);

    expect($exception)->toBeInstanceOf(SandboxNotCreated::class)
        ->and($exception->isTimeout)->toBeFalse()
        ->and($exception->getPrevious()?->getMessage())->toContain("Incus command failed: {$part}")
        ->and(commandsHolding($log, 'incus delete'))->toBe(["incus delete runner-1:task-{$task->id} --force 2>/dev/null"]);
})->with(['incus copy', 'incus start']);
