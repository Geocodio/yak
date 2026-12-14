<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
use App\Events\RepositoryBecamePublic;
use App\Models\Thread;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadShowChanged;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;
use Throwable;

/**
 * A repo that became public stops every open thread that works in it with private access: the thread is blocked for
 * good, its running turn and the running turns of its Research sub-threads are interrupted, its push tokens are taken
 * back and its sandbox stays. A thread that has no run and no sandbox has nothing private yet and takes the limits
 * instead. Threads that are limited, closed or Research are left alone. A repeated event finishes what an earlier one
 * left undone and changes nothing else. One thread that fails does not hold up the others; the job fails after them
 * and the queue runs it again. The work runs on the queue, so the webhook that reports the change answers at once.
 */
class StopThreadsOfPublicRepo implements ShouldQueue
{
    public int $tries = 5;

    public function __construct(private readonly ThreadTurns $turns, private readonly ThreadGitHubCredentials $credentials) {}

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
            ->where('repo', $event->repository->slug)
            ->where('status', ThreadStatus::Open)
            ->where('kind', '!=', ThreadKind::Research)
            ->where('has_public_repo_limits', false)
            ->orderBy('id')
            ->get()
            ->filter(fn (Thread $thread): bool => $this->needsStopping($thread))
            ->each(function (Thread $thread) use (&$failed): void {
                try {
                    $this->stop($thread);
                } catch (Throwable $exception) {
                    report($exception);
                    $failed[] = $thread->id;
                }
            });

        if ($failed !== []) {
            throw new RuntimeException('Could not finish stopping threads ' . implode(', ', $failed) . ' of a repo that became public.');
        }
    }

    private function needsStopping(Thread $thread): bool
    {
        return $thread->blocked_reason !== ThreadBlockReason::RepositoryBecamePublic
            || ThreadTurns::activeTurn($thread) !== null
            || $this->researchChildren($thread)->contains(fn (Thread $child): bool => ThreadTurns::activeTurn($child) !== null)
            || $this->credentials->holdsPushRight($thread);
    }

    private function stop(Thread $thread): void
    {
        if (! $thread->hasStartedWork()) {
            $thread->forceFill(['has_public_repo_limits' => true])->save();

            return;
        }

        if ($thread->blocked_reason !== ThreadBlockReason::RepositoryBecamePublic) {
            $thread->forceFill(['blocked_reason' => ThreadBlockReason::RepositoryBecamePublic, 'blocked_at' => now()])->save();
        }

        $this->turns->stop($thread, null, pausesQueue: false);

        foreach ($this->researchChildren($thread) as $child) {
            $this->turns->stop($child, null, pausesQueue: false);
        }

        $this->credentials->takePushRightBack($thread);
        ThreadShowChanged::publish($thread->id);
    }

    /**
     * @return Collection<int, Thread>
     */
    private function researchChildren(Thread $thread): Collection
    {
        return Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $thread->id)->where('kind', ThreadKind::Research)->get();
    }
}
