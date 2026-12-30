<?php

namespace App\Services\ClaudeAccounts;

use App\DataTransferObjects\TaskStop;
use App\Enums\StopKind;

/**
 * A request that Claude's API did not answer for a reason that passes by itself: it is overloaded, limits requests, fails
 * or cannot be reached. Errors of the account and of the request itself are not one of these.
 */
enum ClaudeApiError: string
{
    case Overloaded = 'overloaded';
    case RateLimited = 'rate_limited';
    case ServerError = 'server_error';
    case Unreachable = 'unreachable';
    /** Yak's auth proxy could not serve the request, so the fault is on Yak's side. */
    case YakConnection = 'yak_connection';

    /** What the auth proxy (`broker/proxy.go`) answers when Yak's own credential service does not. */
    private const string PROXY_UNAVAILABLE = 'credential service unavailable';

    /**
     * Reads the result line of a turn, or an `api_retry` line, which Claude Code sends before each new try of its own.
     *
     * @param  array<string, mixed>  $line
     */
    public static function fromLine(array $line): ?self
    {
        $isRetry = ($line['type'] ?? null) === 'system' && ($line['subtype'] ?? null) === 'api_retry';
        $isErrorResult = ($line['type'] ?? null) === 'result' && ($line['is_error'] ?? false) === true;

        if (! $isRetry && ! $isErrorResult) {
            return null;
        }

        $status = $line[$isRetry ? 'error_status' : 'api_error_status'] ?? null;

        return match (true) {
            is_string($line['result'] ?? null) && str_contains($line['result'], self::PROXY_UNAVAILABLE) => self::YakConnection,
            $status === 529 => self::Overloaded,
            $status === 429 && ! isset($line['api_error']) => self::RateLimited,
            is_int($status) && $status >= 500 => self::ServerError,
            // A connection that broke or timed out has no status.
            $status === 408, $status === null && ($isRetry || ($line['terminal_reason'] ?? null) === 'api_error') => self::Unreachable,
            default => null,
        };
    }

    /**
     * Whether Yak itself tells people about the API error that an assistant or result line holds, with a row, a card or a
     * notice. Its raw words then stay out of the conversation.
     *
     * @param  array<string, mixed>  $line
     */
    public static function isToldByYak(array $line): bool
    {
        if (($line['type'] ?? null) === 'result') {
            return self::fromLine($line) !== null || (($line['is_error'] ?? false) === true && in_array($line['api_error_status'] ?? null, [401, 403], true));
        }

        if (($line['is_api_error_message'] ?? false) !== true) {
            return false;
        }

        $status = $line['api_error_status'] ?? null;

        return in_array($status, [401, 403, 408], true)
            || ($status === 429 && ! isset($line['api_error']))
            || (is_int($status) && $status >= 500)
            || ($status === null && in_array($line['error'] ?? null, ['unknown', 'server_error', 'overloaded'], true));
    }

    /**
     * Why a run ended on an error of Claude's API, in plain words; null for an error of the account, which has its own.
     *
     * @param  array<string, mixed>  $result
     */
    public static function stopFor(array $result, string $detail): ?TaskStop
    {
        // The output of a one-shot run can come without its type.
        $error = self::fromLine(['type' => 'result', ...$result]);
        $status = $result['api_error_status'] ?? null;

        return match (true) {
            $error !== null => new TaskStop(StopKind::YakStopped, "{$error->pastProblem()} and did not answer, so Yak stopped before finishing. {$error->whoseFault()}", $detail),
            ($result['is_error'] ?? false) === true && is_int($status) && ! in_array($status, [401, 403, 429], true) => new TaskStop(StopKind::YakStopped, "Claude's API refused the request (error {$status}), so Yak stopped before finishing.", $detail),
            default => null,
        };
    }

    /** The problem while it lasts, as the start of a sentence. */
    public function problem(): string
    {
        return match ($this) {
            self::Overloaded => "Claude's API is overloaded",
            self::RateLimited => "Claude's API is limiting requests",
            self::ServerError => "Claude's API has a problem",
            self::Unreachable => "Claude's API cannot be reached",
            self::YakConnection => "Yak's own connection to Claude is down",
        };
    }

    public function pastProblem(): string
    {
        return match ($this) {
            self::Overloaded => "Claude's API was overloaded",
            self::RateLimited => "Claude's API was limiting requests",
            self::ServerError => "Claude's API had a problem",
            self::Unreachable => "Claude's API could not be reached",
            self::YakConnection => "Yak's own connection to Claude was down",
        };
    }

    public function whoseFault(): string
    {
        return match ($this) {
            self::Overloaded, self::ServerError => 'The problem is at Anthropic, not in your repository.',
            self::RateLimited => "Too many requests ran at once on Yak's Claude account.",
            self::Unreachable => 'The connection between Yak and Anthropic failed. Your repository is fine.',
            self::YakConnection => 'The problem is on the Yak server, not in your repository.',
        };
    }
}
