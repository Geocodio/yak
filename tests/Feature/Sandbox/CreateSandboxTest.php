<?php

use App\Exceptions\SandboxCommandFailed;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config([
        'yak.sandbox.base_version' => 2,
        'yak.sandbox.docker_config_source' => '/nonexistent',
        'yak.mcp_config_path' => null,
        'yak.agent_passthrough_env' => '',
    ]);
});

afterEach(function () {
    if (isset($this->hostBase)) {
        app()->setBasePath($this->originalBase);
        File::deleteDirectory($this->hostBase);
    }
    putenv('YAK_TEST_TOKEN');
    putenv('YAK_TEST_OTHER');
});

/**
 * An Incus on which the sandbox of a task comes up at once. A key of `$answers` is a part of a command.
 *
 * @param  array<string, Closure>  $answers
 * @return ArrayObject<int, string> every command so far, without quotes
 */
function creationIncus(array $answers = []): ArrayObject
{
    $log = new ArrayObject;
    Process::fake(function ($process) use ($log, $answers) {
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

/** @return array{YakTask, Repository} */
function taskWithTemplate(): array
{
    $repository = Repository::factory()->create(['slug' => 'demo', 'sandbox_snapshot' => 'yak-tpl-demo/ready', 'sandbox_base_version' => 2]);

    return [YakTask::factory()->create(['repo' => 'demo']), $repository];
}

/** Moves the app into an empty folder, so a test decides which yak-browser build the host has. */
function hostWithBrowserBuild(?string $contents): string
{
    test()->originalBase = base_path();
    test()->hostBase = sys_get_temp_dir() . '/yak-base-' . bin2hex(random_bytes(4));
    $bundle = test()->hostBase . '/sandbox-tools/yak-browser/dist/yak-browser.js';
    File::makeDirectory(dirname($bundle), recursive: true);
    if ($contents !== null) {
        File::put($bundle, $contents);
    }
    app()->setBasePath(test()->hostBase);

    return $bundle;
}

it('makes the sandbox of a task with these commands', function () {
    [$task, $repository] = taskWithTemplate();
    config(['yak.agent_passthrough_env' => 'YAK_TEST_TOKEN, YAK_TEST_OTHER,YAK_TEST_UNSET,']);
    putenv('YAK_TEST_TOKEN=secret');
    putenv('YAK_TEST_OTHER=two words');
    $bundle = hostWithBrowserBuild('bundle');
    $log = creationIncus();

    $name = app(IncusSandboxManager::class)->create($task, $repository);

    $sudo = "incus exec {$name} -- sudo -u yak --preserve-env=YAK_TEST_TOKEN,YAK_TEST_OTHER,YAK_TEST_UNSET -H bash -c";

    expect($name)->toBe("task-{$task->id}")
        ->and($task->fresh()->sandbox_host)->toBe('local')
        ->and($log->getArrayCopy())->toBe([
            "incus info {$name}",
            "incus copy yak-tpl-demo/ready {$name}",
            "incus config set {$name} limits.cpu=4 limits.memory=8GB",
            "incus config device set {$name} root size=30GB 2>/dev/null",
            "incus config set {$name} environment.YAK_TEST_TOKEN=secret",
            "incus config set {$name} environment.YAK_TEST_OTHER=two words",
            "incus start {$name}",
            "incus exec {$name} -- systemctl is-system-running 2>/dev/null",
            "incus exec {$name} -- docker info 2>/dev/null",
            "{$sudo} sha256sum /usr/local/bin/yak-browser 2>/dev/null",
            "incus file push {$bundle} {$name}/usr/local/bin/yak-browser",
            "incus exec {$name} -- bash -c chmod +x /usr/local/bin/yak-browser",
            "incus exec {$name} -- bash -c chown -R yak:yak \\/workspace\\",
            "{$sudo} mkdir -p \\/home/yak/.config/git\\ && printf \\%s\n\\ \\# Managed by Yak - do not edit.\\ \\# Yak collects these out-of-band and attaches them to the PR.\\ \\.yak-artifacts/\\ > \\/home/yak/.config/git/ignore\\",
        ]);
});

it('replaces a leftover sandbox of the same name before the copy', function () {
    [$task, $repository] = taskWithTemplate();
    $log = creationIncus(['incus info' => fn () => Process::result()]);

    app(IncusSandboxManager::class)->create($task, $repository);

    expect(array_slice($log->getArrayCopy(), 0, 3))->toBe([
        "incus info task-{$task->id}",
        "incus delete task-{$task->id} --force 2>/dev/null",
        "incus copy yak-tpl-demo/ready task-{$task->id}",
    ]);
});

it('destroys the sandbox when the start fails', function () {
    [$task, $repository] = taskWithTemplate();
    $log = creationIncus(['incus start' => fn () => Process::result(errorOutput: 'no memory', exitCode: 1)]);

    expect(fn () => app(IncusSandboxManager::class)->create($task, $repository))
        ->toThrow(RuntimeException::class, "Incus command failed: incus start task-{$task->id}\nno memory");

    expect(last($log->getArrayCopy()))->toBe("incus delete task-{$task->id} --force 2>/dev/null");
});

it('gives a sandbox the registry login and the MCP config, unless it is limited', function (bool $isLimited) {
    [$task, $repository] = taskWithTemplate();
    $host = (string) tempnam(sys_get_temp_dir(), 'yak-host-');
    file_put_contents($host, '{"mcpServers":{}}');
    config(['yak.sandbox.docker_config_source' => $host, 'yak.mcp_config_path' => $host, 'yak.agent_passthrough_env' => 'YAK_TEST_TOKEN']);
    putenv('YAK_TEST_TOKEN=secret');
    $log = creationIncus();

    try {
        $name = app(IncusSandboxManager::class)->create($task, $repository, $isLimited);
    } finally {
        unlink($host);
    }

    $commands = $log->getArrayCopy();
    $private = array_values(array_filter($commands, fn (string $command): bool => preg_match('#\.docker|mcp-config|YAK_TEST_TOKEN=#', $command) === 1));

    if (! $isLimited) {
        expect($private)->toBe([
            "incus config set {$name} environment.YAK_TEST_TOKEN=secret",
            "incus file push {$host} {$name}/home/yak/mcp-config.json",
            "incus exec {$name} -- bash -c chown yak:yak /home/yak/mcp-config.json && chmod 600 /home/yak/mcp-config.json",
            "incus exec {$name} -- bash -c mkdir -p /home/yak/.docker",
            "incus file push {$host} {$name}/home/yak/.docker/config.json",
            "incus exec {$name} -- bash -c chown -R yak:yak /home/yak/.docker && chmod 600 /home/yak/.docker/config.json",
        ]);

        return;
    }

    expect($private)->toBe([
        "incus file delete {$name}/home/yak/mcp-config.json",
        "incus file delete {$name}/home/yak/.docker/config.json",
    ])
        ->and($commands)->toContain("incus config unset {$name} environment.YAK_TEST_TOKEN")
        ->and(array_search("incus file delete {$name}/home/yak/.docker/config.json", $commands))->toBeLessThan(array_search("incus start {$name}", $commands));
})->with(['open' => false, 'limited' => true]);

it('accepts only an unset variable or a missing file as already removed', function (string $part, string $answer, bool $isAccepted) {
    config(['yak.agent_passthrough_env' => 'YAK_TEST_TOKEN']);
    creationIncus([$part => fn () => Process::result(errorOutput: $answer, exitCode: 1)]);
    $remove = fn () => app(IncusSandboxManager::class)->removePrivateAccess('task-1');

    $isAccepted
        ? expect($remove)->not->toThrow(SandboxCommandFailed::class)
        : expect($remove)->toThrow(SandboxCommandFailed::class);
})->with([
    'variable not set' => ['config unset', 'Error: The key is not currently set', true],
    'variable, other error' => ['config unset', 'Error: Instance not found', false],
    'file missing' => ['file delete', 'Error: file does not exist', true],
    'file, other error' => ['file delete', 'Error: Instance not found', false],
]);

it('updates yak-browser when the host has another build, and goes on when it cannot', function (string $case) {
    $bundle = hostWithBrowserBuild($case === 'no build on the host' ? null : 'bundle');
    $log = creationIncus([
        'sha256sum' => fn () => Process::result($case === 'same build' ? hash('sha256', 'bundle') . '  /usr/local/bin/yak-browser' : 'other'),
        ...($case === 'push fails' ? ['file push' => fn () => Process::result(errorOutput: 'blip', exitCode: 1)] : []),
    ]);
    Log::shouldReceive('channel')->andReturnSelf();
    $warnings = [];
    Log::shouldReceive('warning')->andReturnUsing(function (string $message) use (&$warnings): void {
        $warnings[] = $message;
    });

    app(IncusSandboxManager::class)->pushYakBrowser('task-1');

    $check = 'incus exec task-1 -- sudo -u yak -H bash -c sha256sum /usr/local/bin/yak-browser 2>/dev/null';
    $push = "incus file push {$bundle} task-1/usr/local/bin/yak-browser";

    expect($log->getArrayCopy())->toBe(match ($case) {
        'other build' => [$check, $push, 'incus exec task-1 -- bash -c chmod +x /usr/local/bin/yak-browser'],
        'same build' => [$check],
        'no build on the host' => [],
        'push fails' => [$check, $push],
    })->and($warnings)->toBe(match ($case) {
        'no build on the host' => ['yak-browser bundle missing on host; sandbox will use baked fallback'],
        'push fails' => ['yak-browser hot-update failed; sandbox will use baked fallback'],
        default => [],
    });
})->with(['other build', 'same build', 'no build on the host', 'push fails']);
