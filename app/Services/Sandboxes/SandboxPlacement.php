<?php

namespace App\Services\Sandboxes;

use App\DataTransferObjects\HostReading;
use App\DataTransferObjects\SandboxReference;
use App\Enums\PlacementReason;
use App\Enums\SandboxServerState;
use App\Enums\SandboxWarmupState;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TemplateCopyStatus;
use App\Enums\ThreadSandboxState;
use App\Jobs\Middleware\LimitsConcurrentSetups;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\SandboxWarmup;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\SandboxCapacity;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Chooses the server of a PR review, says which servers may hold a thread's sandbox, and counts the places
 * of reviews and repository setups. It shares the lock of the thread sandboxes, so two starts never take the
 * same place.
 *
 * One server as a choice saw it. The numbers are percent, and null for a server that gave no reading. `full` is the highest of them.
 *
 * @phpstan-type Compared array{server: string, awake: int, cap: int, cpu: ?int, memory: ?int, full: ?int, result: string}
 */
class SandboxPlacement
{
    /** The waiting setups: task id to the time its mark ends. Read and written under the lock only. */
    private const string WAITING_SETUPS_KEY = 'sandbox-placement:waiting-setups';

    /** Each refusal renews the mark. */
    private const int WAITING_SETUP_MINUTES = 30;

    /** The number of queue workers, so a runner without a limit still gets a share of a burst. */
    private const int WORKERS = 8;

    /** Longer than the day a review job may wait and retry, so a review tries each runner at most once. */
    private const int AVOID_HOURS = 25;

    /** Longer than one start of a sandbox takes on all runners, so a start tries each of them at most once. */
    private const int THREAD_AVOID_HOURS = 1;

    /** "Run next" keeps a free place for its thread. */
    public const string KEPT_PLACE = 'Kept for another thread';

    public const string HAS_ROOM = 'Has room';

    /** @var array<string, mixed>|null */
    private ?array $kept = null;

    public function __construct(
        private readonly SandboxServers $servers,
        private readonly TemplateCopies $copies,
        private readonly SandboxCapacity $capacity,
        private readonly SandboxManager $sandboxes,
    ) {}

    /**
     * The servers that may hold the thread's sandbox, best first. It says nothing about free places, which
     * {@see SandboxCapacity::takePlace()} checks per server.
     *
     * @return non-empty-list<string>
     */
    public function serversFor(Thread $thread): array
    {
        $parent = $thread->sandboxParent();

        if ($parent !== null) {
            return $this->serversFor($parent);
        }

        if ($thread->isBoundToServer()) {
            return [$thread->sandboxServer()];
        }

        return $this->serversForNew($thread);
    }

    /**
     * The servers for a new sandbox of the thread, best first, whatever server its old one is on.
     *
     * @return non-empty-list<string>
     */
    public function serversForNew(Thread $thread): array
    {
        $servers = $this->serversOfParent($thread);

        if ($servers !== []) {
            return $servers;
        }

        $readings = array_filter($this->threadRunners($thread->repo), fn (string $server): bool => $this->mayTry($thread, $server), ARRAY_FILTER_USE_KEY);

        if ($readings === []) {
            return [SandboxReference::LOCAL];
        }

        $taken = $this->capacity->placeServer($thread);

        if ($taken !== null && ($taken === SandboxReference::LOCAL || isset($readings[$taken]))) {
            return [$taken];
        }

        $servers = $this->bestFirst($readings);
        // The sandbox that was warmed for this thread is ready, which is worth more than an emptier server.
        $warm = $this->warmServer($thread);

        return in_array($warm, $servers, true) ? array_values(array_unique([$warm, ...$servers])) : $servers;
    }

    /** This one reads each value once, so a choice and its reason come from the same numbers. Keep it for one decision only. */
    public function readingOnce(): self
    {
        $placement = clone $this;
        $placement->kept = [];

        return $placement;
    }

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $read
     * @return TValue
     */
    private function keep(string $key, Closure $read): mixed
    {
        if ($this->kept === null) {
            return $read();
        }

        if (! array_key_exists($key, $this->kept)) {
            $this->kept[$key] = $read();
        }

        return $this->kept[$key];
    }

