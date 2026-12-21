<?php

namespace App\Support;

/** Reads the output of `git diff --numstat -z`. */
class Numstat
{
    /**
     * @return array<string, array{0: int|null, 1: int|null}> keyed by the new path; null counts mean binary
     */
    public static function parse(string $output): array
    {
        $tokens = explode("\0", rtrim($output, "\0\n"));
        $counts = [];

        for ($i = 0; $i < count($tokens) && $tokens[$i] !== ''; $i++) {
            [$additions, $deletions, $path] = explode("\t", $tokens[$i], 3) + [2 => ''];

            // A rename lists an empty path, then the old and new paths as separate tokens.
            if ($path === '') {
                $path = $tokens[$i + 2] ?? '';
                $i += 2;
            }

            $counts[$path] = $additions === '-' ? [null, null] : [(int) $additions, (int) $deletions];
        }

        return $counts;
    }
}
