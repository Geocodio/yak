<?php

namespace App\Services\Threads\Api;

use App\DataTransferObjects\ApiTestKeyConfig;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\TestKeyUnavailable;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use App\Support\SecretRedactor;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;

/**
 * Makes a test key by running a repository's command in the thread's sandbox and keeps
 * the value in a file there, owned by the sandbox user. The value lives in memory and
 * in that file only: it is never an argument, a cache entry, a log line or a message.
 */
class ApiTestKey
{
    public const COMMAND_TIMEOUT_SECONDS = 60;

    public const LOCK_MARGIN_SECONDS = 30;

    public const MAXIMUM_BYTES = 4096;

    public const DIRECTORY = '/home/yak/.yak-api-test-keys';

    /**
     * The key for a label and command: read from its file, or made once under a lock per thread.
     *
     * @throws TestKeyUnavailable
     */
    public function value(Thread $thread, ApiTestKeyConfig $key): string
    {
        $path = $this->path($key);

        if (($stored = $this->read($thread, $path)) !== null) {
            return $stored;
        }

        $seconds = self::COMMAND_TIMEOUT_SECONDS + self::LOCK_MARGIN_SECONDS;

        try {
            return Cache::lock("api-test-key:{$thread->id}", $seconds)->block($seconds, function () use ($thread, $key, $path): string {
                return $this->read($thread, $path) ?? $this->make($thread, $key, $path);
            });
        } catch (LockTimeoutException) {
            throw TestKeyUnavailable::because('Another request is still making it.');
        }
    }

    /** Deletes every stored key of the thread. */
    public function forgetAll(Thread $thread): void
    {
        $result = $this->run($thread, 'rm -rf -- ' . escapeshellarg(self::DIRECTORY));

        if ($result->failed()) {
            throw SandboxCommandFailed::for('forget test keys', $result);
        }
    }

    /**
     * Every stored key value, to redact text before it is kept. It never makes a key. A folder that
     * does not exist gives []. A failure to read throws, because text stored unredacted would be wrong.
     *
     * @return list<string>
     *
     * @throws TestKeyUnavailable when the sandbox cannot run the read
     * @throws SandboxCommandFailed when the read exits with an error
     */
    public function allStored(Thread $thread): array
    {
        $script = sprintf(
            'd=%s; [ -d "$d" ] || exit 0; for f in "$d"/*; do case "${f##*/}" in *.*) continue;; esac; [ -f "$f" ] || continue; base64 -w0 < "$f" || exit 1; echo; done',
            escapeshellarg(self::DIRECTORY),
        );
        $result = $this->run($thread, $script);

        if ($result->failed()) {
            throw SandboxCommandFailed::for('read test keys', $result);
        }

        $values = [];
        foreach (preg_split('/\R/', $result->output(), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $decoded = base64_decode(trim($line), true);

            if ($decoded !== false && $decoded !== '') {
                $values[] = $decoded;
            }
        }

        return $values;
    }

    private function path(ApiTestKeyConfig $key): string
    {
        return self::DIRECTORY . '/' . hash('sha256', $key->label . "\0" . $key->command);
    }

    /** A missing, empty or unreadable file is absent. A half written file cannot exist: files are renamed into place. */
    private function read(Thread $thread, string $path): ?string
    {
        $result = $this->run($thread, 'cat -- ' . escapeshellarg($path));

        $value = trim($result->output());

        return $result->successful() && $value !== '' ? $value : null;
    }

    private function make(Thread $thread, ApiTestKeyConfig $key, string $path): string
    {
        $result = $this->run($thread, $key->command, self::COMMAND_TIMEOUT_SECONDS);

        if ($result->failed()) {
            throw TestKeyUnavailable::because($this->describeFailure($result->errorOutput(), $result->output(), $result->exitCode()));
        }

        $value = $this->clean($result->output());
        $this->store($thread, $path, $value);

        return $value;
    }

    /** Colour codes are stripped, the last non-empty line is the key, and it must fit a URL or a header. */
    private function clean(#[\SensitiveParameter] string $output): string
    {
        $lines = preg_split('/\R/', preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $output) ?? '') ?: [];
        $value = '';
        foreach (array_reverse($lines) as $line) {
            if (trim($line) !== '') {
                $value = trim($line);
                break;
            }
        }

        return match (true) {
            $value === '' => throw TestKeyUnavailable::because('The command printed nothing.'),
            strlen($value) > self::MAXIMUM_BYTES => throw TestKeyUnavailable::because('The command printed more than 4 KB.'),
            ! mb_check_encoding($value, 'UTF-8') => throw TestKeyUnavailable::because('The command printed text that is not valid UTF-8.'),
            preg_match('/[\p{Cc}]/u', $value) === 1 => throw TestKeyUnavailable::because('The command printed control characters.'),
            preg_match('/[\s\p{Z}]/u', $value) === 1 => throw TestKeyUnavailable::because('The last line of output has spaces in it.'),
            default => $value,
        };
    }

    /** The last non-empty stderr line, or stdout's when stderr is empty. The sentence is redacted and cut. */
    private function describeFailure(string $errorOutput, string $output, ?int $exitCode): string
    {
        $text = preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', trim($errorOutput) !== '' ? $errorOutput : $output) ?? '';
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', mb_scrub($text)) ?: []), fn (string $line): bool => $line !== ''));
        $line = (string) preg_replace('/[\p{Cc}]/u', ' ', end($lines) ?: '');

        return $line === '' ? "The command exited with code {$exitCode}." : SecretRedactor::redact($line);
    }

    /** Writes through stdin to a temporary name and renames it, so a reader never sees half a key. */
    private function store(Thread $thread, string $path, #[\SensitiveParameter] string $value): void
    {
        $script = sprintf(
            'umask 077; d=%1$s; f=%2$s; t="$f.tmp.$$"; mkdir -p "$d" && chmod 700 "$d" && cat > "$t" && mv -f "$t" "$f" || { rm -f "$t"; exit 1; }',
            escapeshellarg(self::DIRECTORY),
            escapeshellarg($path),
        );
        $result = $this->run($thread, $script, stdin: $value);

        if ($result->failed()) {
            throw TestKeyUnavailable::because('The sandbox could not keep it.');
        }
    }

    private function run(Thread $thread, string $script, int $timeout = 20, #[\SensitiveParameter] ?string $stdin = null): ProcessResult
    {
        try {
            return app(SandboxManager::class)->exec($thread, ['bash', '-lc', $script], $stdin, [], $timeout);
        } catch (ProcessTimedOutException) {
            throw TestKeyUnavailable::because('The command took longer than ' . $timeout . ' seconds.');
        } catch (SandboxCommandFailed) {
            throw TestKeyUnavailable::because('The sandbox could not run the command.');
        }
    }
}
