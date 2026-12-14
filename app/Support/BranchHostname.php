<?php

namespace App\Support;

final class BranchHostname
{
    private const MAX_LABEL_LENGTH = 63;

    private const HASH_SUFFIX_LENGTH = 6;

    private const COLLISION_SUFFIX_LENGTH = 4;

    public static function sanitize(string $raw): string
    {
        $lower = strtolower($raw);
        // preg_replace returns null only on PCRE failure (e.g. backtrack
        // limit); an unusable hostname fragment degrades to empty rather
        // than propagating null into the caller's concatenation.
        $replaced = preg_replace('/[^a-z0-9-]/', '-', $lower) ?? '';
        $collapsed = preg_replace('/-+/', '-', $replaced) ?? '';

        return trim($collapsed, '-');
    }

    /**
     * The first label is at most 63 - $reserve characters, leaving room for
     * a later "--<app>" suffix.
     */
    public static function build(string $repoSlug, string $branchName, string $suffix, int $reserve = 0): string
    {
        $label = self::sanitize($repoSlug) . '-' . self::sanitize($branchName);
        $maxLength = self::MAX_LABEL_LENGTH - $reserve;

        if (strlen($label) > $maxLength) {
            $hash = substr(hash('sha256', $repoSlug . '/' . $branchName), 0, self::HASH_SUFFIX_LENGTH);
            $keep = $maxLength - self::HASH_SUFFIX_LENGTH - 1;
            $label = rtrim(substr($label, 0, $keep), '-') . '-' . $hash;
        }

        return $label . '.' . $suffix;
    }

    public static function withCollisionSuffix(string $repoSlug, string $branchName, string $suffix, int $reserve = 0): string
    {
        $base = self::build($repoSlug, $branchName, $suffix, $reserve + self::COLLISION_SUFFIX_LENGTH + 1);
        [$label, $rest] = explode('.', $base, 2);
        $collisionHash = substr(hash('sha256', $repoSlug . '|' . $branchName), 0, self::COLLISION_SUFFIX_LENGTH);

        return $label . '-' . $collisionHash . '.' . $rest;
    }
}
