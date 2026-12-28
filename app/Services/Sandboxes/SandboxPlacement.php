<?php

namespace App\Services\Sandboxes;

use App\DataTransferObjects\SandboxReference;
use App\Enums\SandboxServerState;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\YakTask;
use App\Services\Threads\SandboxCapacity;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Chooses the server of a PR review and counts the places of reviews and repository setups. It shares the
 * lock of the thread sandboxes, so two starts never take the same place.
 */
class SandboxPlacement
{
    private const string SETUP_WAITS_KEY = 'sandbox-placement:setup-waits';

    /** A waiting setup asks again within this time, or its mark is gone. */
    private const int SETUP_WAITS_SECONDS = 60;

    private const int AVOID_MINUTES = 60;

    public function __construct(
        private readonly SandboxServers $servers,
        private readonly TemplateCopies $copies,
        private readonly SandboxCapacity $capacity,
    ) {}

    /** Writes the chosen server to the task. Null when every server that may take it is full. */
    public function placeReview(YakTask $task, Repository $repository): ?string
    {
        return $this->locked(function () use ($task, $repository): ?string {
            $server = $this->bestRunner($task, $repository);

            if ($server === null && ! Cache::has(self::SETUP_WAITS_KEY) && $this->hasLocalPlace($task)) {
                $server = SandboxReference::LOCAL;
            }

            if ($server !== null) {
                $task->forceFill(['sandbox_host' => $server])->saveQuietly();
            }

            return $server;
        });
    }

    /** A setup that gets no place keeps reviews off the main server, so the next free place is its own. */
    public function placeSetup(YakTask $task): bool
    {
        return $this->locked(function () use ($task): bool {
            if (! $this->hasLocalPlace($task)) {
                Cache::put(self::SETUP_WAITS_KEY, $task->id, self::SETUP_WAITS_SECONDS);

                return false;
            }

            // The mark of another setup stays.
            if (Cache::get(self::SETUP_WAITS_KEY) === $task->id) {
                Cache::forget(self::SETUP_WAITS_KEY);
            }

            return $task->forceFill(['sandbox_host' => SandboxReference::LOCAL])->saveQuietly();
        }) ?? false;
    }

    /** For one hour, this task does not go to this server again. */
    public function avoid(YakTask $task, string $server): void
    {
        Cache::put($this->avoidKey($task, $server), true, now()->addMinutes(self::AVOID_MINUTES));
    }

    /** The reviews and setups that run on the server. A task without a host is on the main server. */
    public function oneShotCount(string $server, ?YakTask $except = null): int
    {
        return YakTask::query()
            ->withoutGlobalScopes()
            ->whereIn('mode', [TaskMode::Review, TaskMode::Setup])
            ->where('status', TaskStatus::Running)
            ->where(fn (Builder $query) => $server === SandboxReference::LOCAL
                ? $query->whereNull('sandbox_host')->orWhereIn('sandbox_host', ['', SandboxReference::LOCAL])
                : $query->where('sandbox_host', $server))
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->id))
            ->count();
    }

    /**
     * Null when the lock stays taken: there is no place now, and the caller asks again later.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $take
     * @return TResult|null
     */
    private function locked(Closure $take): mixed
    {
        try {
            return Cache::lock('sandbox-places', 30)->block(20, $take);
        } catch (LockTimeoutException) {
            return null;
        }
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

        if ($reading === null || $this->servers->isPaused($server) || Cache::has($this->avoidKey($task, $server))) {
            return null;
        }

        $count = $this->oneShotCount($server, $task);

        if ($runner->review_cap !== null && $count >= $runner->review_cap) {
            return null;
        }

        if ($this->capacity->ramBelowFloor($server) || $this->capacity->poolOverWatermark($server) || $this->copies->sourceFor($repository, $server) === null) {
            return null;
        }

        // A runner writes its own reading, so no number in it is safe to divide by.
        return max(
            $runner->review_cap === null ? 0 : $count / $runner->review_cap,
            $reading->load1 / max(1, $reading->cpuThreads),
            ($reading->memoryTotal - $reading->memoryAvailable) / max(1, $reading->memoryTotal),
        );
    }

    private function avoidKey(YakTask $task, string $server): string
    {
        return "sandbox-placement:avoid:{$task->id}:{$server}";
    }
}
