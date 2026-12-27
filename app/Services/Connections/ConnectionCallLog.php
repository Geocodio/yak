<?php

namespace App\Services\Connections;

use App\DataTransferObjects\ConnectionAnswer;
use App\Models\Connection;
use App\Models\ConnectionCall;
use App\Support\SecretRedactor;

/**
 * Writes one log row for each call: the query with secrets removed and cut, never the output.
 */
class ConnectionCallLog
{
    private const SECRET_KEY = '/token|secret|password|authorization|api[_-]?key|cookie|credential/i';

    /**
     * Writes the row before the request leaves, so a call that is killed in the middle still shows in the log.
     *
     * A private call keeps neither the person nor the query.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function begin(Connection $connection, ?int $userId, ?int $threadId, string $callId, string $tool, array $arguments, bool $isPrivate = false): ConnectionCall
    {
        $input = SecretRedactor::redact((string) json_encode($this->masked($isPrivate ? [] : $arguments), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $maximum = (int) config('yak.connections.log_input_max_characters');

        return ConnectionCall::query()->create([
            'connection_id' => $connection->id,
            'user_id' => $isPrivate ? null : $userId,
            'is_private' => $isPrivate,
            'thread_id' => $threadId,
            'call_id' => $callId,
            'tool' => $tool,
            'input' => mb_substr($input, 0, $maximum),
        ]);
    }

    public function finish(ConnectionCall $call, ConnectionAnswer $answer, int $durationMilliseconds): void
    {
        $call->forceFill([
            'is_error' => $answer->isError,
            'error' => match (true) {
                ! $answer->isError => null,
                // Yak's own sentence can name the person.
                $call->is_private => 'The call failed.',
                $answer->isServerText => 'The tool reported an error.',
                default => mb_substr(SecretRedactor::redact($answer->text), 0, 255),
            },
            'duration_ms' => $durationMilliseconds,
        ])->save();
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function masked(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match(self::SECRET_KEY, $key) === 1) {
                $value[$key] = '[removed]';
            } elseif (is_array($item)) {
                $value[$key] = $this->masked($item);
            }
        }

        return $value;
    }
}
