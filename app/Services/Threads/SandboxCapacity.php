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
use App\Jobs\Threads\HandOutSandboxPlacesJob;
use App\Models\SandboxServer;
use App\Models\Thread;
use App\Models\ThreadPlacement;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Threads\Contracts\SandboxManager;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Cache\Lock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Decides whether another sandbox may wake, on which server, and which paused
 * sandbox gives up its slot. The shares of a person and of automations count over
 * all servers together; the cap and the memory floor belong to one server.
 * A sandbox takes its place before it starts (`place_taken_at`), and that place
 * counts as used, so two starts at the same time never get the same one.
 */
class SandboxCapacity
{
    private const AWAKE_STATES = [ThreadSandboxState::Starting->value, ThreadSandboxState::Running->value, ThreadSandboxState::Paused->value];

    /** Longer than creating and starting a container takes. A place whose worker died is free again after this. */
    private const PLACE_MINUTES = 5;

    /** On another server the time limits of the commands that make a sandbox add up to more than that. */
    private const RUNNER_PLACE_MINUTES = 10;

    private const string NO_FREE_PLACE = 'No free place';

    private const string TOO_LITTLE_MEMORY = 'Too little memory';

    public function __construct(private SandboxManager $sandboxes) {}

    /** Used places: distinct awake containers, where a shared research sandbox counts once, and places taken for a start. Null counts every server. */
    public function awakeCount(?string $server = null): int
    {
        return $this->countPlaces($this->withOwners(), $server);
    }

    /** How many sandboxes may be awake on the server. */
    public function awakeCap(string $server): int
    {
        return (int) (SandboxServer::query()->where('name', $server)->value('awake_cap') ?? config('yak.threads.awake_cap'));
    }

    /** How many sandboxes may be awake on all servers that may hold the thread's sandbox. */
    public function awakeCapFor(Thread $thread): int
    {
        return array_sum(array_map($this->awakeCap(...), app(SandboxPlacement::class)->serversFor($thread)));
    }

    /** Used places that automation work holds. */
    public function automationAwakeCount(): int
    {
        return $this->countShare(fn (Builder $threads): Builder => $threads->where(self::isOfAutomation(...)));
    }

    /** The configured share, never all places of the servers that take threads now: one stays for people. */
    public function automationAwakeCap(): int
    {
        $places = array_sum(array_map($this->awakeCap(...), app(SandboxPlacement::class)->serversTakingThreads()));

        return max(1, min((int) config('yak.threads.awake_cap_automation'), $places - 1));
    }

    public function awakeCountFor(int $ownerUserId): int
    {
        return $this->countShare(fn (Builder $threads): Builder => $threads->whereRaw('coalesce(roots.owner_user_id, threads.owner_user_id) = ?', [$ownerUserId]));
    }

    /**
     * Takes a place for a sandbox that is about to start, and writes its server in the same step, so two starts never get
     * the same place. Returns true, or false when the parent of a first start allows no more, or the reason why another
     * sandbox must stop first. Only the process that starts the sandbox calls this; the line uses {@see givePlace()}.
     */
    public function takePlace(Thread $thread): EvictionReason|bool
    {
        return $this->locked($thread, fn (): EvictionReason|bool => $this->placeOnServer($thread));
    }

    /**
     * Gives a place to a thread in the line, which then waits no more. False when there is none for it, when it stopped
     * waiting, or when its sandbox starts right now: the process that starts it asks for the place itself.
     */
    public function givePlace(Thread $waiting): bool
    {
        return $this->locked($waiting, fn (): bool => $waiting->isOpen()
            && $waiting->blocked_reason === ThreadBlockReason::WaitingForSandbox
            && ! self::isStarting($waiting)
            && $this->placeOnServer($waiting, ['blocked_reason' => null]) === true);
    }

    /** The lock that every change of the thread's own sandbox runs under. */
    public static function sandboxLockName(Thread $thread): string
    {
        return "thread-sandbox:{$thread->id}";
    }

    /** The lock of the first start of a sub-thread. A copy of its parent is made under this one only. */
    public static function childStartLockName(Thread $child): string
    {
        return "child-start:{$child->id}";
    }

    /** Whether a process makes or starts the sandbox of the thread now. */
    private static function isStarting(Thread $thread): bool
    {
        return self::isLocked(self::sandboxLockName($thread)) || self::isChildStarting($thread);
    }

    /** Whether ChildSpawner prepares the first turn of the sub-thread now, which includes the copy of its parent. */
    public static function isChildStarting(Thread $child): bool
    {
        return self::isLocked(self::childStartLockName($child));
    }

