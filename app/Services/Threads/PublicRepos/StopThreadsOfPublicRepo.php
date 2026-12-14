<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
use App\Events\RepositoryBecamePublic;
use App\Models\Thread;
use App\Services\Threads\ThreadShowChanged;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A repo that became public stops every open thread that works in it with private access: the thread is blocked for
 * good, its running turn is interrupted and its sandbox stays. A thread without a run has nothing private yet and
 * takes the limits instead. Threads that are limited, closed or Research, or already stopped, are left alone, so a
 * repeated event changes nothing. The work runs on the queue, so the webhook that reports the change answers at once.
 */
class StopThreadsOfPublicRepo implements ShouldQueue
{
    public function __construct(private readonly ThreadTurns $turns) {}

    public function handle(RepositoryBecamePublic $event): void
    {
        Thread::query()->withoutGlobalScopes()
            ->where('repo', $event->repository->slug)
            ->where('status', ThreadStatus::Open)
            ->where('kind', '!=', ThreadKind::Research)
            ->where('has_public_repo_limits', false)
            ->where(fn ($query) => $query->whereNull('blocked_reason')->orWhere('blocked_reason', '!=', ThreadBlockReason::RepositoryBecamePublic))
            ->each(fn (Thread $thread) => $this->stop($thread));
    }

    private function stop(Thread $thread): void
    {
        if (! $thread->runs()->exists()) {
            $thread->forceFill(['has_public_repo_limits' => true])->save();

            return;
        }

        $thread->forceFill(['blocked_reason' => ThreadBlockReason::RepositoryBecamePublic, 'blocked_at' => now()])->save();
        $this->turns->stop($thread, null, pausesQueue: false);
        ThreadShowChanged::publish($thread->id);
    }
}
