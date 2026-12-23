<?php

namespace App\Services;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Whether the commits of a branch since a given one only merge the default branch, with no conflict to resolve. Each
 * merge must bring in exactly what the default branch changed, line by line and with the lines around it. Anything that
 * cannot be read or compared reads as "no", so the commits are reviewed.
 */
class DefaultBranchMerges
{
    /** With more merges than this, a review costs less than reading them. */
    private const int MOST_MERGES = 5;

    /** GitHub lists no more files than this in a comparison, so a longer one is not the whole change. */
    private const int MOST_FILES = 300;

    public function __construct(private readonly AppService $github) {}

    public function areAllClean(Repository $repository, string $fromSha, string $headSha): bool
    {
        return rescue(fn (): bool => Cache::remember(
            "default-branch-merges:{$repository->slug}:{$fromSha}:{$headSha}",
            now()->addDay(),
            fn (): bool => $this->walk($repository, $fromSha, $headSha),
        ), false);
    }

    private function walk(Repository $repository, string $fromSha, string $headSha): bool
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $repoFullName = (string) $repository->github_full_name;
        $sha = $headSha;

        for ($merge = 0; $merge < self::MOST_MERGES; $merge++) {
            $parents = $this->github->commitParents($installationId, $repoFullName, $sha);

            if (count($parents) !== 2) {
                return false;
            }

            [$previous, $merged] = $parents;
            $status = $this->github->compareCommits($installationId, $repoFullName, $merged, (string) $repository->default_branch)['status'];

            if (! in_array($status, ['ahead', 'identical'], true)) {
                return false;
            }

            $brought = $this->github->compareFilesOrFail($installationId, $repoFullName, $previous, $sha);
            $changed = $this->github->compareFilesOrFail($installationId, $repoFullName, $previous, $merged);

            if ($brought === null || $changed === null || count($changed) >= self::MOST_FILES || self::changes($brought) !== self::changes($changed)) {
                return false;
            }

            if ($previous === $fromSha) {
                return true;
            }

            $sha = $previous;
        }

        return false;
    }

    /**
     * What a comparison changes, without the line numbers. A file without a patch, such as an image, is told by its content.
     *
     * @param  list<array<string, mixed>>  $files
     * @return array<string, array{0: mixed, 1: mixed, 2: mixed}>
     */
    private static function changes(array $files): array
    {
        $changes = [];

        foreach ($files as $file) {
            $patch = isset($file['patch']) ? preg_replace('/^@@.*$/m', '@@', (string) $file['patch']) : null;
            $changes[(string) ($file['filename'] ?? '')] = [$file['status'] ?? null, $file['previous_filename'] ?? null, $patch ?? $file['sha'] ?? null];
        }

        ksort($changes);

        return $changes;
    }
}