    private static function isLocked(string $name): bool
    {
        $lock = Cache::lock($name);

        return $lock instanceof Lock && $lock->isLocked();
    }

    /**
     * Runs the step with the thread as it is now. The row stays locked until the step has written, so a turn that ends at
     * the same moment cannot clear the server in between.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $step
     * @return TResult
     */
    private function locked(Thread $thread, Closure $step): mixed
    {
        return Cache::lock('sandbox-places', 30)->block(20, fn (): mixed => DB::transaction(function () use ($thread, $step): mixed {
            Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->lockForUpdate()->value('id');
            $thread->refresh();

            return $step();
        }));
    }

    /** @param  array<string, mixed>  $with  written in the same step */
    private function placeOnServer(Thread $thread, array $with = []): EvictionReason|bool
    {
        if (! app(ChildAwakeLimit::class)->allows($thread)) {
            return false;
        }

        $placement = app(SandboxPlacement::class)->readingOnce();
        $passed = [];
        $server = $this->serverWithRoom($thread, placement: $placement, passed: $passed);

        if ($server instanceof EvictionReason) {
            return $server;
        }

        $this->recordPlacement($thread, $server, $placement, $passed);

        // The name of a sandbox that is gone would say on a runner that a container of the thread is there.
        $name = $server === SandboxReference::LOCAL || $thread->isBoundToServer() ? [] : ['sandbox_container' => null];

        return $thread->forceFill(['sandbox_host' => $server, 'place_taken_at' => now(), ...$name, ...$with])->save();
    }

    /**
     * Only where there was a choice: not for a thread that has its sandbox or its place there already. A failure stops no start.
     *
     * @param  array<string, string>  $passed
     */
    private function recordPlacement(Thread $thread, string $server, SandboxPlacement $placement, array $passed): void
    {
        rescue(function () use ($thread, $server, $placement, $passed): void {
            if (count(app(SandboxServers::class)->names()) === 1 || $thread->isBoundToServer() || $this->placeServer($thread) === $server) {
                return;
            }

            // A first sandbox that is asked for again never ran, so its earlier routes led nowhere.
            if ($thread->sandbox_state === ThreadSandboxState::None) {
                ThreadPlacement::query()->where('thread_id', $thread->id)->delete();
            }

            ThreadPlacement::query()->create([
                'thread_id' => $thread->id,
                'server' => $server,
                ...$placement->explain($thread, $server, $passed),
            ]);
        });
    }

    /** The start is over: a sandbox that runs counts by itself, and one that failed needs no place. */
    public function leavePlace(Thread $thread): void
    {
        self::withoutPlace($thread)->save();
    }

    /**
     * A turn ended, so the place that was kept for it goes. While its sandbox starts the place belongs to that start, which
     * gives it back itself. The caller saves the thread.
     */
    public static function withoutKeptPlace(Thread $thread): Thread
    {
        return self::isStarting($thread) ? $thread : self::withoutPlace($thread);
    }

    /**
     * The thread gives its place up, and its server too unless a container of it is there. Only for the process that starts
     * the sandbox. The caller saves the thread.
     */
    public static function withoutPlace(Thread $thread): Thread
    {
        if ($thread->place_taken_at !== null && ! $thread->isBoundToServer()) {
            self::forgetPlacement($thread, $thread->place_taken_at);
        }

        return $thread->forceFill(['place_taken_at' => null, ...($thread->isBoundToServer() ? [] : ['sandbox_host' => null])]);
    }

    /**
     * A place that led to no sandbox sent nothing to its server. The route can be older than the place, because a start takes
     * again the place that the line gave.
     */
    private static function forgetPlacement(Thread $thread, CarbonInterface $takenAt): void
    {
        rescue(fn () => ThreadPlacement::query()
            ->where('thread_id', $thread->id)
            ->where('created_at', '>=', $takenAt->copy()->subMinutes(self::RUNNER_PLACE_MINUTES))
            ->latest('id')
            ->first()
            ?->delete());
    }

    /** The server on which the thread took a place for a sandbox that is not awake yet. Null when it holds none. */
    public function placeServer(Thread $thread): ?string
    {
        return Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->where(self::tookPlace())->first()?->sandboxServer();
    }

