<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
use App\Events\RepositoryKnownNotPublic;
use App\Models\Thread;
use App\Services\Threads\QueuedMessageRunner;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Messages that waited while a repo's visibility was unknown start once it is known to be private or internal: the
 * open threads of the repo and the Research sub-threads of those threads get their queue started.
 */
class StartQueuesOfKnownRepo implements ShouldQueue
{
    public function __construct(private readonly QueuedMessageRunner $runner) {}

    public function handle(RepositoryKnownNotPublic $event): void
    {
        $threads = Thread::query()->withoutGlobalScopes()->where('repo', $event->repository->slug)->where('status', ThreadStatus::Open)->get();
        $children = Thread::query()->withoutGlobalScopes()
            ->whereIn('parent_thread_id', $threads->modelKeys())
            ->where('kind', ThreadKind::Research)
            ->where('status', ThreadStatus::Open)
            ->get();

        $threads->concat($children)->each(fn (Thread $thread) => $this->runner->startNext($thread));
    }
}
