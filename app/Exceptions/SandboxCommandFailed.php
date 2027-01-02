<?php

namespace App\Exceptions;

use App\DataTransferObjects\SandboxReference;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use RuntimeException;
use Throwable;

/**
 * An Incus command could not be carried out. The message holds the operation,
 * exit code and a stderr excerpt, never the command line, so env values passed
 * as arguments cannot leak into logs.
 */
class SandboxCommandFailed extends RuntimeException
{
    /** Safe to show to the person when another server wrote the message. */
    public const string SENTENCE = 'The server of this sandbox could not run a command. Try again in a minute.';

    /**
     * What Incus writes when it cannot reach a server, or loses it in the middle of a command: a line that starts with
     * "Error:", also right after the start of {@see for()}. A program in the sandbox can name itself first, as psql does.
     */
    private const string CONNECTION_FAILED = '/(^|^Sandbox .+ failed \(exit \d+\): )Error: .*(?i:connection|websocket|dial tcp|i\/o timeout|no route to host|network is unreachable)/m';

    public static function isConnectionError(string $output): bool
    {
        return preg_match(self::CONNECTION_FAILED, $output) === 1;
    }

    /** What a person reads about a failure. Text that another server wrote, and the command of a timeout there, belong in the log. */
    public static function sentenceFor(Throwable $failure, string $server): string
    {
        return match (true) {
            $server === SandboxReference::LOCAL, $failure instanceof SandboxNotCreated => $failure->getMessage(),
            $failure instanceof SandboxServerUnreachable => SandboxServerUnreachable::SENTENCE,
            $failure instanceof self, $failure instanceof ProcessTimedOutException => self::SENTENCE,
            default => $failure->getMessage(),
        };
    }

    public static function for(string $operation, ProcessResult $result): self
    {
        $stderr = mb_substr(trim($result->errorOutput()), 0, 500);

        return new self("Sandbox {$operation} failed (exit {$result->exitCode()}): {$stderr}", (int) $result->exitCode());
    }
}
