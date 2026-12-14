<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\RepositoryRole;
use App\Enums\ThreadStatus;
use App\Events\RepositoryBecamePublic;
use App\Models\ThreadRepository;
use App\Services\Threads\Repos\ThreadRepositoryRoles;

/**
 * A repo that became public is context only in every open thread without limits that lists it as an extra with
 * the role changes: the thread keeps reading it, and Yak no longer pushes or opens a pull request for it. A repeated
 * event changes nothing more.
 */
class DemoteExtrasOfPublicRepo
{
    public function __construct(private readonly ThreadRepositoryRoles $roles) {}

    public function handle(RepositoryBecamePublic $event): void
    {
        ThreadRepository::query()
            ->where('repo', $event->repository->slug)
            ->where('role', RepositoryRole::Changes)
            ->whereHas('thread', fn ($thread) => $thread->withoutGlobalScopes()->where('status', ThreadStatus::Open)->where('has_public_repo_limits', false))
            ->get()
            ->each(fn (ThreadRepository $row) => $this->roles->demote($row));
    }
}
