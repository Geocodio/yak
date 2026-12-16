<?php

use App\DataTransferObjects\ApiTestKeyConfig;
use App\Exceptions\TestKeyUnavailable;
use App\Models\Thread;
use App\Services\Threads\Api\ApiTestKey;
use App\Services\Threads\Api\TimeLimit;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->thread = Thread::factory()->create(['sandbox_state' => 'running', 'sandbox_container' => 'yak-thread-1']);
    $this->key = new ApiTestKeyConfig('Admin key', 'php artisan make:key', 'bearer', null);
    $this->absent = Process::result(exitCode: 1);
    $this->exec = fn (): array => array_values(array_filter($this->sandboxes->calls, fn (array $call): bool => $call['operation'] === 'exec'));
});

it('reads a stored key without running the command', function (): void {
    $this->sandboxes->queueExecResult(Process::result('stored-value'));

    expect(app(ApiTestKey::class)->value($this->thread, $this->key))->toBe('stored-value')
        ->and(($this->exec)())->toHaveCount(1);
});

it('runs the command from the workspace and stores the last line through stdin', function (): void {
    foreach ([$this->absent, $this->absent, Process::result("warming up\n\e[32mtest-key-123\e[0m\n"), Process::result()] as $result) {
        $this->sandboxes->queueExecResult($result);
    }

    expect(app(ApiTestKey::class)->value($this->thread, $this->key))->toBe('test-key-123');

    $calls = ($this->exec)();
    expect($calls[2]['arguments']['command'])->toBe(TimeLimit::command(60, ['bash', '-lc', 'php artisan make:key']))
        ->and($calls[2]['arguments']['command'][2])->not->toContain('make:key')
        ->and($calls[2]['arguments']['timeout'])->toBe(65)
        ->and($calls[3]['arguments']['stdin'])->toBe('test-key-123')
        ->and($calls[3]['arguments']['command'][2])->toContain('umask 077')->toContain('mv -f')->not->toContain('test-key-123');
});

it('stores a fixed value without running anything', function (): void {
    foreach ([$this->absent, $this->absent, Process::result()] as $result) {
        $this->sandboxes->queueExecResult($result);
    }

    $key = new ApiTestKeyConfig('Seeded key', null, 'query', 'api_key', 'seeded-key-123');

    expect(app(ApiTestKey::class)->value($this->thread, $key))->toBe('seeded-key-123');

    $calls = ($this->exec)();
    expect($calls)->toHaveCount(3)
        ->and($calls[2]['arguments']['stdin'])->toBe('seeded-key-123')
        ->and($calls[2]['arguments']['command'][2])->toContain('mv -f');
});

it('keeps two keys apart', function (): void {
    $other = new ApiTestKeyConfig('Read key', 'php artisan make:key --read', 'bearer', null);
    foreach ([$this->absent, $this->absent, Process::result('key-one'), Process::result(), $this->absent, $this->absent, Process::result('key-two'), Process::result()] as $result) {
        $this->sandboxes->queueExecResult($result);
    }
    $keys = app(ApiTestKey::class);

    expect($keys->value($this->thread, $this->key))->toBe('key-one')
        ->and($keys->value($this->thread, $other))->toBe('key-two');

    $calls = ($this->exec)();
    expect($calls[0]['arguments']['command'][2])->not->toBe($calls[4]['arguments']['command'][2]);
});

it('refuses output a URL or header cannot hold', function (string $output, string $sentence): void {
    foreach ([$this->absent, $this->absent, Process::result($output)] as $result) {
        $this->sandboxes->queueExecResult($result);
    }

    expect(fn () => app(ApiTestKey::class)->value($this->thread, $this->key))
        ->toThrow(TestKeyUnavailable::class, $sentence);
    expect(($this->exec)())->toHaveCount(3);
})->with([
    'nothing' => ["\n \n", 'The test key could not be made. The command printed nothing.'],
    'inner space' => ['abc def', 'has spaces in it'],
    'control' => ["abc\x01def", 'control characters'],
    'bad utf-8' => ["abc\xff", 'not valid UTF-8'],
    'outside ascii' => ['abcdé', 'The key has characters outside plain ASCII.'],
    'too short' => ['abc', 'The command printed a key shorter than 4 characters.'],
    'too long' => [str_repeat('a', 4097), 'more than 4 KB'],
]);

it('never shows the value in a refusal', function (): void {
    foreach ([$this->absent, $this->absent, Process::result('secret value')] as $result) {
        $this->sandboxes->queueExecResult($result);
    }

    expect(fn () => app(ApiTestKey::class)->value($this->thread, $this->key))
        ->toThrow(fn (TestKeyUnavailable $exception) => expect($exception->getMessage())->not->toContain('secret'));
});