    /**
     * Why the thread's new sandbox goes to the server, by the rules of {@see self::serversForNew()}. Ask the same
     * {@see self::readingOnce()} that made the choice, before the thread takes its place, which would count in the numbers.
     *
     * @param  array<string, string>  $passed  the servers that came first and could not take it, with the reason
     * @return array{reason: PlacementReason, compared: list<Compared>}
     */
    public function explain(Thread $thread, string $chosen, array $passed): array
    {
        if ($this->serversOfParent($thread) !== []) {
            return ['reason' => PlacementReason::Parent, 'compared' => []];
        }

        $isWarm = $this->warmServer($thread) === $chosen;
        $measures = $this->measures();
        $isAnyOpen = $passed !== [];
        $compared = [];

        foreach ($measures as $server => $measure) {
            $closed = $server === $chosen || isset($passed[$server]) ? null : $this->whyClosedTo($thread, $server);
            $isAnyOpen = $isAnyOpen || ($closed === null && $server !== $chosen);
            $order = $measure['full'] <=> $measures[$chosen]['full'];

            $compared[] = $this->compared($server, $measure, match (true) {
                $server === $chosen => 'Chosen',
                isset($passed[$server]) => $passed[$server],
                $closed !== null => $closed,
                $order === 0 => 'As full',
                $order < 0 => 'Less full, not warm',
                default => 'Fuller',
            });
        }

        return [
            'reason' => match (true) {
                $isWarm => PlacementReason::WarmSandbox,
                ! $isAnyOpen => PlacementReason::OnlyOption,
                $passed !== [] => PlacementReason::NextBest,
                default => PlacementReason::LeastFull,
            },
            'compared' => $compared,
        ];
    }

    /**
     * What keeps the thread off each server now, {@see self::HAS_ROOM} when nothing does. Empty when only the server of its
     * parent will do. For a list of threads, ask one {@see self::readingOnce()}.
     *
     * @return list<Compared>
     */
    public function compareForWaiting(Thread $thread): array
    {
        if ($this->serversOfParent($thread) !== []) {
            return [];
        }

        $compared = [];

        foreach ($this->measures() as $server => $measure) {
            $compared[] = $this->compared($server, $measure, $this->whyClosedTo($thread, $server) ?? match (true) {
                $measure['awake'] >= $measure['cap'] => SandboxCapacity::NO_FREE_PLACE,
                $this->capacity->ramBelowFloor($server) => SandboxCapacity::TOO_LITTLE_MEMORY,
                default => self::HAS_ROOM,
            });
        }

        return $compared;
    }

    /** Why the server may not take a new sandbox of the thread, however full it is. Null when it may. */
    private function whyClosedTo(Thread $thread, string $server): ?string
    {
        if ($server === SandboxReference::LOCAL) {
            return null;
        }

        $closed = $this->keep("closed:{$server}", function () use ($server): ?string {
            $row = SandboxServer::query()->where('name', $server)->first();

            return $row === null ? 'Takes no threads' : $this->whyClosed($row, $this->reading($server));
        });

        return $closed
            ?? $this->keep("template:{$server}:{$thread->repo}", function () use ($server, $thread): ?string {
                $repository = $this->copiedRepository($thread->repo);

                return match (true) {
                    $repository === null => 'Takes no thread of this repository',
                    $this->copies->sourceFor($repository, $server) === null => 'No template of this repository',
                    default => null,
                };
            })
            ?? ($this->mayTry($thread, $server) ? null : 'A start failed there before');
    }

