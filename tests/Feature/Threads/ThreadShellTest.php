<?php

use App\Contracts\SandboxShell;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadShell;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\ShellSandboxManager;

beforeEach(function () {
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
});

it('runs a command through the thread sandbox and ignores the container name', function () {
    $this->sandboxes->queueExecResult(Process::result('clean'));

    $result = ThreadShell::for($this->thread)->run('ignored', 'git status');

    expect(trim($result->output()))->toBe('clean')
        ->and($this->sandboxes->calls[0]['arguments']['command'])->toBe(['bash', '-lc', 'git status']);
});

it('passes the caller\'s timeout to the sandbox, and none when the caller gives none', function () {
    $this->sandboxes->queueExecResult(Process::result(''));
    $this->sandboxes->queueExecResult(Process::result(''));
    $shell = ThreadShell::for($this->thread);

    $shell->run('ignored', 'git rev-parse HEAD', timeout: 10);
    $shell->run('ignored', 'git status');

    expect($this->sandboxes->calls[0]['arguments']['timeout'])->toBe(10)
        ->and($this->sandboxes->calls[1]['arguments']['timeout'])->toBeNull();
});

it('maps the exit code of test -e to fileExists', function () {
    $this->sandboxes->queueExecResult(Process::result('', '', 0));
    $this->sandboxes->queueExecResult(Process::result('', '', 1));
    $shell = ThreadShell::for($this->thread);

    expect($shell->fileExists('x', '/a'))->toBeTrue()
        ->and($shell->fileExists('x', '/b'))->toBeFalse();
});

it('pulls a file by reading it as base64', function () {
    $this->sandboxes->queueExecResult(Process::result("5\n/tmp/yak-pull.abc"));
    $this->sandboxes->queueExecResult(Process::result(base64_encode('hello')));
    $local = tempnam(sys_get_temp_dir(), 'shell');

    ThreadShell::for($this->thread)->pullFile('x', '/workspace/a.txt', $local);

    expect(file_get_contents($local))->toBe('hello');
    unlink($local);
});

it('pulls a large file in bounded chunks instead of one read', function () {
    $chunk = str_repeat('a', 3 * 1024 * 1024);
    $this->sandboxes->queueExecResult(Process::result((strlen($chunk) + 4) . "\n/tmp/yak-pull.abc"));
    $this->sandboxes->queueExecResult(Process::result(base64_encode($chunk)));
    $this->sandboxes->queueExecResult(Process::result(base64_encode('tail')));
    $local = tempnam(sys_get_temp_dir(), 'shell');

    ThreadShell::for($this->thread)->pullFile('x', '/workspace/big.bin', $local);

    expect(filesize($local))->toBe(strlen($chunk) + 4)
        ->and($this->sandboxes->calls)->toHaveCount(4)
        ->and($this->sandboxes->calls[2]['arguments']['command'][2])->toContain('skip=1');
    unlink($local);
});

it('pulls a directory by archiving it in the sandbox and unpacking locally', function () {
    $source = sys_get_temp_dir() . '/shell-src-' . uniqid();
    mkdir("{$source}/.yak-artifacts", recursive: true);
    file_put_contents("{$source}/.yak-artifacts/shot.png", 'png-bytes');
    $tarball = tempnam(sys_get_temp_dir(), 'shell');
    Process::run(['tar', '-cf', $tarball, '-C', $source, '.yak-artifacts']);
    $destination = sys_get_temp_dir() . '/shell-dst-' . uniqid();

    $this->sandboxes->queueExecResult(Process::result());
    $this->sandboxes->queueExecResult(Process::result(filesize($tarball) . "\n/tmp/yak-pull.abc"));
    $this->sandboxes->queueExecResult(Process::result(base64_encode(file_get_contents($tarball))));

    ThreadShell::for($this->thread)->pullDirectory('x', '/workspace/.yak-artifacts', $destination);

    expect(file_get_contents("{$destination}/.yak-artifacts/shot.png"))->toBe('png-bytes')
        ->and(last($this->sandboxes->calls)['arguments']['command'][2])->toContain('rm -f');
    Process::run(['rm', '-rf', $source, $destination, $tarball]);
});

