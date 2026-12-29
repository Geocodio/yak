<?php

use App\DataTransferObjects\ApiTestKeyConfig;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\TestKeyUnavailable;
use App\Models\Thread;
use App\Services\Threads\Api\ApiTestKey;
use App\Services\Threads\Api\TimeLimit;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Symfony\Component\Process\Process as SymfonyProcess;

beforeEach(function (): void {
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    // Not saved: the keys live in the sandbox and the lock in the cache.
    $this->thread = (new Thread)->forceFill(['id' => 1, 'sandbox_state' => 'running']);
    $this->key = new ApiTestKeyConfig('Admin key', 'php artisan make:key', 'bearer', null);
    $this->answers = function (mixed ...$results): void {
        array_map($this->sandboxes->queueExecResult(...), $results);
    };
    $this->value = fn (?ApiTestKeyConfig $key = null): string => app(ApiTestKey::class)->value($this->thread, $key ?? $this->key);
    $this->exec = fn (): array => array_column($this->sandboxes->calls, 'arguments');
});

function apiTestKeyTimeout(): ProcessTimedOutException
{
    return new ProcessTimedOutException(new SymfonyTimedOut(new SymfonyProcess(['true']), SymfonyTimedOut::TYPE_GENERAL), Process::result());
}

it('reads a stored key without running the command, in a shell that reads no profile', function (): void {
    ($this->answers)(Process::result("stored-value\n"));

    expect(($this->value)())->toBe('stored-value')
        ->and(($this->exec)())->toHaveCount(1)
        ->and(($this->exec)()[0]['command'][1])->toBe('-c');
});

it('runs the command under its limit and stores the last line through stdin', function (): void {
    $absent = Process::result(exitCode: 1);
    ($this->answers)($absent, $absent, Process::result("warming up\n\e[32mtest-key-123\e[0m\n\n"), Process::result());

    expect(($this->value)())->toBe('test-key-123');

    $calls = ($this->exec)();
    expect($calls[2]['command'])->toBe(TimeLimit::command(60, ['bash', '-lc', 'php artisan make:key']))
        ->and($calls[2]['timeout'])->toBe(65)
        ->and($calls[3]['stdin'])->toBe('test-key-123')
        ->and($calls[3]['command'][2])->not->toContain('test-key-123');
});

it('keeps the value in a file only its owner can read', function (): void {
    ($this->answers)(Process::result(exitCode: 1), Process::result(exitCode: 1), Process::result());
    $key = new ApiTestKeyConfig('Seeded key', null, 'query', 'api_key', 'seeded-key-123');

    expect(($this->value)($key))->toBe('seeded-key-123')
        ->and(($this->exec)())->toHaveCount(3);

    $directory = sys_get_temp_dir() . '/yak-store-' . uniqid();
    $store = ($this->exec)()[2];
    $script = str_replace(ApiTestKey::DIRECTORY, $directory, $store['command'][2]);

    try {
        Process::input($store['stdin'])->run(['bash', '-c', $script])->throw();
        $files = File::files($directory, true);

        expect($files)->toHaveCount(1)
            ->and(file_get_contents($files[0]->getPathname()))->toBe('seeded-key-123')
            ->and(fileperms($files[0]->getPathname()) & 0777)->toBe(0600)
            ->and(fileperms($directory) & 0777)->toBe(0700);
    } finally {
        File::deleteDirectory($directory);
    }
});

it('keeps each label, command and fixed value in its own file', function (): void {
    $keys = [
        $this->key,
        new ApiTestKeyConfig('Read key', 'php artisan make:key', 'bearer', null),
        new ApiTestKeyConfig('Admin key', 'php artisan make:key --read', 'bearer', null),
        new ApiTestKeyConfig('Admin key', null, 'bearer', null, 'one-value'),
        new ApiTestKeyConfig('Admin key', null, 'bearer', null, 'two-value'),
    ];

    foreach ($keys as $key) {
        ($this->answers)(Process::result('stored'));
        ($this->value)($key);
    }

    expect(array_unique(array_column(array_column(($this->exec)(), 'command'), 2)))->toHaveCount(5);
});

