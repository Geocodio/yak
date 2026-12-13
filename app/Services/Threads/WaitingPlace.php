<?php

namespace App\Services\Threads;

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Events\ThreadSandboxSlotFreed;
use App\Models\Thread;
use App\Models\User;
use App\Services\Stacks\ChildAwakeLimit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The line of threads that wait for a free sandbox place. A person's "Run next" goes first, people go before
 * automations, then the person with the fewest awake sandboxes, then whoever waited longest.
 */
class WaitingPlace
{
    public function __construct(
        private readonly SandboxCapacity $capacity,
        private readonly ThreadActions $actions,
    ) {}

    /**
     * Gives every free place to the next in line, then lets the queued sub-threads ask for theirs. A thread keeps its
     * place and its rank until its sandbox is awake, so nobody passes it in between.
     */
    public function handOut(): void
    {
        $released = [];

        while (($thread = $this->line()->first(fn (Thread $waiting): bool => $this->capacity->takePlace($waiting) === true)) !== null) {
            $thread->update(['blocked_reason' => null]);
            $released[] = $thread;
        }

        foreach ($released as $thread) {
            ThreadSandboxSlotFreed::dispatch($thread);
            app(QueuedMessageRunner::class)->startNext($thread, resumedBecause: 'resumed after a sandbox slot freed');
        }

        app(ChildAwakeLimit::class)->startAllQueued();
    }

    /**
     * The waiting threads in the order they get a place.
     *
     * @return Collection<int, Thread>
     */
    public function line(): Collection
    {
        $waiting = Thread::query()->withoutGlobalScopes()
            ->where('status', ThreadStatus::Open->value)
            ->where('blocked_reason', ThreadBlockReason::WaitingForSandbox->value)
            ->get();
        $owned = [];

        $awakeOf = function (Thread $thread) use (&$owned): int {
            $ownerId = $thread->effectiveOwnerUserId();

            return $ownerId === null ? 0 : $owned[$ownerId] ??= $this->capacity->awakeCountFor($ownerId);
        };

        return $waiting->sortBy(fn (Thread $thread): array => [
            $thread->waiting_priority_at === null ? 1 : 0,
            $thread->waiting_priority_at === null ? 0 : -$thread->waiting_priority_at->getTimestamp(),
            $thread->source === ThreadSource::Automation ? 1 : 0,
            $awakeOf($thread),
            $thread->blocked_at?->getTimestamp() ?? PHP_INT_MAX,
            $thread->id,
        ], SORT_REGULAR)->values();
    }

    /**
     * The place of a thread in the line (1 is next), or null while it does not wait.
     *
     * @return array{place: int, total: int}|null
     */
    public function placeOf(Thread $thread): ?array
    {
        $line = $this->line();
        $index = $line->search(fn (Thread $waiting): bool => $waiting->id === $thread->id);

        return $index === false ? null : ['place' => $index + 1, 'total' => $line->count()];
    }

    /**
     * Moves the thread to the front of the line. A repeat changes nothing, and another thread is never stopped.
     * Returns false when the thread does not wait any more, so the caller shows the new state.
     */
    public function runNext(Thread $thread, User $actor): bool
    {
        $isNew = false;

        $isWaiting = DB::transaction(function () use ($thread, &$isNew): bool {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            if ($locked->blocked_reason !== ThreadBlockReason::WaitingForSandbox) {
                return false;
            }

            if ($locked->waiting_priority_at === null) {
                $locked->forceFill(['waiting_priority_at' => now()])->save();
                $isNew = true;
            }

            return true;
        });

        if ($isNew) {
            $this->actions->record($thread, 'queue.run_next', $actor);
            ThreadShowChanged::publish($thread->id);
        }

        return $isWaiting;
    }
}