    /**
     * How full each server is now, as shares. The shares are null for a server that gives no reading.
     *
     * @return array<string, array{awake: int, cap: int, cpu: ?float, memory: ?float, full: ?float}>
     */
    private function measures(): array
    {
        return $this->keep('measures', function (): array {
            $measures = [];

            foreach ($this->servers->names() as $server) {
                $reading = $this->reading($server);
                $awake = $this->capacity->awakeCount($server);
                $cap = $this->capacity->awakeCap($server);

                $measures[$server] = [
                    'awake' => $awake,
                    'cap' => $cap,
                    'cpu' => $reading === null ? null : $this->loadShare($reading),
                    'memory' => $reading === null ? null : $this->memoryShare($reading),
                    'full' => $reading === null ? null : $this->fullness($awake, $cap, $reading),
                ];
            }

            return $measures;
        });
    }

    /**
     * @param  array{awake: int, cap: int, cpu: ?float, memory: ?float, full: ?float}  $measure
     * @return Compared
     */
    private function compared(string $server, array $measure, string $result): array
    {
        // The disk cache counts as free memory, which can make more free than there is.
        $percent = fn (?float $share): ?int => $share === null ? null : (int) round(max(0, $share) * 100);

        return [
            'server' => $server,
            'awake' => $measure['awake'],
            'cap' => $measure['cap'],
            'cpu' => $percent($measure['cpu']),
            'memory' => $percent($measure['memory']),
            'full' => $percent($measure['full']),
            'result' => $result,
        ];
    }

    /**
     * Where a sub-thread can start from the sandbox of its parent. Empty when it has none to start from.
     *
     * @return list<string>
     */
    private function serversOfParent(Thread $thread): array
    {
        $copied = $this->parentToCopy($thread);

        return $copied === null || ! $this->canBeCopied($copied)
            ? []
            : array_values(array_filter($this->serversFor($copied), fn (string $server): bool => $this->mayTry($thread, $server)));
    }

    private function mayTry(Thread $thread, string $server): bool
    {
        return $server === SandboxReference::LOCAL || ! Cache::has($this->avoidKey($thread, $server));
    }

    private function warmServer(Thread $thread): ?string
    {
        return SandboxWarmup::query()->where('thread_id', $thread->id)->where('state', '!=', SandboxWarmupState::Adopted)->first()?->sandboxServer();
    }

    /**
     * Whether a sub-thread may start from the sandbox of its parent, which happens on the server of that sandbox: not while
     * that server drains, is paused or does not answer. How full it is says nothing here. A parent without a sandbox may
     * still get one elsewhere.
     */
    public function canBeCopied(Thread $parent): bool
    {
        $server = $parent->sandboxServer();

        return $server === SandboxReference::LOCAL
            || ! $parent->isBoundToServer()
            || ($this->servers->isReachable($server)
                && ! $this->servers->isPaused($server)
                && SandboxServer::query()->where('name', $server)->where('state', SandboxServerState::Draining)->doesntExist());
    }

    /** Whether the sub-thread could start on no free place now, because only a copy of its parent will do. */
    public function waitsForParentServer(Thread $child): bool
    {
        $parent = $child->opens_pull_request ? null : $this->parentToCopy($child);

        return $parent !== null && ! $this->canBeCopied($parent);
    }

    /** The parent whose sandbox the first sandbox of the thread is a copy of. */
    private function parentToCopy(Thread $thread): ?Thread
    {
        // A start that failed before the first turn is tried again as a copy, also when its sandbox was deleted meanwhile.
        if (! $thread->isChild() || $thread->startsFromTemplate || ($thread->sandbox_state !== ThreadSandboxState::None && $thread->runs()->exists())) {
            return null;
        }

        return Thread::query()->withoutGlobalScopes()->whereKey($thread->parent_thread_id)->where('repo', $thread->repo)->first();
    }

    /**
     * The servers that may hold a new sandbox of the repository, best first, by the same rules as {@see self::serversFor()}.
     *
     * @return non-empty-list<string>
     */
    public function serversForRepository(Repository $repository): array
    {
        $readings = $this->threadRunners($repository->slug);

        return $readings === [] ? [SandboxReference::LOCAL] : $this->bestFirst($readings);
    }

