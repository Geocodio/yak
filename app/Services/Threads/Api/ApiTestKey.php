<?php

namespace App\Services\Threads\Api;

use App\DataTransferObjects\ApiTestKeyConfig;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\TestKeyUnavailable;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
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

    public const SCRIPT_TIMEOUT_SECONDS = 20;

    /** The holder may spend a read, the command and a store, plus a margin. */
    public const LOCK_SECONDS = self::SCRIPT_TIMEOUT_SECONDS * 2 + self::COMMAND_TIMEOUT_SECONDS + self::LOCK_MARGIN_SECONDS;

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

        try {
            return Cache::lock("api-test-key:{$thread->id}", self::LOCK_SECONDS)->block(self::COMMAND_TIMEOUT_SECONDS + self::LOCK_MARGIN_SECONDS, function () use ($thread, $key, $path): string {
                return $this->read($thread, $path) ?? $this->make($thread, $key, $path);
            });
        } catch (LockTimeoutException) {
            throw TestKeyUnavailable::because('Another request is still making it.');
        }
    }

    /**
     * Deletes every stored key of the thread.
     *
     * @throws SandboxCommandFailed when the delete exits with an error
     * @throws TestKeyUnavailable when the sandbox cannot run or answer the command
     */
    public function forgetAll(Thread $thread): void
    {
        $result = $this->run($thread, 'rm -rf -- ' . escapeshellarg(self::DIRECTORY));

        if ($result->failed()) {
            throw SandboxCommandFailed::for('forget test keys', $result);
        }
    }

    /**
     * Every stored key value, to redact text before it is kept, with the forms a Basic key takes: base64 and its user
     * and password alone. A part under 4 characters cannot be hidden and is left out; such a key is never sent. It never makes a key. A folder that
     * does not exist gives []. A failure to read throws, because text stored unredacted would be wrong.
     *
     * @return list<string>
     *
     * @throws TestKeyUnavailable when the sandbox cannot run or answer the read
     * @throws SandboxCommandFailed when the read exits with an error
     */
    public function allStored(Thread $thread): array
    {
        $script = self::readAllScript();
        $result = $this->run($thread, $script);

        if ($result->failed()) {
            throw SandboxCommandFailed::for('read test keys', $result);
        }

        $values = [];
        foreach (preg_split('/\R/', $result->output(), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $decoded = base64_decode(trim($line), true);

            if ($decoded !== false && $decoded !== '') {
                $values[] = $decoded;
                array_push($values, ...self::basicForms($decoded));
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * Prints one base64 line per key file. A file that cannot be read fails the script: pipefail
     * keeps the failing `head` from being hidden by the pipe, so no key is silently left out.
     */
    public static function readAllScript(string $directory = self::DIRECTORY): string
    {
        return sprintf(
            'set -o pipefail; d=%s; [ -d "$d" ] || exit 0; for f in "$d"/*; do case "${f##*/}" in *.*) continue;; esac; [ -f "$f" ] || continue; head -c %2$d -- "$f" | base64 | tr -d "\\n" || exit 1; echo; done',
            escapeshellarg($directory),
            self::MAXIMUM_BYTES + 1,
        );
    }

    private function path(ApiTestKeyConfig $key): string
    {
        return self::DIRECTORY . '/' . hash('sha256', $key->label . "\0" . ($key->command ?? "value\0" . $key->value));
    }

    /**
     * A missing, empty, oversized or invalid file is absent, so the key is made again. A half written
     * file cannot exist: files are renamed into place.
     */
    private function read(Thread $thread, string $path): ?string
    {
        $result = $this->run($thread, 'head -c ' . (self::MAXIMUM_BYTES + 1) . ' -- ' . escapeshellarg($path));

        $value = trim($result->output());

        return $result->successful() && $value !== '' && $this->problemWith($value) === null ? $value : null;
    }

    private function make(Thread $thread, ApiTestKeyConfig $key, string $path): string
    {
        // A fixed value is stored like a made key, so it is hidden in answers and logs the same way.
        if ($key->command === null) {
            $this->store($thread, $path, (string) $key->value);

            return (string) $key->value;
        }

        $result = $this->run($thread, $key->command, self::COMMAND_TIMEOUT_SECONDS, true);

        if ($result->exitCode() === TimeLimit::TIMED_OUT) {
            throw TestKeyUnavailable::because('The command took longer than ' . self::COMMAND_TIMEOUT_SECONDS . ' seconds.');
        }

        if ($result->failed()) {
            // Nothing the command printed is shown or stored: a key can stand in any form on stdout, stderr or a trace.
            throw TestKeyUnavailable::because("The command exited with code {$result->exitCode()}.");
        }

        $value = $this->clean($result->output());
        $this->store($thread, $path, $value);

        return $value;
    }

    /** Colour codes are stripped, the last non-empty line is the key, and it must fit a URL or a header. */
    private function clean(#[\SensitiveParameter] string $output): string
    {
        $value = $this->lastLine($output);

        if (($problem = $this->problemWith($value)) !== null) {
            throw TestKeyUnavailable::because($problem);
        }

        return $value;
    }

    private function lastLine(#[\SensitiveParameter] string $output): string
    {
        $lines = preg_split('/\R/', preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $output) ?? '') ?: [];

        foreach (array_reverse($lines) as $line) {
            if (trim($line) !== '') {
                return trim($line);
            }
        }

        return '';
    }

    /** The sentence that says why a value cannot be a key, or null when it can. It never holds the value. */
    private function problemWith(#[\SensitiveParameter] string $value): ?string
    {
        return match (true) {
            $value === '' => 'The command printed nothing.',
            strlen($value) < 4 => 'The command printed a key shorter than 4 characters.',
            strlen($value) > self::MAXIMUM_BYTES => 'The command printed more than 4 KB.',
            ! mb_check_encoding($value, 'UTF-8') => 'The command printed text that is not valid UTF-8.',
            preg_match('/[\p{Cc}]/u', $value) === 1 => 'The command printed control characters.',
            preg_match('/[\s\p{Z}]/u', $value) === 1 => 'The last line of output has spaces in it.',
            preg_match('/[^\x21-\x7E]/', $value) === 1 => 'The key has characters outside plain ASCII.',
            default => null,
        };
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

    /** Yak's own scripts run with `bash -c`; only the repository's command runs in a login shell, which reads the profile. */
    private function run(Thread $thread, string $script, int $timeout = self::SCRIPT_TIMEOUT_SECONDS, bool $isRepositoryCommand = false, #[\SensitiveParameter] ?string $stdin = null): ProcessResult
    {
        try {
            $command = ['bash', $isRepositoryCommand ? '-lc' : '-c', $script];

            // The repository's command ends inside the sandbox at its limit; the host waits a little longer than that.
            return $isRepositoryCommand
                ? app(SandboxManager::class)->exec($thread, TimeLimit::command($timeout, $command), $stdin, [], TimeLimit::hostSeconds($timeout))
                : app(SandboxManager::class)->exec($thread, $command, $stdin, [], $timeout);
        } catch (ProcessTimedOutException) {
            throw TestKeyUnavailable::because($isRepositoryCommand ? "The command took longer than {$timeout} seconds." : 'The sandbox did not answer in time.');
        } catch (SandboxCommandFailed) {
            throw TestKeyUnavailable::because('The sandbox could not run the command.');
        }
    }

    /**
     * @return list<string>
     */
    private static function basicForms(#[\SensitiveParameter] string $value): array
    {
        if (! str_contains($value, ':')) {
            return [];
        }

        return array_values(array_filter([base64_encode($value), ...explode(':', $value, 2)], fn (string $part): bool => strlen($part) >= 4));
    }
}