it('shows nothing the failed command printed, whichever stream or trace holds the key', function (string $output, string $errorOutput): void {
    foreach ([$this->absent, $this->absent, Process::result($output, $errorOutput, 3)] as $result) {
        $this->sandboxes->queueExecResult($result);
    }

    expect(fn () => app(ApiTestKey::class)->value($this->thread, $this->key))
        ->toThrow(fn (TestKeyUnavailable $exception) => expect($exception->getMessage())->toBe('The test key could not be made. The command exited with code 3.'));
})->with([
    'only in stderr' => ['', "boom key-abcdef123\n"],
    'only in stdout' => ["key-abcdef123\n", ''],
    'in a set -x trace' => ['', "+ echo key-abcdef123\n+ exit 3\n"],
    'encoded in stderr' => ['', "failed for a2V5LWFiY2RlZjEyMw== and key%2Dabcdef123\n"],
]);

it('says only the exit code when a failed command printed nothing on stderr', function (): void {
    foreach ([$this->absent, $this->absent, Process::result("last words\n", '', 2)] as $result) {
        $this->sandboxes->queueExecResult($result);
    }

    expect(fn () => app(ApiTestKey::class)->value($this->thread, $this->key))
        ->toThrow(TestKeyUnavailable::class, 'The test key could not be made. The command exited with code 2.');
});

it('reads the file inside the lock and does not run the command for the second sender', function (): void {
    $this->sandboxes->queueExecResult($this->absent);
    $this->sandboxes->queueExecResult(Process::result('made-by-the-other'));

    expect(app(ApiTestKey::class)->value($this->thread, $this->key))->toBe('made-by-the-other')
        ->and(($this->exec)())->toHaveCount(2);
});

it('treats an empty, invalid or oversized stored file as absent', function (string $stored): void {
    foreach ([Process::result($stored), Process::result($stored), Process::result('fresh'), Process::result()] as $result) {
        $this->sandboxes->queueExecResult($result);
    }

    expect(app(ApiTestKey::class)->value($this->thread, $this->key))->toBe('fresh');
})->with(['empty' => [''], 'spaces' => ['two words'], 'control' => ["a\x01b"], 'oversized' => [str_repeat('a', 4097)]]);

it('says so when the sandbox could not keep the key', function (): void {
    foreach ([$this->absent, $this->absent, Process::result('made'), Process::result('', 'disk full', 1)] as $result) {
        $this->sandboxes->queueExecResult($result);
    }

    expect(fn () => app(ApiTestKey::class)->value($this->thread, $this->key))
        ->toThrow(TestKeyUnavailable::class, 'The test key could not be made. The sandbox could not keep it.');
});

it('does not blame the command when one of its own scripts times out', function (): void {
    $this->sandboxes->queueExecResult(new ProcessTimedOutException(
        Mockery::mock(Symfony\Component\Process\Exception\ProcessTimedOutException::class),
        Process::result(),
    ));

    expect(fn () => app(ApiTestKey::class)->value($this->thread, $this->key))
        ->toThrow(TestKeyUnavailable::class, 'The sandbox did not answer in time.');
});

it('runs its own scripts without a login shell', function (): void {
    $this->sandboxes->queueExecResult(Process::result('stored'));

    app(ApiTestKey::class)->value($this->thread, $this->key);

    expect(($this->exec)()[0]['arguments']['command'][1])->toBe('-c');
});

it('tries again next time after a failed command', function (): void {
    foreach ([$this->absent, $this->absent, Process::result('not-a-key', 'boom', 1)] as $result) {
        $this->sandboxes->queueExecResult($result);
    }

    expect(fn () => app(ApiTestKey::class)->value($this->thread, $this->key))->toThrow(TestKeyUnavailable::class);

    foreach ([$this->absent, $this->absent, Process::result('fresh'), Process::result()] as $result) {
        $this->sandboxes->queueExecResult($result);
    }
    expect(app(ApiTestKey::class)->value($this->thread, $this->key))->toBe('fresh');
});

it('says when the command took too long', function (): void {
    foreach ([$this->absent, $this->absent] as $result) {
        $this->sandboxes->queueExecResult($result);
    }
    $this->sandboxes->queueExecResult(new ProcessTimedOutException(
        Mockery::mock(Symfony\Component\Process\Exception\ProcessTimedOutException::class),
        Process::result(),
    ));

    expect(fn () => app(ApiTestKey::class)->value($this->thread, $this->key))
        ->toThrow(TestKeyUnavailable::class, 'The test key could not be made. The command took longer than 60 seconds.');
});