    /**
     * The runners and the main server, the least full first.
     *
     * @param  array<string, HostReading>  $readings
     * @return non-empty-list<string>
     */
    private function bestFirst(array $readings): array
    {
        $readings[SandboxReference::LOCAL] = $this->localReading();
        $fullness = [];

        foreach ($readings as $server => $reading) {
            $fullness[$server] = $this->fullness($this->capacity->awakeCount($server), $this->capacity->awakeCap($server), $reading);
        }

        $servers = array_keys($fullness);
        // The main server also runs the app, so it comes last among equals.
        usort($servers, fn (string $a, string $b): int => [$fullness[$a], $a === SandboxReference::LOCAL, $a] <=> [$fullness[$b], $b === SandboxReference::LOCAL, $b]);

        return $servers;
    }

    /**
     * The servers that take new threads now, the main server first. A runner without a copy of any repository that may go
     * there takes none yet.
     *
     * @return non-empty-list<string>
     */
    public function serversTakingThreads(): array
    {
        $runners = array_filter(array_keys($this->openRunners()), $this->holdsThreadTemplate(...));

        return [SandboxReference::LOCAL, ...array_values($runners)];
    }

    private function holdsThreadTemplate(string $server): bool
    {
        $copied = SandboxTemplateCopy::query()->where('server', $server)->where('status', TemplateCopyStatus::Ready)->whereNotNull('repository_id')->pluck('repository_id');

        return Repository::query()->withoutVisibilityScope()->whereKey($copied)->get()
            ->contains(fn (Repository $repository): bool => ! $repository->hasDatasetVersion() && $this->copies->sourceFor($repository, $server) !== null);
    }

    /** Writes the chosen server to the task. Null when every server that may take it is full. */
    public function placeReview(YakTask $task, Repository $repository): ?string
    {
        return $this->locked(function () use ($task, $repository): ?string {
            $server = $this->bestRunner($task, $repository);

            if ($server === null && $this->hasLocalReviewPlace($task)) {
                $server = SandboxReference::LOCAL;
            }

            if ($server !== null) {
                $task->forceFill(['sandbox_host' => $server])->saveQuietly();
            }

            return $server;
        });
    }

    /** The same question without the lock. It takes no place, so the answer can be old a moment later. */
    public function hasReviewPlace(YakTask $task, Repository $repository): bool
    {
        return $this->hasLocalReviewPlace($task) || $this->bestRunner($task, $repository) !== null;
    }

    /** A setup that gets no place keeps reviews off the main server, so the next free place is its own. */
    public function placeSetup(YakTask $task): bool
    {
        return $this->locked(function () use ($task): bool {
            $waiting = $this->waitingSetups();
            unset($waiting[$task->id]);

            $hasPlace = $this->hasLocalPlace($task);

            if (! $hasPlace) {
                $waiting[$task->id] = now()->addMinutes(self::WAITING_SETUP_MINUTES)->getTimestamp();
            }

            Cache::put(self::WAITING_SETUPS_KEY, $waiting, now()->addMinutes(self::WAITING_SETUP_MINUTES));

            if (! $hasPlace) {
                return false;
            }

            return $task->forceFill(['sandbox_host' => SandboxReference::LOCAL])->saveQuietly();
        }) ?? false;
    }

    /** This task, or a new sandbox of this thread, does not go to this server again. */
    public function avoid(YakTask|Thread $work, string $server): void
    {
        Cache::put($this->avoidKey($work, $server), true, now()->addHours($work instanceof Thread ? self::THREAD_AVOID_HOURS : self::AVOID_HOURS));
    }

    /** The thread has its sandbox, so its next one may go anywhere again. */
    public function stopAvoiding(Thread $thread): void
    {
        Cache::deleteMultiple(SandboxServer::query()->pluck('name')->map(fn (string $server): string => $this->avoidKey($thread, $server))->all());
    }

