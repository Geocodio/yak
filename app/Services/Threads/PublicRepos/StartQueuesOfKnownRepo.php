<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
use App\Events\RepositoryKnownNotPublic;
use App\Models\Thread;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\QueuedMessageRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use RuntimeException;
use Throwable;

/**
 * Messages that waited while a repo's visibility was unknown start once it is known to be private or internal: the
 * open threads of the repo and the Research sub-threads of those threads get their queue started.
 */
class StartQueuesOfKnownRepo implements ShouldQueue
{
    public int $tries = 3;

    public function __construct(private readonly QueuedMessageRunner $runner) {}

    public function handle(RepositoryKnownNotPublic $event): void
    {
        $threads = Thread::query()->withoutGlobalScopes()->where('repo', $event->repository->slug)->where('status', ThreadStatus::Open)->get();
        $children = Thread::query()->withoutGlobalScopes()
            ->whereIn('parent_thread_id', $threads->modelKeys())
            ->where('kind', ThreadKind::Research)
            ->where('status', ThreadStatus::Open)
            ->get();

        $failed = [];

        $threads->concat($children)->each(function (Thread $thread) use (&$failed): void {
            try {
                $this->runner->startNext($thread);

                if ($thread->isChild() && $thread->queued_for_slot_at !== null) {
                    app(ChildSpawner::class)->requestStart($thread);
                }
            } catch (Throwable $exception) {
                report($exception);
                $failed[] = $thread->id;
            }
        });

        if ($failed !== []) {
            throw new RuntimeException('Could not start the queues of threads ' . implode(', ', $failed) . '.');
        }
    }
}
