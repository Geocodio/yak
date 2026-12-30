<?php

namespace App\Services\Threads;

use App\DataTransferObjects\HostReading;
use App\DataTransferObjects\SandboxReference;
use App\Enums\EvictionReason;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Threads\Contracts\SandboxManager;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Decides whether another sandbox may wake and which paused sandbox gives up
 * its slot. Limits are checked in the order person share, global cap, memory.
 * A sandbox takes its place before it starts (`place_taken_at`), and that place
 * counts as used, so two starts at the same time never get the same one.
 */
class SandboxCapacity
{
    private const AWAKE_STATES = [ThreadSandboxState::Starting->value, ThreadSandboxState::Running->value, ThreadSandboxState::Paused->value];

    /** Longer than creating and starting a container takes. A place whose worker died is free again after this. */
    private const PLACE_MINUTES = 5;

    public function __construct(private SandboxManager $sandboxes) {}

    /** Used places: distinct awake containers, where a shared research sandbox counts once, and places taken for a start. Null counts every server. */
    public function awakeCount(?string $server = null): int
    {
        return $this->countPlaces($this->withOwners(), $server);
    }

    /** Used places that automation work holds. */
    public function automationAwakeCount(): int
    {
        return $this->countPlaces($this->withOwners()->where(self::isOfAutomation(...)));
    }

    /** The configured share, never the whole host: one place stays for people. */
    public function automationAwakeCap(): int
    {
        return max(1, min((int) config('yak.threads.awake_cap_automation'), (int) config('yak.threads.awake_cap') - 1));
    }

    public function awakeCountFor(int $ownerUserId): int
    {
        return $this->countPlaces($this->withOwners()->whereRaw('coalesce(roots.owner_user_id, threads.owner_user_id) = ?', [$ownerUserId]));
    }

    /**
     * Takes a place for a sandbox that is about to start, in one step for the whole host. Returns true, or false when the
     * parent of a first start allows no more, or the reason why another sandbox must stop first.
     */
    public function takePlace(Thread $thread): EvictionReason|bool
    {
        return Cache::lock('sandbox-places', 30)->block(20, function () use ($thread): EvictionReason|bool {
            if (! app(ChildAwakeLimit::class)->allows($thread)) {
                return false;
            }

            $reason = $this->needsEviction($thread);

            return $reason ?? $thread->forceFill(['place_taken_at' => now()])->save();
        });
    }

    /** The start is over: a sandbox that runs counts by itself, and one that failed needs no place. */
    public function leavePlace(Thread $thread): void
    {
        $thread->forceFill(['place_taken_at' => null])->save();
    }

    /**
     * The condition for threads that took a place for a sandbox that is not awake yet.
     *
     * @return Closure(Builder<Thread>): Builder<Thread>
     */
    public static function tookPlace(): Closure
    {
        return fn (Builder $query): Builder => $query->where('threads.place_taken_at', '>', now()->subMinutes(self::PLACE_MINUTES))
            ->where(fn (Builder $asleep) => $asleep->whereNull('threads.sandbox_container')->orWhereNotIn('threads.sandbox_state', self::AWAKE_STATES));
    }

    /**
     * One thread per awake container, with the owner of its stack as `effective_owner_id`.
     *
     * @return Collection<int, Thread>
     */
    public function awakeSlots(): Collection
    {
        return $this->awakeThreads()
            ->selectRaw('threads.*, coalesce(roots.owner_user_id, threads.owner_user_id) as effective_owner_id')
            ->orderBy('threads.id')
            ->get()
            ->unique('sandbox_container')
            ->values();
    }

    public function canWake(Thread $thread): bool
    {
        $reason = $this->needsEviction($thread);

        return $reason === null || $this->evictionCandidate($thread, $reason) !== null;
    }

    public function needsEviction(Thread $thread): ?EvictionReason
    {
        // The place that this thread took already is its own.
        $own = Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->where(self::tookPlace())->count();

        if ($this->isOverShare($thread->effectiveOwnerUserId(), $own)) {
            return EvictionReason::PersonShare;
        }

        if ($thread->isOfAutomation() && $this->automationAwakeCount() - $own >= $this->automationAwakeCap()) {
            return EvictionReason::AutomationShare;
        }

        if ($this->awakeCount() - $own + $this->placesKeptFrom($thread) >= (int) config('yak.threads.awake_cap')) {
            return EvictionReason::GlobalCap;
        }

        return $this->ramBelowFloor() ? EvictionReason::MemoryFloor : null;
    }

