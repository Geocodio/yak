<?php

namespace App\Services\Threads\Repos;

use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Exceptions\SandboxFrozen;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadRepository;
use App\Services\Threads\ThreadDiffCapture;
use Throwable;

/**
 * Stores the diff of each extra repository next to the primary's, using the same
 * temporary index technique. A context repository's diff is kept for display
 * only and flagged throwaway. One repository that cannot be read never affects
 * the others or the primary's diff.
 */
class RepositoryDiffCapture
{
    public function __construct(private readonly ThreadDiffCapture $capture) {}

    /**
     * Reads the diff of each extra repository from the sandbox without storing anything.
     *
     * @return list<array{repository: ThreadRepository, baseSha: string, headSha: string, rows: list<array<string, mixed>>, isTruncated: bool}>
     */
    public function inspect(Thread $thread, string $index): array
    {
        $extras = $thread->repositories()
            ->where('role', '!=', RepositoryRole::Primary->value)
            ->where('setup_status', RepositorySetupStatus::Ready->value)
            ->orderBy('id')
            ->get();
        $snapshots = [];

        foreach ($extras as $repository) {
            try {
                $snapshots[] = ['repository' => $repository, ...$this->capture->inspect($thread, $index, $repository->repo, $repository->sandbox_path)];
            } catch (SandboxFrozen $exception) {
                // Nothing more can be read, so the caller keeps the previous diff.
                throw $exception;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $snapshots;
    }

    /**
     * Stores what inspect() read. Runs in the transaction that creates the diff, so the diff cannot be replaced in between.
     *
     * @param  list<array{repository: ThreadRepository, baseSha: string, headSha: string, rows: list<array<string, mixed>>, isTruncated: bool}>  $snapshots
     */
    public function store(ThreadDiff $diff, array $snapshots): void
    {
        foreach ($snapshots as ['repository' => $repository, 'baseSha' => $baseSha, 'headSha' => $headSha, 'rows' => $rows]) {
            $repositoryDiff = $diff->repositories()->create([
                'repo' => $repository->repo,
                'role' => $repository->role,
                'base_sha' => $baseSha,
                'head_sha' => $headSha,
                'files_count' => count($rows),
                'additions' => array_sum(array_column($rows, 'additions')),
                'deletions' => array_sum(array_column($rows, 'deletions')),
                'is_throwaway' => ! $repository->getsPullRequest(),
            ]);

            // Files share thread_diff_files so the file patch route serves them too.
            $diff->files()->createMany(array_map(fn (array $row): array => [...$row, 'thread_diff_repository_id' => $repositoryDiff->id], $rows));
        }
    }
}
