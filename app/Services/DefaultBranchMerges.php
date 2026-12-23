<?php

namespace App\Services;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Whether the commits of a branch since a given one only merge the default branch, with no conflict to resolve. Each
 * merge commit must hold, byte for byte, what merging its two parents gives: the default branch's file where only that
 * side changed it, and git's own merge where both did. Anything that cannot be read or redone reads as "no", so the
 * commits are reviewed.
 *
 * @phpstan-type ComparedFile array{filename: string, previous_filename?: string, status: string, sha: string}
 */
class DefaultBranchMerges
{
    /** With more merges than this, a review costs less than reading them. */
    private const int MOST_MERGES = 5;

    /** How many files that both sides changed are merged again for one merge commit. */
    private const int MOST_MERGED_FILES = 10;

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
        $sha = $headSha;

        for ($merge = 0; $merge < self::MOST_MERGES; $merge++) {
            $parents = $this->github->commitParents($this->installationId(), (string) $repository->github_full_name, $sha);

            if (count($parents) !== 2 || ! $this->isCleanMerge($repository, $parents[0], $parents[1], $sha)) {
                return false;
            }

            if ($parents[0] === $fromSha) {
                return true;
            }

            $sha = $parents[0];
        }

        return false;
    }

    private function isCleanMerge(Repository $repository, string $branchSha, string $mergedSha, string $mergeSha): bool
    {
        $repoFullName = (string) $repository->github_full_name;

        // What is merged in must be part of the default branch.
        if (! in_array($this->github->compareCommits($this->installationId(), $repoFullName, $mergedSha, (string) $repository->default_branch)['status'], ['ahead', 'identical'], true)) {
            return false;
        }

        $baseSha = $this->github->compareCommits($this->installationId(), $repoFullName, $branchSha, $mergedSha)['merge_base_sha'];
        $main = $this->changes($repoFullName, $branchSha, $mergedSha);
        $branch = $this->changes($repoFullName, $mergedSha, $branchSha);
        $brought = $this->changes($repoFullName, $branchSha, $mergeSha);

        // The merge commit must add no change of its own.
        if ($baseSha === '' || $main === null || $branch === null || $brought === null || array_diff_key($brought, $main) !== []) {
            return false;
        }

        $mergedFiles = 0;

        foreach ($main as $path => $file) {
            $result = $brought[$path] ?? null;

            if (! isset($branch[$path])) {
                if ($result === null || $result['sha'] !== $file['sha'] || $result['status'] !== $file['status'] || ($result['previous_filename'] ?? null) !== ($file['previous_filename'] ?? null) || isset($branch[$file['previous_filename'] ?? ''])) {
                    return false;
                }

                continue;
            }

            if ($file['status'] !== 'modified' || $branch[$path]['status'] !== 'modified' || ++$mergedFiles > self::MOST_MERGED_FILES
                || ! $this->mergesTo($repoFullName, $path, $baseSha, $branchSha, $mergedSha, $mergeSha)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The files changed from the merge base of the two commits to the second one, by path, or null when the list is not whole.
     *
     * @return array<string, ComparedFile>|null
     */
    private function changes(string $repoFullName, string $base, string $head): ?array
    {
        /** @var list<ComparedFile>|null $files */
        $files = $this->github->compareFilesOrFail($this->installationId(), $repoFullName, $base, $head);

        return $files === null || count($files) >= self::MOST_FILES ? null : array_column($files, null, 'filename');
    }

    /** Whether git merges the two sides of a file without a conflict into what the merge commit holds. */
    private function mergesTo(string $repoFullName, string $path, string $baseSha, string $branchSha, string $mergedSha, string $mergeSha): bool
    {
        $contents = [];

        foreach (['ours' => $branchSha, 'base' => $baseSha, 'theirs' => $mergedSha, 'result' => $mergeSha] as $side => $sha) {
            $content = $this->github->getFileContents($this->installationId(), $repoFullName, $path, $sha);

            // A longer file comes back cut.
            if ($content === null || strlen($content) > RepositoryConfigParser::MAX_BYTES) {
                return false;
            }

            $contents[$side] = $content;
        }

        $directory = storage_path('framework/cache/merge-' . Str::random(20));
        File::makeDirectory($directory, recursive: true);

        try {
            foreach ($contents as $side => $content) {
                File::put("{$directory}/{$side}", $content);
            }

            $merge = Process::path($directory)->timeout(30)->run(['git', 'merge-file', '-p', 'ours', 'base', 'theirs']);

            return $merge->successful() && $merge->output() === $contents['result'];
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function installationId(): int
    {
        return (int) config('yak.channels.github.installation_id');
    }
}