    private function isOverShare(?int $ownerUserId, int $ownPlaces = 0): bool
    {
        return $ownerUserId !== null
            && $this->awakeCountFor($ownerUserId) - $ownPlaces >= (int) config('yak.threads.person_awake_cap')
            && $this->anotherPersonWaits($ownerUserId);
    }

    /**
     * "Run next" keeps the next free place for its thread. A thread over its person's share could not take the place, so
     * none is kept for it.
     */
    private function placesKeptFrom(Thread $thread): int
    {
        if ($thread->waiting_priority_at !== null) {
            return 0;
        }

        return Thread::query()->withoutGlobalScopes()
            ->where('status', ThreadStatus::Open->value)
            ->where('blocked_reason', ThreadBlockReason::WaitingForSandbox->value)
            ->whereNotNull('waiting_priority_at')
            ->whereKeyNot($thread->id)
            ->get()
            ->reject(fn (Thread $waiting): bool => $this->isOverShare($waiting->effectiveOwnerUserId()))
            ->count();
    }

    /**
     * The personal share only counts while a thread or a queued sub-thread of another person waits for a place, and that
     * person uses fewer places. With nobody else in line one person may use every free place; the host cap and the memory
     * floor still hold. Two people who both use more than their share never keep each other from a free place.
     */
    public function anotherPersonWaits(int $ownerUserId): bool
    {
        $waiting = $this->withOwners()
            ->selectRaw('threads.*, coalesce(roots.owner_user_id, threads.owner_user_id) as effective_owner_id')
            ->where('threads.status', ThreadStatus::Open->value)
            ->whereRaw('coalesce(roots.owner_user_id, threads.owner_user_id) != ?', [$ownerUserId])
            ->where(fn (Builder $query) => $query
                ->where('threads.blocked_reason', ThreadBlockReason::WaitingForSandbox->value)
                ->orWhere(fn (Builder $queued) => $queued
                    ->whereNotNull('threads.queued_for_slot_at')
                    ->whereNull('threads.blocked_reason')
                    ->where('threads.kind', '!=', ThreadKind::Research->value)
                    ->whereNull('roots.stack_stopped_at')))
            ->get();

        if ($waiting->isEmpty()) {
            return false;
        }

        $places = max($this->awakeCountFor($ownerUserId), (int) config('yak.threads.person_awake_cap'));
        $limits = app(ChildAwakeLimit::class);

        return $waiting
            ->filter(fn (Thread $thread): bool => $thread->queued_for_slot_at === null || $limits->allows($thread))
            ->map(fn (Thread $thread): int => (int) $thread->getAttribute('effective_owner_id'))
            ->unique()
            ->contains(fn (int $otherUserId): bool => $this->awakeCountFor($otherUserId) < $places);
    }

    /**
     * The oldest paused, idle, not busy sandbox that may be stopped for the reason.
     */
    public function evictionCandidate(Thread $thread, EvictionReason $reason, ?string $server = null): ?Thread
    {
        // The memory floor is the memory of the main server.
        $server ??= $reason === EvictionReason::MemoryFloor ? SandboxReference::LOCAL : null;
        $cutoff = now()->subMinutes((int) config('yak.threads.eviction_grace_minutes'));
        $ownerUserId = $thread->effectiveOwnerUserId();

        $candidates = $this->awakeThreads()
            ->where('threads.sandbox_state', ThreadSandboxState::Paused->value)
            ->where(fn (Builder $query) => $query->whereNull('threads.last_activity_at')->orWhere('threads.last_activity_at', '<=', $cutoff))
            ->when($server !== null, fn (Builder $query) => $query->where(self::isOnServer($server ?? SandboxReference::LOCAL)))
            ->when($reason === EvictionReason::AutomationShare, fn (Builder $query) => $query->where(self::isOfAutomation(...)))
            ->when($reason === EvictionReason::PersonShare && $ownerUserId !== null, fn (Builder $query) => $query->whereRaw('coalesce(roots.owner_user_id, threads.owner_user_id) = ?', [$ownerUserId]))
            ->where('threads.id', '!=', $thread->id)
            ->orderBy('threads.last_activity_at')
            ->orderBy('threads.id')
            ->select('threads.*')
            ->get();

        return $candidates->first(fn (Thread $candidate): bool => ! $candidate->isSandboxBusy() && ! $candidate->sharesParentSandbox());
    }

