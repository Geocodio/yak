<?php

namespace App\Services\Threads\Repos;

use App\Enums\RepositoryRole;
use App\Models\Thread;
use App\Models\ThreadRepository;

/**
 * A Changes extra works on the thread branch, the same name the primary uses.
 * A row's own branch always wins over the thread branch.
 */
class ThreadRepositoryBranches
{
    /**
     * The `yak/` prefix is what routes CI results back to a thread.
     */
    public static function nameFor(Thread $thread): string
    {
        return 'yak/thread-' . $thread->id;
    }

    /**
     * The branch of a person's pull request belongs to the primary repository only, so the other repositories get a name of Yak's own.
     */
    public static function extraBranchFor(Thread $thread): string
    {
        return str_starts_with((string) $thread->branch, 'yak/') ? (string) $thread->branch : self::nameFor($thread);
    }

    public function assign(Thread $thread): void
    {
        if (blank($thread->branch)) {
            return;
        }

        $thread->repositories()
            ->where('role', RepositoryRole::Changes)
            ->whereNull('branch')
            ->update(['branch' => self::extraBranchFor($thread)]);
    }

    public function branchFor(Thread $thread, ThreadRepository $row): ?string
    {
        if ($row->branch === null && $row->isExtra() && filled($thread->branch)) {
            return self::extraBranchFor($thread);
        }

        return $row->branch ?? (filled($thread->branch) ? $thread->branch : ($thread->isWorkspaceOnly() ? "yak/thread-{$thread->id}" : null));
    }
}