    /**
     * The condition for threads that took a place for a sandbox that is not awake yet.
     *
     * @return Closure(Builder<Thread>): Builder<Thread>
     */
    public static function tookPlace(): Closure
    {
        return fn (Builder $query): Builder => $query
            ->where(fn (Builder $held) => $held->where('threads.place_taken_at', '>', now()->subMinutes(self::PLACE_MINUTES))
                ->orWhere(fn (Builder $onRunner) => $onRunner->where('threads.place_taken_at', '>', now()->subMinutes(self::RUNNER_PLACE_MINUTES))
                    ->whereNotIn('threads.sandbox_host', ['', SandboxReference::LOCAL])))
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
        $server = $this->serverWithRoom($thread);

        return $server instanceof EvictionReason ? $server : null;
    }

    /** Whether the own server has no place for the thread, whose sandbox is awake only to save its work. */
    public function hasNoPlaceToStay(Thread $thread): bool
    {
        return $this->serverWithRoom($thread, $thread->sandboxServer()) instanceof EvictionReason;
    }

    /**
     * The first server that may take the thread's sandbox now, or the reason why none does.
     *
     * @param  string|null  $ownServer  where a used place is the thread's own, by default the place that it took already
     * @param  array<string, string>  $passed  receives the servers that came first, with the reason why they had no room
     */
    private function serverWithRoom(Thread $thread, ?string $ownServer = null, ?SandboxPlacement $placement = null, array &$passed = []): EvictionReason|string
    {
        $ownServer ??= $this->placeServer($thread);
        $own = $ownServer === null ? 0 : 1;

        if ($this->isOverShare($thread->effectiveOwnerUserId(), $own)) {
            return EvictionReason::PersonShare;
        }

        if ($thread->isOfAutomation() && $this->automationAwakeCount() - $own >= $this->automationAwakeCap()) {
            return EvictionReason::AutomationShare;
        }

        $kept = $this->serversOfPrioritised($thread);
        $isAnyFull = false;

        foreach (($placement ?? app(SandboxPlacement::class))->serversFor($thread) as $server) {
            if (! $this->hasFreePlace($server, $kept, $ownServer)) {
                $isAnyFull = true;
                $passed[$server] = $this->freePlaces($server, $ownServer) === 0 ? self::NO_FREE_PLACE : SandboxPlacement::KEPT_PLACE;
            } elseif (! $this->ramBelowFloor($server)) {
                return $server;
            } else {
                $passed[$server] = self::TOO_LITTLE_MEMORY;
            }
        }

        return $isAnyFull ? EvictionReason::GlobalCap : EvictionReason::MemoryFloor;
    }

    /** In words for the list of routes. Null when the server has a free place and the memory for it. */
    public function whyNoRoom(string $server): ?string
    {
        return match (true) {
            $this->freePlaces($server, null) === 0 => self::NO_FREE_PLACE,
            $this->ramBelowFloor($server) => self::TOO_LITTLE_MEMORY,
            default => null,
        };
    }

    /**
     * Whether another server has a free place for a waiting thread, while its own one is full, has no sandbox to stop for
     * it, and has the memory to start its sandbox once more to save the work. Each thread that moves already keeps a place.
     *
     * @param  Collection<int, Thread>  $moving
     */
    public function helpsToMove(Thread $thread, Collection $moving): bool
    {
        if ($this->needsEviction($thread) !== EvictionReason::GlobalCap
            || $this->ramBelowFloor($thread->sandboxServer())
            || $this->evictionCandidate($thread, EvictionReason::GlobalCap) !== null) {
            return false;
        }

        $kept = [...$this->serversOfPrioritised($thread), ...array_values($moving->map($this->otherServersFor(...))->all())];

        return array_any($this->otherServersFor($thread), fn (string $server): bool => $this->hasFreePlace($server, $kept, null) && ! $this->ramBelowFloor($server));
    }

    /** @return list<string> the servers that could hold the next sandbox of the thread, without the one of its sandbox now */
    private function otherServersFor(Thread $thread): array
    {
        $withoutSandbox = (clone $thread)->forceFill(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null, 'sandbox_host' => null]);

