<?php

namespace App\Http\Resources;

/**
 * The running version for the bottom of the sidebar. Mirrors `version` in resources/js/types/shared.ts.
 */
final class VersionData
{
    /**
     * Null when an admin hides the version, and when Yak does not run from a built image.
     *
     * @return array{commit: string, url: string, deployedAt: string|null}|null
     */
    public static function current(): ?array
    {
        $commit = config('yak.version.commit');

        if (config('yak.version.is_visible') !== true || ! is_string($commit)) {
            return null;
        }

        return [
            'commit' => substr($commit, 0, 8),
            'url' => "https://github.com/Geocodio/yak/commit/{$commit}",
            'deployedAt' => config('yak.version.deployed_at'),
        ];
    }
}
