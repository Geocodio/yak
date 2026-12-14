<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
use App\Events\RepositoryBecamePublic;
use App\Models\Thread;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Contracts\Queue\ShouldQueue;
use RuntimeException;
use Throwable;

/**
 * A repo that became public leaves the GitHub tokens that still name it. Every open thread without limits that holds
 * live tokens gets them ended and made again: a running sandbox gets new token files without the repo, any other
 * sandbox forgets its fresh mark so the next token omits it. Threads whose own repo became public are stopped by
 * {@see StopThreadsOfPublicRepo}; Research sub-threads share the sandbox of their parent. One thread that fails does
 * not hold up the others; the job fails after them and the queue runs it again.
 */
class RenewTokensOfPrivateThreads implements ShouldQueue
{
    public int $tries = 5;

    public function __construct(private readonly ThreadGitHubCredentials $credentials) {}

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

        Thread::query()->withoutGlobalScopes()
            ->where('repo', '!=', $event->repository->slug)
            ->where('status', ThreadStatus::Open)
            ->where('kind', '!=', ThreadKind::Research)
            ->where('has_public_repo_limits', false)
            ->orderBy('id')
            ->get()
            ->filter(fn (Thread $thread): bool => $this->credentials->holdsTokensToTakeBack($thread))
            ->each(function (Thread $thread) use (&$failed): void {
                try {
                    $this->credentials->takeTokensBack($thread);
                } catch (Throwable $exception) {
                    report($exception);
                    $failed[] = $thread->id;
                }
            });

        if ($failed !== []) {
            throw new RuntimeException('Could not renew the tokens of threads ' . implode(', ', $failed) . ' after a repo became public.');
        }
    }
}
