<?php

namespace App\Services\Threads\PullRequests;

use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Support\Collection;

/**
 * The open threads of a private family whose commits wait in their sandboxes for the owner. A sub-thread stands for
 * itself, the main thread for all of them.
 */
class HeldWork
{
    /**
     * @return Collection<int, Thread>
     */
    public function waitingFor(Thread $thread): Collection
    {
        if (! ThreadPublishGuard::waitsForOwner($thread)) {
            return collect();
        }

        return Thread::query()->withoutGlobalScopes()
            ->where(fn ($family) => $family->where('id', $thread->id)->orWhere('root_thread_id', $thread->id))
            ->where('status', ThreadStatus::Open->value)
            ->where('unpushed_commits_error', ThreadPublishGuard::HELD_MESSAGE)
            ->whereNull('publish_acknowledged_at')
            ->orderBy('id')
            ->get();
    }
}
