<?php

namespace App\Services\Threads;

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
}