it('reads the file again inside the lock and does not run the command for the second sender', function (): void {
    ($this->answers)(Process::result(exitCode: 1), Process::result('made-by-the-other'));

    expect(($this->value)())->toBe('made-by-the-other')
        ->and(($this->exec)())->toHaveCount(2);
});

it('treats a stored file that cannot be a key as absent', function (string $stored): void {
    ($this->answers)(Process::result($stored), Process::result($stored), Process::result('fresh'), Process::result());

    expect(($this->value)())->toBe('fresh');
})->with(['empty' => [''], 'spaces' => ['two words'], 'control' => ["a\x01bcd"], 'oversized' => [str_repeat('a', 4097)]]);

it('accepts a key of 4 characters and of 4 KB', function (string $made): void {
    ($this->answers)(Process::result(exitCode: 1), Process::result(exitCode: 1), Process::result($made), Process::result());

    expect(($this->value)())->toBe($made);
})->with(['shortest' => ['abcd'], 'longest' => [str_repeat('a', 4096)]]);

it('refuses output a URL or header cannot hold without showing or storing it', function (string $output, string $sentence): void {
    ($this->answers)(Process::result(exitCode: 1), Process::result(exitCode: 1), Process::result($output));

    expect(fn () => ($this->value)())->toThrow(function (TestKeyUnavailable $exception) use ($output, $sentence): void {
        expect($exception->getMessage())->toBe("The test key could not be made. {$sentence}");
        if (trim($output) !== '') {
            expect($exception->getMessage())->not->toContain(trim($output));
        }
    });
    expect(($this->exec)())->toHaveCount(3);
})->with([
    'nothing' => ["\n \n", 'The command printed nothing.'],
    'inner space' => ['abc def', 'The last line of output has spaces in it.'],
    'control' => ["abc\x01def", 'The command printed control characters.'],
    'bad utf-8' => ["abc\xff", 'The command printed text that is not valid UTF-8.'],
    'outside ascii' => ['abcdé', 'The key has characters outside plain ASCII.'],
    'too short' => ['abc', 'The command printed a key shorter than 4 characters.'],
    'too long' => [str_repeat('a', 4097), 'The command printed more than 4 KB.'],
]);

it('says only the exit code of a failed command, shows nothing it printed and tries again next time', function (string $output, string $errorOutput, int $code): void {
    $absent = Process::result(exitCode: 1);
    ($this->answers)($absent, $absent, Process::result($output, $errorOutput, $code));

    expect(fn () => ($this->value)())
        ->toThrow(fn (TestKeyUnavailable $exception) => expect($exception->getMessage())->toBe("The test key could not be made. The command exited with code {$code}."));
    expect(($this->exec)())->toHaveCount(3);

    ($this->answers)($absent, $absent, Process::result('fresh'), Process::result());

    expect(($this->value)())->toBe('fresh');
})->with([
    'a key on stderr' => ['', "boom key-abcdef123\n", 3],
    'a key on stdout' => ["key-abcdef123\n", '', 2],
    // The sandbox reports a command it stopped with its own code, so 124 is the command's.
    'its own exit 124' => ['', '', 124],
]);

it('says what went wrong around the command', function (array $results, string $sentence): void {
    $absent = Process::result(exitCode: 1);
    ($this->answers)(...array_map(fn (string $result): mixed => match ($result) {
        'absent' => $absent,
        'made' => Process::result('made'),
        'full disk' => Process::result('', 'disk full', 1),
        'stopped' => Process::result(exitCode: TimeLimit::TIMED_OUT),
        'timeout' => apiTestKeyTimeout(),
        'broken' => SandboxCommandFailed::for('exec', Process::result(exitCode: 1)),
    }, $results));

    expect(fn () => ($this->value)())->toThrow(TestKeyUnavailable::class, "The test key could not be made. {$sentence}");
})->with([
    'the sandbox cannot keep the key' => [['absent', 'absent', 'made', 'full disk'], 'The sandbox could not keep it.'],
    'a read times out' => [['timeout'], 'The sandbox did not answer in time.'],
    'a read cannot run' => [['broken'], 'The sandbox could not run the command.'],
    'the host gives up on the command' => [['absent', 'absent', 'timeout'], 'The command took longer than 60 seconds.'],
    'the sandbox stops the command' => [['absent', 'absent', 'stopped'], 'The command took longer than 60 seconds.'],
]);