it('refuses a symlink or non-regular file', function () {
    $this->sandboxes->queueExecResult(Process::result('-1'));
    $local = tempnam(sys_get_temp_dir(), 'shell');

    expect(fn () => ThreadShell::for($this->thread)->pullFile('x', '/workspace/zero', $local))
        ->toThrow(RuntimeException::class, 'not a regular file');
    expect(filesize($local))->toBe(0);
    unlink($local);
});

it('refuses a file over the byte limit before reading it', function () {
    config(['yak.threads.artifact_pull_max_bytes' => 10]);
    $this->sandboxes->queueExecResult(Process::result("11\n/tmp/yak-pull.abc"));
    $local = tempnam(sys_get_temp_dir(), 'shell');

    expect(fn () => ThreadShell::for($this->thread)->pullFile('x', '/workspace/big', $local))
        ->toThrow(RuntimeException::class, 'exceeds the 10 byte limit');
    expect($this->sandboxes->calls)->toHaveCount(2)
        ->and($this->sandboxes->calls[1]['arguments']['command'][2])->toContain("rm -f -- '/tmp/yak-pull.abc'");
    unlink($local);
});

it('stops when a file returns more than its stated size', function () {
    $chunk = base64_encode(str_repeat('a', 3 * 1024 * 1024));
    $this->sandboxes->queueExecResult(Process::result("10\n/tmp/yak-pull.abc"));
    $this->sandboxes->queueExecResult(Process::result($chunk));
    $local = tempnam(sys_get_temp_dir(), 'shell');

    expect(fn () => ThreadShell::for($this->thread)->pullFile('x', '/workspace/grows', $local))
        ->toThrow(RuntimeException::class, 'more than its stated 10 bytes');
    expect($this->sandboxes->calls)->toHaveCount(3);
    unlink($local);
});

it('pushes a file by piping it as base64', function () {
    $local = tempnam(sys_get_temp_dir(), 'shell');
    file_put_contents($local, 'payload');

    ThreadShell::for($this->thread)->pushFile('x', $local, '/home/yak/a/b.txt');

    expect($this->sandboxes->calls[0]['arguments']['stdin'])->toBe(base64_encode('payload'))
        ->and($this->sandboxes->calls[0]['arguments']['command'][2])->toContain('base64 -d');
    unlink($local);
});

it('pushes a file of several megabytes in parts that arrive as the same bytes', function () {
    app()->instance(SandboxManager::class, $sandboxes = new ShellSandboxManager);
    $directory = sys_get_temp_dir() . '/yak-push-' . uniqid();
    $local = tempnam(sys_get_temp_dir(), 'shell');
    file_put_contents($local, random_bytes(7 * 1024 * 1024 + 1));

    ThreadShell::for($this->thread)->pushFile('x', $local, "{$directory}/large.bin");

    expect(md5_file("{$directory}/large.bin"))->toBe(md5_file($local))
        ->and($sandboxes->calls)->toHaveCount(3);
    unlink($local);
    File::deleteDirectory($directory);
});

it('is what the task sandbox and the thread sandbox both implement', function () {
    expect((new ReflectionClass(IncusSandboxManager::class))->implementsInterface(SandboxShell::class))->toBeTrue()
        ->and(ThreadShell::for($this->thread))->toBeInstanceOf(SandboxShell::class);
});

it('opens the file once, checks the opened file and reads the chunks from a private copy', function () {
    $this->sandboxes->queueExecResult(Process::result("5\n/tmp/yak-pull.abc"));
    $this->sandboxes->queueExecResult(Process::result(base64_encode('hello')));
    $local = tempnam(sys_get_temp_dir(), 'shell');

    ThreadShell::for($this->thread)->pullFile('x', '/workspace/.yak-artifacts/shared/a.txt', $local);

    $commands = array_map(fn (array $call): string => $call['arguments']['command'][2], $this->sandboxes->calls);
    expect($commands[0])->toContain('exec 3< "$path"')
        ->toContain('real=$(readlink /proc/$$/fd/3)')
        ->toContain('[ "$real" = "$path" ] && [ -f /proc/$$/fd/3 ]')
        ->toContain('head -c ' . ((int) config('yak.threads.artifact_pull_max_bytes') + 1) . ' <&3')
        ->and($commands[1])->toContain("'/tmp/yak-pull.abc'")->not->toContain('/workspace')
        ->and($commands[2])->toContain('rm -f --');
    unlink($local);
});
