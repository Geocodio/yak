<?php

namespace App\Services\Sandboxes;

use App\DataTransferObjects\SandboxReference;
use App\Exceptions\ClaudeAuthException;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use Illuminate\Process\Exceptions\ProcessFailedException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Throwable;

/**
 * Tells an error of a runner server from an error of the review itself, so the review can run again on another server.
 */
class RunnerFault
{
    /**
     * Null when the review itself failed, and always on the main server: there is nowhere else to go.
     * Before the agent answers, every error counts. A server that just died still looks reachable, and an error
     * that belongs to the pull request comes back on the main server with its real reason.
     */
    public static function from(Throwable $exception, string $server, bool $hasAgentAnswered): ?SandboxCommandFailed
    {
        if ($server === SandboxReference::LOCAL || $exception instanceof ClaudeAuthException) {
            return null;
        }

        if ($exception instanceof SandboxCommandFailed) {
            return $exception;
        }

        // Its message holds the command, which can carry a token.
        if ($exception instanceof ProcessTimedOutException || $exception instanceof ProcessFailedException) {
            return new SandboxCommandFailed("A command on {$server} did not finish.");
        }

        return $hasAgentAnswered ? null : new SandboxCommandFailed($exception->getMessage());
    }

    /** The category of the run record, or null for the general one. */
    public static function category(SandboxCommandFailed $fault): ?string
    {
        return $fault instanceof SandboxServerUnreachable ? 'sandbox_server_lost' : null;
    }
}