it('gives up when another request holds the lock of the thread for longer than a command may take', function (): void {
    ($this->answers)(Process::result(exitCode: 1));
    expect(Cache::lock('api-test-key:1', 130)->get())->toBeTrue();
    $startedAt = now();

    expect(fn () => ($this->value)())->toThrow(TestKeyUnavailable::class, 'The test key could not be made. Another request is still making it.');
    expect($startedAt->diffInSeconds(now()))->toBeGreaterThanOrEqual(89)->toBeLessThan(100);
});

it('holds the lock for as long as reading, making and keeping the key may take', function (): void {
    $sandboxes = new class extends FakeSandboxManager
    {
        public ?bool $wasLockFree = null;

        public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
        {
            if (($command[3] ?? null) === 'yak-time-limit') {
                Carbon::setTestNow(now()->addSeconds(ApiTestKey::SCRIPT_TIMEOUT_SECONDS * 2 + ApiTestKey::COMMAND_TIMEOUT_SECONDS));
                $this->wasLockFree = Cache::lock('api-test-key:1', 1)->get();

                return Process::result('made');
            }

            return parent::exec($thread, $command, $stdin, $env, $timeout);
        }
    };
    app()->instance(SandboxManager::class, $sandboxes);
    $sandboxes->queueExecResult(Process::result(exitCode: 1));
    $sandboxes->queueExecResult(Process::result(exitCode: 1));

    expect(($this->value)())->toBe('made')
        ->and($sandboxes->wasLockFree)->toBeFalse();
});

it('adds the base64 form and the user and password of a stored Basic key, so every redaction hides them', function (): void {
    ($this->answers)(Process::result(base64_encode('sk_live_user:secretpass') . "\n" . base64_encode('ab:longer_part') . "\n"));

    expect(app(ApiTestKey::class)->allStored($this->thread))->toBe([
        'sk_live_user:secretpass', base64_encode('sk_live_user:secretpass'), 'sk_live_user', 'secretpass',
        'ab:longer_part', base64_encode('ab:longer_part'), 'longer_part',
    ]);
});

it('reads every stored key in one exec, each once', function (): void {
    ($this->answers)(Process::result(base64_encode("one\ntwo") . "\n" . base64_encode('three') . "\n" . base64_encode('three') . "\n\n"), Process::result());

    expect(app(ApiTestKey::class)->allStored($this->thread))->toBe(["one\ntwo", 'three'])
        ->and(app(ApiTestKey::class)->allStored($this->thread))->toBe([])
        ->and(($this->exec)())->toHaveCount(2);
});

it('removes the folder of the keys', function (): void {
    app(ApiTestKey::class)->forgetAll($this->thread);

    expect(($this->exec)()[0]['command'][2])->toBe("rm -rf -- '" . ApiTestKey::DIRECTORY . "'");
});

it('throws when the stored keys cannot be read or removed', function (string $method): void {
    ($this->answers)(Process::result('', 'denied', 1));

    expect(fn () => app(ApiTestKey::class)->{$method}($this->thread))->toThrow(SandboxCommandFailed::class);
})->with(['allStored', 'forgetAll']);

it('prints every key file, cut after 4 KB, and fails when one cannot be read', function (): void {
    $directory = sys_get_temp_dir() . '/yak-keys-' . uniqid();
    $run = fn () => Process::run(['bash', '-c', ApiTestKey::readAllScript($directory)]);

    expect($run()->exitCode())->toBe(0);

    mkdir($directory, 0700);

    try {
        file_put_contents("{$directory}/aaa", 'readable-key');
        file_put_contents("{$directory}/bbb", str_repeat('b', 5000));
        file_put_contents("{$directory}/ccc.tmp.1", 'half written');
        $result = $run();

        expect($result->exitCode())->toBe(0)
            ->and(array_map('base64_decode', explode("\n", trim($result->output()))))->toBe(['readable-key', str_repeat('b', 4097)]);

        // Root reads files of any mode.
        if (posix_geteuid() !== 0) {
            chmod("{$directory}/bbb", 0000);

            expect($run()->exitCode())->not->toBe(0);
        }
    } finally {
        File::deleteDirectory($directory);
    }
});