    /** The reviews and setups that run on the server. A task without a host has no place yet. */
    public function oneShotCount(string $server, ?YakTask $except = null): int
    {
        return YakTask::query()
            ->withoutGlobalScopes()
            ->whereIn('mode', TaskMode::withoutThread())
            ->where('status', TaskStatus::Running)
            ->where('sandbox_host', $server)
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->id))
            ->count();
    }

    /**
     * The running PR reviews of each server that has one, in one query for all of them.
     *
     * @return array<string, int>
     */
    public function reviewCounts(): array
    {
        /** @var array<string, int> */
        return YakTask::query()
            ->withoutGlobalScopes()
            ->whereIn('mode', TaskMode::reviewWork())
            ->where('status', TaskStatus::Running)
            ->whereNotNull('sandbox_host')
            ->pluck('sandbox_host')
            ->countBy()
            ->all();
    }

    /**
     * Null when the lock stays taken: there is no place now, and the caller asks again later.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $take
     * @return TResult|null
     */
    public function locked(Closure $take, int $waitSeconds = 20): mixed
    {
        try {
            return Cache::lock('sandbox-places', 30)->block($waitSeconds, $take);
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /** @return array<int, int> */
    private function waitingSetups(): array
    {
        /** @var array<int, int> $waiting */
        $waiting = Cache::get(self::WAITING_SETUPS_KEY, []);

        return array_filter($waiting, fn (int $until): bool => $until > now()->getTimestamp());
    }

    private function hasLocalReviewPlace(YakTask $task): bool
    {
        return ! $this->isSetupWaiting() && $this->hasLocalPlace($task);
    }

    /**
     * A mark counts only while its task still waits, so a cancelled or failed setup blocks nobody. It does not
     * count either while LimitsConcurrentSetups holds that setup back: it could not take the place it keeps free.
     */
    private function isSetupWaiting(): bool
    {
        $waiting = $this->waitingSetups();

        return $waiting !== [] && $this->setUpRepositoryCount() < LimitsConcurrentSetups::MAX_RUNNING && YakTask::query()
            ->withoutGlobalScopes()
            ->whereKey(array_keys($waiting))
            ->where(fn (Builder $query) => $query
                ->where('status', TaskStatus::Pending)
                ->orWhere(fn (Builder $unplaced) => $unplaced
                    ->where('status', TaskStatus::Running)
                    ->where(fn (Builder $host) => $host->whereNull('sandbox_host')->orWhere('sandbox_host', '!=', SandboxReference::LOCAL))))
            ->exists();
    }

    /** The repositories whose setup has its place. One that is only asking does not count yet. */
    private function setUpRepositoryCount(): int
    {
        return YakTask::query()
            ->withoutGlobalScopes()
            ->where('mode', TaskMode::Setup)
            ->where('status', TaskStatus::Running)
            ->where('sandbox_host', SandboxReference::LOCAL)
            ->distinct()
            ->count('repo');
    }

    /** The task is Running already when it asks, so it does not count itself. */
    private function hasLocalPlace(YakTask $task): bool
    {
        return $this->oneShotCount(SandboxReference::LOCAL, $task) < (int) config('yak.sandbox.one_shot_places');
    }

    /** The allowed runner with the least load. Equal runners go by name. */
    private function bestRunner(YakTask $task, Repository $repository): ?string
    {
        $runners = SandboxServer::query()
            ->where('name', '!=', SandboxReference::LOCAL)
            ->where('state', SandboxServerState::Active)
            ->where('accepts_reviews', true)
            ->orderBy('name')
            ->get();

        $best = null;
        $bestScore = INF;

        foreach ($runners as $runner) {
            $score = $this->score($runner, $task, $repository);

            if ($score !== null && $score < $bestScore) {
                [$best, $bestScore] = [$runner->name, $score];
            }
        }

        return $best;
    }

    /** How full the runner is, or null when it may not take this review. */
    private function score(SandboxServer $runner, YakTask $task, Repository $repository): ?float
    {
        $server = $runner->name;
        $reading = $this->servers->reading($server);

        if ($reading === null || ! $this->servers->hasNetwork($server) || $this->servers->isPaused($server) || Cache::has($this->avoidKey($task, $server))) {
            return null;
        }

        $count = $this->oneShotCount($server, $task);

        if ($runner->review_cap !== null && $count >= $runner->review_cap) {
            return null;
        }

        if (! $this->capacity->hasRoom($reading) || $this->copies->sourceFor($repository, $server) === null) {
            return null;
        }

        return $this->fullness($count, $runner->review_cap ?? self::WORKERS, $reading);
    }

    /** The highest of the used places, the load and the used memory, each as a share of what there is. */
    private function fullness(int $count, int $limit, HostReading $reading): float
    {
        // A runner writes its own reading, so no number in it is safe to divide by.
        return max(
            $count / max(1, $limit),
            $this->loadShare($reading),
            $this->memoryShare($reading),
        );
    }

    private function loadShare(HostReading $reading): float
    {
        return $reading->load1 / max(1, $reading->cpuThreads);
    }

    private function memoryShare(HostReading $reading): float
    {
        return ($reading->memoryTotal - $reading->memoryAvailable) / max(1, $reading->memoryTotal);
    }

    private function reading(string $server): ?HostReading
    {
        return $server === SandboxReference::LOCAL
            ? $this->localReading()
            : $this->keep("reading:{$server}", fn (): ?HostReading => $this->servers->reading($server));
    }

    /** The numbers of the main server, whose load comes as a share already. */
    private function localReading(): HostReading
    {
        return $this->keep('reading:local', fn (): HostReading => new HostReading(now()->getTimestamp(), $this->sandboxes->totalMemoryBytes(), $this->sandboxes->availableMemoryBytes(), $this->sandboxes->cpuUsedRatio(), 1, null, null));
    }

    /**
     * The runners that may take a new sandbox of the repository, with their readings. The workspace has no copy anywhere, so
     * its threads get none.
     *
     * @return array<string, HostReading>
     */
    private function threadRunners(string $repo): array
    {
        $readings = $this->openRunners();

        if ($readings === []) {
            return [];
        }

        $repository = $this->copiedRepository($repo);

        if ($repository === null) {
            return [];
        }

        return array_filter($readings, fn (string $server): bool => $this->copies->sourceFor($repository, $server) !== null, ARRAY_FILTER_USE_KEY);
    }

    /** The repository when runners may hold copies of it. Its data is on the main server only, when it has any. */
    private function copiedRepository(string $repo): ?Repository
    {
        $repository = Repository::query()->withoutVisibilityScope()->where('slug', $repo)->first();

        return $repository === null || $repository->hasDatasetVersion() ? null : $repository;
    }

    /**
     * The runners that take new threads, whatever the repository, with their readings.
     *
     * @return array<string, HostReading>
     */
    private function openRunners(): array
    {
        $runners = SandboxServer::query()
            ->where('name', '!=', SandboxReference::LOCAL)
            ->where('state', SandboxServerState::Active)
            ->where('accepts_threads', true)
            ->get();
        $readings = [];

        foreach ($runners as $runner) {
            $reading = $this->reading($runner->name);

            if ($reading !== null && $this->whyClosed($runner, $reading) === null) {
                $readings[$runner->name] = $reading;
            }
        }

        return $readings;
    }

    /** Why the runner takes no new thread of any repository. Null when it does. */
    private function whyClosed(SandboxServer $runner, ?HostReading $reading): ?string
    {
        return match (true) {
            $runner->state === SandboxServerState::Draining => 'Draining',
            ! $runner->accepts_threads => 'Takes no threads',
            $reading === null => 'No answer',
            ! $this->servers->hasNetwork($runner->name) => 'No network',
            $this->servers->isPaused($runner->name) => 'Incus does not respond',
            $this->capacity->isPoolUseOverWatermark($reading->poolUsedPercent()) => 'Disk too full',
            default => null,
        };
    }

    private function avoidKey(YakTask|Thread $work, string $server): string
    {
        return 'sandbox-placement:avoid:' . ($work instanceof Thread ? 'thread-' : '') . "{$work->id}:{$server}";
    }
}
