<?php

namespace App\Services;

use App\Models\TaskLog;
use App\Models\YakTask;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Log;

class TaskLogger
{
    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public static function log(YakTask $task, string $message, string $level = 'info', ?array $metadata = null): TaskLog
    {
        $message = SecretRedactor::redact($message);
        $metadata = $metadata === null ? null : SecretRedactor::redactArray($metadata);

        $reason = is_array($metadata) && is_string($metadata['error'] ?? null) ? self::firstLine($metadata['error']) : '';

        Log::channel('yak')->{$level}($reason === '' ? $message : "{$message}: {$reason}", [
            'task_id' => $task->id,
            'repo' => $task->repo,
            'source' => $task->source,
            ...(is_array($metadata) ? $metadata : []),
            ...($reason === '' ? [] : [
                'fingerprint' => [$message, self::groupingKey($reason)],
                'tags' => ['task_source' => (string) $task->source],
            ]),
        ]);

        // Stamp the log with the in-flight attempt number so the task detail
        // UI can split previous retries from the current run. Jobs bump
        // `attempts` at the start of each run; `max(1, ...)` covers tasks
        // logged before that bump (e.g. on the dispatch path).
        $attempt = max(1, (int) $task->attempts);

        return TaskLog::create([
            'yak_task_id' => $task->id,
            'attempt_number' => $attempt,
            'level' => $level,
            'message' => $message,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }

    /**
     * The first non-empty line of an error, cut to a length that fits an issue title.
     */
    private static function firstLine(string $error): string
    {
        foreach (preg_split('/\R/', $error) ?: [] as $line) {
            if (trim($line) !== '') {
                return mb_strimwidth(trim($line), 0, 200, '…');
            }
        }

        return '';
    }

    /**
     * Strips the parts of a failure reason that change from task to task (URLs, hashes, ids, numbers),
     * so one cause groups into one Sentry issue instead of one per task.
     */
    private static function groupingKey(string $reason): string
    {
        $key = preg_replace(
            ['#\b\w+://\S+#', '/\b[0-9a-f]{7,}\b/i', '/\d+/', '/\s+/'],
            ['<url>', '<hash>', '<n>', ' '],
            mb_strtolower($reason),
        );

        return trim((string) $key);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public static function info(YakTask $task, string $message, ?array $metadata = null): TaskLog
    {
        return self::log($task, $message, 'info', $metadata);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public static function warning(YakTask $task, string $message, ?array $metadata = null): TaskLog
    {
        return self::log($task, $message, 'warning', $metadata);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public static function error(YakTask $task, string $message, ?array $metadata = null): TaskLog
    {
        return self::log($task, $message, 'error', $metadata);
    }
}
