<?php

namespace App\Services\Threads;

use App\Enums\RepositoryRole;
use App\Models\Repository;
use App\Models\Thread;

/**
 * The lines added and removed and the files changed over a thread's repositories, the same on every surface.
 * A repository with an open pull request counts the numbers GitHub reports for it; any other counts the stored diff.
 */
class ThreadChangeTotals
{
    /**
     * @return array{additions: int, deletions: int, changedFiles: int}
     */
    public static function forThread(Thread $thread): array
    {
        $diff = $thread->diff()->with('repositories')->first();
        $perRepository = [];

        if ($diff !== null && ! $thread->isWorkspaceOnly()) {
            $perRepository[(string) $thread->repo] = [$diff->additions, $diff->deletions, $diff->files_count];

            foreach ($diff->repositories->where('is_throwaway', false)->where('repo', '!=', Repository::WORKSPACE_SLUG) as $extra) {
                $perRepository[$extra->repo] = [$extra->additions, $extra->deletions, $extra->files_count];
            }
        }

        foreach ($thread->repositories()->where('role', '!=', RepositoryRole::Context->value)->where('repo', '!=', Repository::WORKSPACE_SLUG)->whereNotNull('additions')->get() as $row) {
            $perRepository[$row->repo] = [(int) $row->additions, (int) $row->deletions, (int) $row->changed_files];
        }

        return [
            'additions' => (int) array_sum(array_column($perRepository, 0)),
            'deletions' => (int) array_sum(array_column($perRepository, 1)),
            'changedFiles' => (int) array_sum(array_column($perRepository, 2)),
        ];
    }
}
