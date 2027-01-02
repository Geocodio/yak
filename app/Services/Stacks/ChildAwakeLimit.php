<?php

namespace App\Services\Stacks;

use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Services\Threads\SandboxCapacity;
use Illuminate\Database\Eloquent\Builder;

/**
 * How many implement, mockup and general children of one parent may hold a
 * sandbox at once. Research children share the parent's container and never
 * count. A child over the limit waits with `queued_for_slot_at` set.
 */
class ChildAwakeLimit
{
    private const AWAKE_STATES = [ThreadSandboxState::Starting, ThreadSandboxState::Running, ThreadSandboxState::Paused];

    /**
     * Open, non-research children of `$parent` that hold a sandbox, or took a place for one.
     */
    public function awakeCount(Thread $parent, ?Thread $except = null): int
    {
        return Thread::query()->withoutGlobalScopes()
            ->where('parent_thread_id', $parent->id)
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->id))
            ->where('kind', '!=', ThreadKind::Research->value)
            ->where('status', ThreadStatus::Open->value)
            ->where(fn (Builder $query) => $query
                ->whereIn('sandbox_state', array_map(fn (ThreadSandboxState $state): string => $state->value, self::AWAKE_STATES))
                ->orWhere(SandboxCapacity::tookPlace()))
            ->count();
    }

    /**
     * Whether the limit of its parent lets the thread have its first sandbox now. Any later wake, a main thread and a
     * research sub-thread are outside of that limit. The place that the thread took already is its own.
     */
    public function allows(Thread $thread): bool
    {
        if (! $thread->isChild() || $thread->kind === ThreadKind::Research || $thread->sandbox_state !== ThreadSandboxState::None) {
            return true;
        }

        $parent = Thread::query()->withoutGlobalScopes()->findOrFail($thread->parent_thread_id);

        return $parent->child_awake_limit === 0 || $this->awakeCount($parent, $thread) < $parent->child_awake_limit;
    }

    /**
     * A limit of 0 means as many as fit: the capacity of the person and of the servers decides, not a number on the thread.
     */
    public function hasFreeSlot(Thread $parent): bool
    {
        if ($parent->child_awake_limit === 0) {
            return app(SandboxCapacity::class)->canWake($parent);
        }

        return $this->awakeCount($parent) < $parent->child_awake_limit;
    }

    public function set(Thread $parent, int $limit): void
    {
        $parent->forceFill(['child_awake_limit' => max(0, min($limit, $this->maximum($parent)))])->save();
    }

    /**
     * The largest number of awake sub-threads the thread can have now: the share of one person while a thread of
     * another person waits for a place, otherwise every place of the servers that the thread may use. A thread without an
     * owner has no share.
     */
    public function maximum(Thread $parent): int
    {
        $ownerUserId = $parent->effectiveOwnerUserId();
        $capacity = app(SandboxCapacity::class);
        $isShared = $ownerUserId !== null && $capacity->anotherPersonWaits($ownerUserId);

        return $isShared ? (int) config('yak.threads.person_awake_cap') : $capacity->awakeCapFor($parent);
    }

    /**
     * Asks again for every queued child, oldest first. Each start takes its own place or stays queued, so one that waits
     * for something else does not hold up the others.
     */
    public function startNextQueued(Thread $parent): void
    {
        if ($parent->rootThread()->stack_stopped_at !== null) {
            return;
        }

        Thread::query()->withoutGlobalScopes()
            ->where('parent_thread_id', $parent->id)
            ->whereNotNull('queued_for_slot_at')
            ->where('status', ThreadStatus::Open->value)
            ->orderBy('queued_for_slot_at')
            ->orderBy('id')
            ->get()
            ->each(fn (Thread $child) => app(ChildSpawner::class)->requestStart($child));
    }

    public function startAllQueued(): void
    {
        Thread::query()->withoutGlobalScopes()
            ->whereIn('id', Thread::query()->withoutGlobalScopes()->whereNotNull('queued_for_slot_at')->select('parent_thread_id'))
            ->get()
            ->each(fn (Thread $parent) => $this->startNextQueued($parent));
    }
}