    /** False for a server without a reading: nothing is known, and nothing could be stopped there. */
    public function ramBelowFloor(string $server = SandboxReference::LOCAL): bool
    {
        if ($server === SandboxReference::LOCAL) {
            return $this->isMemoryBelowFloor($this->sandboxes->availableMemoryBytes());
        }

        $reading = app(SandboxServers::class)->reading($server);

        return $reading !== null && $this->isMemoryBelowFloor($reading->memoryAvailable);
    }

    public function poolOverWatermark(string $server = SandboxReference::LOCAL): bool
    {
        if ($server === SandboxReference::LOCAL) {
            return $this->isPoolUseOverWatermark($this->sandboxes->poolUsedPercent());
        }

        return $this->isPoolUseOverWatermark(app(SandboxServers::class)->reading($server)?->poolUsedPercent());
    }

    /** Both limits, for a runner whose reading the caller has already. */
    public function hasRoom(HostReading $reading): bool
    {
        return ! $this->isMemoryBelowFloor($reading->memoryAvailable) && ! $this->isPoolUseOverWatermark($reading->poolUsedPercent());
    }

    private function isMemoryBelowFloor(int $availableBytes): bool
    {
        return $availableBytes < (int) config('yak.threads.memory_floor_gb') * 1024 ** 3;
    }

    /** An unknown pool size is allowed: it says nothing about a full disk. */
    private function isPoolUseOverWatermark(?float $usedPercent): bool
    {
        return $usedPercent !== null && $usedPercent > (int) config('yak.threads.pool_watermark_percent');
    }

    /**
     * @return Collection<int, Thread>
     */
    public function destroyCandidates(?string $server = null): Collection
    {
        return Thread::query()->withoutGlobalScopes()
            ->when($server !== null, fn (Builder $query) => $query->where(self::isOnServer($server ?? SandboxReference::LOCAL)))
            ->where('sandbox_state', ThreadSandboxState::Stopped->value)
            ->whereIn('status', [ThreadStatus::Open->value, ThreadStatus::Closed->value])
            ->orderBy('last_activity_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Builder<Thread>  $threads
     */
    private function countPlaces(Builder $threads, ?string $server = null): int
    {
        return $threads
            ->when($server !== null, fn (Builder $query) => $query->where(self::isOnServer($server ?? SandboxReference::LOCAL)))
            ->where(fn (Builder $query) => $query->where(self::isAwake(...))->orWhere(self::tookPlace()))
            ->get(['threads.id', 'threads.sandbox_container'])
            ->unique(fn (Thread $thread): string => $thread->sandbox_container ?? "place-{$thread->id}")
            ->count();
    }

    /**
     * Threads whose sandbox is on the server. A missing host means the main server.
     *
     * @return Closure(Builder<Thread>): Builder<Thread>
     */
    private static function isOnServer(string $server): Closure
    {
        return fn (Builder $query): Builder => $server === SandboxReference::LOCAL
            ? $query->where(fn (Builder $local) => $local->whereNull('threads.sandbox_host')->orWhereIn('threads.sandbox_host', ['', SandboxReference::LOCAL]))
            : $query->where('threads.sandbox_host', $server);
    }

    /**
     * @param  Builder<Thread>  $query
     * @return Builder<Thread>
     */
    private static function isAwake(Builder $query): Builder
    {
        return $query->whereIn('threads.sandbox_state', self::AWAKE_STATES)->whereNotNull('threads.sandbox_container');
    }

    /**
     * Threads whose stack works for an automation, as {@see Thread::isOfAutomation()} says, on {@see withOwners()}.
     *
     * @param  Builder<Thread>  $query
     * @return Builder<Thread>
     */
    private static function isOfAutomation(Builder $query): Builder
    {
        return $query->whereNotNull('roots.automation_run_id')->orWhereNotNull('threads.automation_run_id')
            ->orWhere('roots.source', ThreadSource::Automation->value)->orWhere('threads.source', ThreadSource::Automation->value);
    }

    /**
     * @return Builder<Thread>
     */
    private function awakeThreads(): Builder
    {
        return $this->withOwners()->where(self::isAwake(...));
    }

    /**
     * Every thread with the main thread of its stack as `roots`.
     *
     * @return Builder<Thread>
     */
    private function withOwners(): Builder
    {
        return Thread::query()->withoutGlobalScopes()
            ->from('threads')
            ->leftJoin('threads as roots', 'roots.id', '=', 'threads.root_thread_id');
    }
}
