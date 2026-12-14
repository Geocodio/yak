<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\RepositoryRole;
use App\Enums\ThreadStatus;
use App\Events\RepositoryBecamePublic;
use App\Models\ThreadRepository;
use App\Services\Threads\Repos\ThreadRepositoryRoles;
use Illuminate\Contracts\Queue\ShouldQueue;
use RuntimeException;
use Throwable;

/**
 * A repo that became public is context only in every open thread without limits that lists it as an extra with
 * the role changes: the thread keeps reading it, and Yak no longer pushes or opens a pull request for it. The work
 * runs on the queue and reads every thread, whoever is signed in when the event comes. One row that fails does not hold
 * up the others; the job fails after them and the queue runs it again, and a repeated event changes nothing more.
 */
class DemoteExtrasOfPublicRepo implements ShouldQueue
{
    public int $tries = 5;

    public function __construct(private readonly ThreadRepositoryRoles $roles) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(RepositoryBecamePublic $event): void
    {
        $failed = [];

        ThreadRepository::query()
            ->where('repo', $event->repository->slug)
            ->where('role', RepositoryRole::Changes)
            ->whereHas('thread', fn ($thread) => $thread->withoutGlobalScopes()->where('status', ThreadStatus::Open)->where('has_public_repo_limits', false))
            ->get()
            ->each(function (ThreadRepository $row) use (&$failed): void {
                try {
                    $this->roles->demote($row);
                } catch (Throwable $exception) {
                    report($exception);
                    $failed[] = $row->id;
                }
            });

        if ($failed !== []) {
            throw new RuntimeException('Could not make rows ' . implode(', ', $failed) . ' context only after a repo became public.');
        }
    }
}