it('says the command took too long when the sandbox stopped it at its limit', function (): void {
    foreach ([$this->absent, $this->absent, Process::result(exitCode: TimeLimit::TIMED_OUT)] as $result) {
        $this->sandboxes->queueExecResult($result);
    }

    expect(fn () => app(ApiTestKey::class)->value($this->thread, $this->key))
        ->toThrow(TestKeyUnavailable::class, 'The test key could not be made. The command took longer than 60 seconds.');
});

it('keeps the exit code of a command that itself exits with 124', function (): void {
    foreach ([$this->absent, $this->absent, Process::result(exitCode: 124)] as $result) {
        $this->sandboxes->queueExecResult($result);
    }

    expect(fn () => app(ApiTestKey::class)->value($this->thread, $this->key))
        ->toThrow(TestKeyUnavailable::class, 'The test key could not be made. The command exited with code 124.');
});

it('gives up when the lock cannot be had within the command limit plus a margin', function (): void {
    $this->sandboxes->queueExecResult($this->absent);
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->with(90, Mockery::type('Closure'))->andThrow(new LockTimeoutException);
    Cache::shouldReceive('lock')->with("api-test-key:{$this->thread->id}", 130)->andReturn($lock);

    expect(fn () => app(ApiTestKey::class)->value($this->thread, $this->key))
        ->toThrow(TestKeyUnavailable::class, 'Another request is still making it.');
});

it('adds the base64 form and the user and password of a stored Basic key, so every redaction hides them', function (): void {
    $this->sandboxes->queueExecResult(Process::result(base64_encode('sk_live_user:secretpass') . "\n" . base64_encode('ab:longer_part') . "\n"));

    expect(app(ApiTestKey::class)->allStored($this->thread))->toBe([
        'sk_live_user:secretpass', base64_encode('sk_live_user:secretpass'), 'sk_live_user', 'secretpass',
        'ab:longer_part', base64_encode('ab:longer_part'), 'longer_part',
    ]);
});

it('reads every stored key in one exec and tolerates an absent folder', function (): void {
    $this->sandboxes->queueExecResult(Process::result(base64_encode("one\ntwo") . "\n" . base64_encode('three') . "\n\n"));
    $this->sandboxes->queueExecResult(Process::result());

    $keys = app(ApiTestKey::class);

    expect($keys->allStored($this->thread))->toBe(["one\ntwo", 'three'])
        ->and($keys->allStored($this->thread))->toBe([])
        ->and(($this->exec)())->toHaveCount(2);
});

it('throws when the stored keys cannot be read', function (): void {
    $this->sandboxes->queueExecResult(Process::result('', 'denied', 1));

    expect(fn () => app(ApiTestKey::class)->allStored($this->thread))->toThrow(RuntimeException::class);
});

it('forgets every file', function (): void {
    app(ApiTestKey::class)->forgetAll($this->thread);

    expect(($this->exec)()[0]['arguments']['command'][2])->toContain('rm -rf')->toContain('.yak-api-test-keys');
});

it('throws when the files cannot be removed', function (): void {
    $this->sandboxes->queueExecResult(Process::result('', 'busy', 1));

    expect(fn () => app(ApiTestKey::class)->forgetAll($this->thread))->toThrow(RuntimeException::class);
});

it('fails when a stored key file cannot be read', function (): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('root reads files of any mode');
    }

    $directory = sys_get_temp_dir() . '/yak-keys-' . bin2hex(random_bytes(4));
    mkdir($directory, 0700);
    file_put_contents("{$directory}/aaa", 'readable-key');
    file_put_contents("{$directory}/bbb", 'hidden-key');

    try {
        $run = fn (): array => (function () use ($directory): array {
            exec('bash -c ' . escapeshellarg(ApiTestKey::readAllScript($directory)) . ' 2>/dev/null', $lines, $code);

            return [$lines, $code];
        })();

        [$lines, $code] = $run();
        expect($code)->toBe(0)->and(array_map('base64_decode', $lines))->toBe(['readable-key', 'hidden-key']);

        chmod("{$directory}/bbb", 0000);
        [, $code] = $run();
        expect($code)->not->toBe(0);
    } finally {
        chmod("{$directory}/bbb", 0600);
        array_map('unlink', glob("{$directory}/*"));
        rmdir($directory);
    }
});
