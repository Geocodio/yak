<?php

namespace App\Services\Threads\Repos;

use App\Enums\RepositoryRole;
use App\Events\ThreadRepositoryChanged;
use App\Exceptions\RepositoryRoleBlocked;
use App\Models\ThreadDiffRepository;
use App\Models\ThreadRepository;
use App\Services\Threads\PublicRepos\RepositoryMix;

/**
 * Switches an extra repository between "changes" (gets a pull request) and
 * "context" (read only, discarded with the sandbox).
 */
class ThreadRepositoryRoles
{
    public function promoteToChanges(ThreadRepository $repository): ThreadRepository
    {
        if ($repository->role !== RepositoryRole::Context) {
            throw new RepositoryRoleBlocked($repository->isPrimary() ? 'The primary repository always gets changes.' : 'This repo already gets changes.');
        }

        if (app(RepositoryMix::class)->isPublic($repository->repo)) {
            throw new RepositoryRoleBlocked(RepositoryMix::publicChanges($repository->repo));
        }

        $thread = $repository->thread()->firstOrFail();

        if ($thread->is_idea) {
            throw new RepositoryRoleBlocked('An idea only reads repositories. Start a new thread to change this one.');
        }

        $repository->update(['role' => RepositoryRole::Changes, 'is_context_by_person' => false, 'branch' => blank($thread->branch) ? null : ThreadRepositoryBranches::extraBranchFor($thread)]);

        $this->syncStoredDiff($repository);
        ThreadRepositoryChanged::dispatch($thread, $repository);

        return $repository;
    }

    /** A person's choice: Claude cannot switch the repository back. */
    public function makeContextOnly(ThreadRepository $repository): ThreadRepository
    {
        if ($repository->role !== RepositoryRole::Changes) {
            throw new RepositoryRoleBlocked($repository->isPrimary() ? 'The primary repository always gets changes.' : 'This repo is already context only.');
        }

        if ($repository->hasOpenPullRequest()) {
            throw new RepositoryRoleBlocked('Close the pull request first, then make this repo context only.');
        }

        $repository->is_context_by_person = true;

        return $this->demote($repository);
    }

    /**
     * Makes a repository context only whatever it did before, for one that became public: its pull request, if
     * it has one, stays where it is.
     */
    public function demote(ThreadRepository $repository): ThreadRepository
    {
        $repository->update(['role' => RepositoryRole::Context, 'branch' => null, 'merge_position' => null]);

        $this->syncStoredDiff($repository);
        ThreadRepositoryChanged::dispatch($repository->thread()->withoutGlobalScopes()->firstOrFail(), $repository);

        return $repository;
    }

    /** Keeps the stored diff's throwaway flag in step until the next capture. */
    private function syncStoredDiff(ThreadRepository $repository): void
    {
        ThreadDiffRepository::query()
            ->where('repo', $repository->repo)
            ->whereHas('diff', fn ($query) => $query->where('thread_id', $repository->thread_id))
            ->update(['role' => $repository->role->value, 'is_throwaway' => ! $repository->getsPullRequest()]);
    }
}
