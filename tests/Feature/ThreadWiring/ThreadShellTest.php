<?php

use App\Contracts\SandboxShell;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadShell;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\ShellSandboxManager;

beforeEach(function (): void {
    // The shell only reads the id and the sandbox state, so the thread is not saved.
    $this->thread = (new Thread)->forceFill(['id' => 1, 'sandbox_state' => ThreadSandboxState::Running]);
    $this->directory = realpath(sys_get_temp_dir()) . '/yak-shell-' . uniqid();
    mkdir($this->directory);
});

afterEach(fn () => File::deleteDirectory($this->directory));

/** @return list<string> the shell commands that reached the sandbox */
function wiringShellCommands(): array
{
    return array_map(fn (array $call): string => $call['arguments']['command'][2], app(SandboxManager::class)->calls);
}

it('runs commands in the thread sandbox with the timeout of the caller', function (): void {
    $sandboxes = app(SandboxManager::class);
    foreach ([Process::result('clean'), Process::result(''), Process::result('', '', 0), Process::result('', '', 1)] as $result) {
        $sandboxes->queueExecResult($result);
    }
    $shell = ThreadShell::for($this->thread);

    expect(trim($shell->run('ignored', 'git status')->output()))->toBe('clean');
    $shell->run('ignored', 'git rev-parse HEAD', timeout: 10);

    expect($sandboxes->calls[0]['arguments']['command'])->toBe(['bash', '-lc', 'git status'])
        ->and($sandboxes->calls[0]['arguments']['timeout'])->toBeNull()
        ->and($sandboxes->calls[1]['arguments']['timeout'])->toBe(10)
        ->and($shell->fileExists('x', '/a'))->toBeTrue()
        ->and($shell->fileExists('x', '/b'))->toBeFalse()
        ->and($shell)->toBeInstanceOf(SandboxShell::class)
        ->and(is_subclass_of(IncusSandboxManager::class, SandboxShell::class))->toBeTrue();
});

it('pushes a large file in parts that arrive as the same bytes', function (): void {
    app()->instance(SandboxManager::class, new ShellSandboxManager);
    $local = "{$this->directory}/local.bin";
    $remote = "{$this->directory}/remote/large.bin";
    file_put_contents($local, random_bytes(3 * 1024 * 1024 + 1));

    ThreadShell::for($this->thread)->pushFile('x', $local, $remote);

    expect(md5_file($remote))->toBe(md5_file($local))
        ->and(wiringShellCommands())->toHaveCount(2)
        ->and(wiringShellCommands()[0])->toContain('base64 -d >')
        ->and(app(SandboxManager::class)->calls[0]['arguments']['stdin'])->toBe(base64_encode((string) file_get_contents($local, length: 3 * 1024 * 1024)));
});

it('pulls a large file in parts from a private copy that it removes', function (): void {
    app()->instance(SandboxManager::class, new ShellSandboxManager);
    $remote = "{$this->directory}/large.bin";
    $pulled = "{$this->directory}/pulled.bin";
    file_put_contents($remote, random_bytes(3 * 1024 * 1024 + 1));

    ThreadShell::for($this->thread)->pullFile('x', $remote, $pulled);
    $commands = wiringShellCommands();
    preg_match("~'(/tmp/yak-pull\.[^']+)'~", $commands[1], $copy);

    expect(md5_file($pulled))->toBe(md5_file($remote))
        ->and($commands)->toHaveCount(4)
        ->and($commands[1])->not->toContain($remote)
        ->and($commands[2])->toContain('skip=1')
        ->and($commands[3])->toContain('rm -f --')
        ->and(file_exists($copy[1]))->toBeFalse();
});

it('pulls a directory through an archive that it removes', function (): void {
    app()->instance(SandboxManager::class, new ShellSandboxManager);
    mkdir("{$this->directory}/source/.yak-artifacts", recursive: true);
    file_put_contents("{$this->directory}/source/.yak-artifacts/shot.png", 'png-bytes');

    ThreadShell::for($this->thread)->pullDirectory('x', "{$this->directory}/source/.yak-artifacts", "{$this->directory}/destination");
    $commands = wiringShellCommands();
    preg_match("~'(/tmp/yak-pull-[0-9a-f]+\.tar)'~", $commands[0], $archive);

    expect(file_get_contents("{$this->directory}/destination/.yak-artifacts/shot.png"))->toBe('png-bytes')
        ->and(end($commands))->toContain('rm -f')
        ->and(file_exists($archive[1]))->toBeFalse();
});

it('pulls only a regular file without a link in its path and within the byte limit', function (): void {
    app()->instance(SandboxManager::class, new ShellSandboxManager);
    config(['yak.threads.artifact_pull_max_bytes' => 10]);
    mkdir("{$this->directory}/real");
    file_put_contents("{$this->directory}/real/small.txt", 'secret');
    file_put_contents("{$this->directory}/real/big.txt", str_repeat('a', 100));
    symlink("{$this->directory}/real/small.txt", "{$this->directory}/link.txt");
    symlink("{$this->directory}/real", "{$this->directory}/linked");
    $local = "{$this->directory}/local";

    $refused = [
        "{$this->directory}/link.txt" => 'not a regular file',
        "{$this->directory}/linked/small.txt" => 'not a regular file',
        "{$this->directory}/real" => 'not a regular file',
        '/dev/null' => 'not a regular file',
        "{$this->directory}/real/big.txt" => '11 bytes exceeds the 10 byte limit',
    ];

    foreach ($refused as $path => $message) {
        app(SandboxManager::class)->calls = [];
        file_put_contents($local, '');

        expect(fn () => ThreadShell::for($this->thread)->pullFile('x', $path, $local))->toThrow(RuntimeException::class, $message)
            ->and(file_get_contents($local))->toBe('', $path);
    }

    // The file over the limit was copied and removed, and no part of it was read.
    expect(wiringShellCommands())->toHaveCount(2)
        ->and(wiringShellCommands()[1])->toContain('rm -f -- ');
});

it('stops when a file returns more than its stated size', function (): void {
    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result("10\n/tmp/yak-pull.abc"));
    $sandboxes->queueExecResult(Process::result(base64_encode(str_repeat('a', 11))));

    expect(fn () => ThreadShell::for($this->thread)->pullFile('x', '/workspace/grows', "{$this->directory}/local"))
        ->toThrow(RuntimeException::class, 'more than its stated 10 bytes')
        ->and($sandboxes->calls)->toHaveCount(3);
});