        return array_values(array_diff(app(SandboxPlacement::class)->serversFor($withoutSandbox), $thread->isBoundToServer() ? [$thread->sandboxServer()] : []));
    }

    /**
     * A place on the server is free when the "Run next" threads that may use it still find one each, on any server that
     * one of them may use.
     *
     * @param  list<list<string>>  $kept  from {@see self::serversOfPrioritised()}
     */
    private function hasFreePlace(string $server, array $kept, ?string $ownServer): bool
    {
        if ($this->freePlaces($server, $ownServer) === 0) {
            return false;
        }

        $rivals = array_filter($kept, fn (array $servers): bool => in_array($server, $servers, true));
        $shared = array_unique(array_merge(...array_values($rivals)));

        return $rivals === []
            || array_sum(array_map(fn (string $name): int => $this->freePlaces($name, $ownServer), $shared)) > count($rivals);
    }

    private function freePlaces(string $server, ?string $ownServer): int
    {
        return max(0, $this->awakeCap($server) - $this->awakeCount($server) + ($server === $ownServer ? 1 : 0));
    }

    private function isOverShare(?int $ownerUserId, int $ownPlaces = 0): bool
    {
        return $ownerUserId !== null
            && $this->awakeCountFor($ownerUserId) - $ownPlaces >= (int) config('yak.threads.person_awake_cap')
            && $this->anotherPersonWaits($ownerUserId);
    }

    /**
     * "Run next" keeps the next free place for its thread: the servers that each such thread may use. A thread over its
     * person's share could not take the place, so none is kept for it.
     *
     * @return list<list<string>>
     */
    private function serversOfPrioritised(Thread $thread): array
    {
        if ($thread->waiting_priority_at !== null) {
            return [];
        }

        $prioritised = Thread::query()->withoutGlobalScopes()
            ->where('status', ThreadStatus::Open->value)
            ->where('blocked_reason', ThreadBlockReason::WaitingForSandbox->value)
            ->whereNotNull('waiting_priority_at')
            ->whereKeyNot($thread->id)
            ->get()
            ->reject(fn (Thread $waiting): bool => $this->isOverShare($waiting->effectiveOwnerUserId()))
            ->all();

        return array_map(app(SandboxPlacement::class)->serversFor(...), array_values($prioritised));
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
        $placement = app(SandboxPlacement::class);

        return $waiting
            ->filter(fn (Thread $thread): bool => $thread->queued_for_slot_at === null || ($limits->allows($thread) && ! $placement->waitsForParentServer($thread)))
            ->map(fn (Thread $thread): int => (int) $thread->getAttribute('effective_owner_id'))
            ->unique()
            ->contains(fn (int $otherUserId): bool => $this->awakeCountFor($otherUserId) < $places);
    }

    /**
     * The oldest paused, idle, not busy sandbox that may be stopped for the reason. Without a given server a share looks
     * at every server, and the other reasons at the servers that the thread may use.
     */
    public function evictionCandidate(Thread $thread, EvictionReason $reason, ?string $server = null): ?Thread
    {
        if ($server !== null) {
            return $reason === EvictionReason::MemoryFloor && $this->awaitsReading($server) ? null : $this->oldestIdle($thread, $reason, [$server], isKnownToAnswer: true);
        }

        if ($reason === EvictionReason::MemoryFloor) {
            return $this->oldestIdle($thread, $reason, $this->serversShortOfMemory($thread));
        }

        if ($reason !== EvictionReason::GlobalCap) {
            return $this->oldestIdle($thread, $reason);
        }

        // A stop on a server that is short of memory frees no usable place, so such a server comes last.
        $servers = app(SandboxPlacement::class)->serversFor($thread);
        $short = array_values(array_filter($servers, $this->ramBelowFloor(...)));
        $ownServer = $this->placeServer($thread);
        // A stop on a server that is not full can only be for memory, so it waits for a newer reading there.
        $useful = array_values(array_filter($short, fn (string $name): bool => ! $this->awaitsReading($name) || $this->freePlaces($name, $ownServer) === 0));

        return $this->oldestIdle($thread, $reason, array_values(array_diff($servers, $short))) ?? $this->oldestIdle($thread, $reason, $useful);
    }

    /**
     * Whether a sandbox that nobody works in goes before the candidate, because its server is short of memory too. With only
     * the main server to choose from, memory waits until the place is free.
     */
    public function isShortWhereItStops(Thread $thread, EvictionReason $reason, Thread $candidate): bool
    {
        $server = $candidate->sandboxServer();

        return $reason === EvictionReason::GlobalCap
            && app(SandboxPlacement::class)->serversFor($thread) !== [SandboxReference::LOCAL]
            && $this->ramBelowFloor($server)
            && ! $this->awaitsReading($server);
    }

    /**
     * Something on the server stopped, so its last reading no longer says how much memory is free. A thread that waits for
     * that memory asks again when there is a newer one, which a runner writes every few seconds.
     */
    public function noteFreedMemory(string $server): void
    {
        $reading = app(SandboxServers::class)->reading($server);

        if ($reading !== null) {
            Cache::put("sandbox-memory-freed:{$server}", $reading->at, now()->addMinutes(5));

            if ($this->ramBelowFloor($server)) {
                HandOutSandboxPlacesJob::dispatch()->delay(10);
            }
        }
    }

    /** The memory of the main server is read live, so it never waits. Compares readings, because a runner has its own clock. */
    private function awaitsReading(string $server): bool
    {
        $reading = app(SandboxServers::class)->reading($server);

        return $reading !== null && (int) Cache::get("sandbox-memory-freed:{$server}") === $reading->at;
    }

    /**
     * @param  list<string>|null  $servers  null looks at every server
     * @param  bool  $isKnownToAnswer  the caller asked the servers already
     */
    private function oldestIdle(Thread $thread, EvictionReason $reason, ?array $servers = null, bool $isKnownToAnswer = false): ?Thread
    {
        $cutoff = now()->subMinutes((int) config('yak.threads.eviction_grace_minutes'));
        $ownerUserId = $thread->effectiveOwnerUserId();

        $candidates = $this->awakeThreads()
            ->where('threads.sandbox_state', ThreadSandboxState::Paused->value)
            ->where(fn (Builder $query) => $query->whereNull('threads.last_activity_at')->orWhere('threads.last_activity_at', '<=', $cutoff))
            ->when($servers !== null, fn (Builder $query) => $query->where(self::isOnServer(...($servers ?? []))))
            ->when($reason === EvictionReason::AutomationShare, fn (Builder $query) => $query->where(self::isOfAutomation(...)))
            ->when($reason === EvictionReason::PersonShare && $ownerUserId !== null, fn (Builder $query) => $query->whereRaw('coalesce(roots.owner_user_id, threads.owner_user_id) = ?', [$ownerUserId]))
            ->where('threads.id', '!=', $thread->id)
            ->orderBy('threads.last_activity_at')
            ->orderBy('threads.id')
            ->select('threads.*')
            ->get();

        // Nothing can be stopped on a server that does not answer.
        return $candidates->first(fn (Thread $candidate): bool => ($isKnownToAnswer || $this->answers($candidate->sandboxServer()))
            && ! $candidate->isSandboxBusy()
            && ! $candidate->sharesParentSandbox());
    }

    private function answers(string $server): bool
    {
        $servers = app(SandboxServers::class);

        return $servers->isReachable($server) && ! $servers->isPaused($server);
    }

    /**
     * The servers of the thread below the memory floor, or all of them when the memory came back in the meantime. None
     * while one of them waits for a newer reading: what stopped there may be enough.
     *
     * @return list<string>
     */
    public function serversShortOfMemory(Thread $thread): array
    {
        $servers = app(SandboxPlacement::class)->serversFor($thread);
        $short = array_values(array_filter($servers, $this->ramBelowFloor(...)));

        return array_any($short, $this->awaitsReading(...)) ? [] : ($short ?: $servers);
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
    public function isPoolUseOverWatermark(?float $usedPercent): bool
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
     * The used places of a person or of automations. An idle sandbox on a server that does not answer is left out: nothing
     * can stop it, so it would keep the share full until that server is back. A paused server is back within minutes, so
     * its sandboxes still count.
     *
     * @param  Closure(Builder<Thread>): Builder<Thread>  $isOfShare
     */
    private function countShare(Closure $isOfShare): int
    {
        $places = $this->countPlaces($this->withOwners()->where($isOfShare));
        $silent = $this->awakeThreads()->distinct()->pluck('threads.sandbox_host')
            ->filter(fn (?string $server): bool => filled($server) && ! app(SandboxServers::class)->isReachable($server))
            ->all();

        if ($silent === []) {
            return $places;
        }

        return $places - $this->awakeThreads()
            ->where($isOfShare)
            ->whereIn('threads.sandbox_host', $silent)
            ->get(['threads.*'])
            ->unique('sandbox_container')
            ->reject(fn (Thread $thread): bool => $thread->isSandboxBusy())
            ->count();
    }

    /**
     * Threads whose sandbox is on one of the servers. A missing host means the main server.
     *
     * @return Closure(Builder<Thread>): Builder<Thread>
     */
    private static function isOnServer(string ...$servers): Closure
    {
        return fn (Builder $query): Builder => in_array(SandboxReference::LOCAL, $servers, true)
            ? $query->where(fn (Builder $local) => $local->whereNull('threads.sandbox_host')->orWhereIn('threads.sandbox_host', ['', ...$servers]))
            : $query->whereIn('threads.sandbox_host', $servers);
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
