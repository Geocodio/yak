<?php

namespace App\Services\Threads;

use App\Models\Artifact;
use App\Models\Thread;
use Illuminate\Support\Facades\Cache;

/**
 * Spots, in a runner line, a finished write of Claude's to a file under `.yak-artifacts/shared/`.
 */
class SharedFileWrites
{
    /**
     * The file name inside `shared/` when the line reports a finished Write or Edit of it, else null. A Read nests
     * its path under `file`, and a failed write has a string result, so neither matches.
     *
     * @param  array<string, mixed>  $line
     */
    public static function nameFrom(array $line): ?string
    {
        $result = $line['tool_use_result'] ?? null;

        if (($line['type'] ?? null) !== 'user' || ! is_array($result) || ! is_string($result['filePath'] ?? null)) {
            return null;
        }

        return preg_match('#/\.yak-artifacts/shared/([A-Za-z0-9_][A-Za-z0-9._ -]*)$#', $result['filePath'], $match) === 1 ? $match[1] : null;
    }

    /**
     * Whether the line is the result of a shell command (a Bash tool result carries its `stdout` and `stderr`), which
     * can change a shared file without a Write or an Edit.
     *
     * @param  array<string, mixed>  $line
     */
    public static function isShellResult(array $line): bool
    {
        $result = $line['tool_use_result'] ?? null;

        return ($line['type'] ?? null) === 'user' && is_array($result) && is_string($result['stdout'] ?? null) && is_string($result['stderr'] ?? null);
    }

    /**
     * The names of the thread's shared HTML files, read from a cache that holds for an hour, so a thread without any
     * costs one query per hour of shell results. Every collection of shared files forgets the cache, so a new file
     * shows at once.
     *
     * @return list<string>
     */
    public static function htmlNamesFor(Thread $thread): array
    {
        return Cache::remember(self::namesKey($thread), now()->addHour(), function () use ($thread): array {
            $names = [];

            foreach (Artifact::query()->shared()->whereIn('yak_task_id', $thread->tasks()->select('id'))->pluck('filename') as $filename) {
                if (preg_match('/\.html?$/i', (string) $filename) === 1 && ! in_array($filename, $names, true)) {
                    $names[] = (string) $filename;
                }
            }

            return $names;
        });
    }

    public static function forgetNames(Thread $thread): void
    {
        Cache::forget(self::namesKey($thread));
    }

    private static function namesKey(Thread $thread): string
    {
        return "thread-shared-html-names:{$thread->id}";
    }
}
