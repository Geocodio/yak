<?php

namespace App\Services\Macs;

use App\Enums\BuildMacState;
use App\Enums\MacRunState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Exceptions\MacRunRefused;
use App\Models\BuildMac;
use App\Models\MacRun;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\RepositoryConfig;
use App\Services\Threads\ThreadTurns;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The line of Mac runs, and what each Mac must do. A family (a root thread and its sub-threads) has one VM and one
 * active run at a time, and its oldest waiting run decides which thread's VM stays.
 *
 * Every change happens under one lock, and each change of state is also conditional on the state it was read in.
 */
class MacLine
{
    public const int MAX_FILES_BYTES = 1024 ** 3;

    public const int MAX_MINUTES = 120;

    public const int MAX_COMMAND_BYTES = 16 * 1024;

    public const int MAX_PATHS = 50;

    public const int MAX_PATH_CHARACTERS = 255;

    /** A VM without a run for this long is deleted. */
    private const int IDLE_MINUTES = 20;

    /** A claimed run that takes longer than this to start is lost. */
    private const int STARTING_MINUTES = 30;

    /** How long past its own limit a running run may take to report its end. */
    private const int GRACE_MINUTES = 5;

    /** A run whose stop the Mac has not confirmed for this long is stopped without it. */
    private const int STOP_MINUTES = 2;

    /** After a pause of the sweep longer than this, Yak may have missed the reports, so no Mac counts as silent. */
    private const int SWEEP_GAP_SECONDS = 60;

    private const string SWEPT_AT = 'mac-line:swept-at';

    /** Set while the last sweep saw no Mac that can serve, and no report since showed one. */
    private const string NONE_CAN_SERVE = 'mac-line:none-can-serve';

    public function __construct(
        private readonly MacAccess $access,
        private readonly MacRunFiles $files,
        private readonly RepositoryConfig $config,
    ) {}

    /**
     * Queues a command of the thread, and takes the archive over.
     *
     * It must not be called inside a database transaction: the line's lock ends before an outer commit does.
     *
     * @param  list<string>  $paths
     *
     * @throws MacRunRefused
     */
    public function queue(Thread $thread, string $command, array $paths, string $archivePath, int $minutes = 60): MacRun
    {
        // Hashing and moving a large archive happen before the lock: they must not hold up the reports.
        $staged = null;

        try {
            $bytes = (int) filesize($archivePath);
            $isTooLarge = $bytes > self::MAX_FILES_BYTES;
            $sha256 = $isTooLarge ? '' : (string) hash_file('sha256', $archivePath);
            $staged = $isTooLarge ? null : $this->files->stage($archivePath);

            return $this->locked(function () use ($thread, $command, $paths, $staged, $minutes, $bytes, $sha256): MacRun {
                $refusal = $this->access->refusal($thread);

                if ($refusal !== null) {
                    throw new MacRunRefused($refusal);
                }

                $macs = BuildMac::query()->get();

                if (! $this->anyAnswers($macs)) {
                    throw new MacRunRefused('No Mac answers right now. Finish without one and tell the person.');
                }

                if (! $this->anyCanServe($macs, MacRun::query()->whereIn('state', MacRunState::ACTIVE)->pluck('build_mac_id')->all())) {
                    throw new MacRunRefused('No Mac can take work right now. Finish without one and tell the person.');
                }

                if (MacRun::query()->where('thread_id', $thread->id)->whereIn('state', MacRunState::UNFINISHED)->exists()) {
                    throw new MacRunRefused('This thread already has a Mac run. Wait for it with mac_wait.');
                }

                if ($bytes > self::MAX_FILES_BYTES) {
                    throw new MacRunRefused('The files are larger than 1 GB.');
                }

                if ($minutes < 1 || $minutes > self::MAX_MINUTES) {
                    throw new MacRunRefused('A Mac run takes 1 to 120 minutes.');
                }

                if (strlen($command) > self::MAX_COMMAND_BYTES) {
                    throw new MacRunRefused('The command is longer than 16 KB. Put it in a script in the repository.');
                }

                if (count($paths) > self::MAX_PATHS || array_any($paths, fn (string $path): bool => mb_strlen($path) > self::MAX_PATH_CHARACTERS)) {
                    throw new MacRunRefused('A Mac run takes at most 50 paths of 255 characters.');
                }

                $run = MacRun::query()->create([
                    'thread_id' => $thread->id,
                    'family_thread_id' => $this->familyOf($thread),
                    'task_run_id' => TaskRun::query()->withoutGlobalScopes()->where('thread_id', $thread->id)->whereIn('turn_state', ThreadTurns::ACTIVE_STATES)->latest('id')->value('id'),
                    'user_id' => $this->access->personFor($thread)?->id,
                    'command' => $command,
                    'setup' => $this->setupOf($thread),
                    'paths' => $paths,
                    'minutes' => $minutes,
                    'files_bytes' => $bytes,
                    'files_sha256' => $sha256,
                ]);

                // Thrown inside the transaction, so that no row stays.
                if (! $this->files->store($run, (string) $staged)) {
                    throw new RuntimeException("Could not store the files of Mac run {$run->id}.");
                }

                return $run;
            });
        } finally {
            // Gone already unless the files were never staged.
            $this->files->discard($archivePath);

            if ($staged !== null) {
                $this->files->discard($staged);
            }
        }
    }

    /** The place of a waiting run in the line: 1 is next. */
    public function placeInLine(MacRun $run): int
    {
        return MacRun::query()->where('state', MacRunState::Waiting)->where('id', '<', $run->id)->count() + 1;
    }

    /**
     * Takes the report of a Mac, and answers with what it must do now.
     *
     * @param  array{version: string, macos: string, xcode: ?string, slots: int, memory_bytes: int, free_disk_bytes: int, problem: ?string, vms: list<string>, runs: list<array{id: int, state: string}>}  $report
     * @return array{run: ?MacRun, stopRuns: list<int>, deleteVms: list<string>}
     */
    public function ordersFor(BuildMac $mac, array $report): array
    {
        return $this->locked(function () use ($mac, $report): array {
            $mac->update([
                ...array_intersect_key($report, array_flip(['version', 'macos', 'xcode', 'slots', 'memory_bytes', 'free_disk_bytes', 'problem', 'vms'])),
                'last_reported_at' => now(),
            ]);

            $unfinished = $this->unfinishedRuns();
            $listed = array_column($report['runs'], 'state', 'id');

            foreach ($unfinished->filter(fn (MacRun $run): bool => $run->state->isActive() && $run->build_mac_id === $mac->id) as $run) {
                if (! isset($listed[$run->id])) {
                    $this->end($run, MacRunState::Failed, null, 'The Mac restarted during the run, or never received it.');
                } elseif ($run->state === MacRunState::Starting && $listed[$run->id] === 'running') {
                    $this->change($run, ['state' => MacRunState::Running, 'started_at' => now()]);
                }
            }

            $enabled = $this->enabledRepositories();
            $this->settle($unfinished, $enabled);

            $mine = $unfinished->filter(fn (MacRun $run): bool => $run->state->isActive() && $run->build_mac_id === $mac->id);
            $stopRuns = array_values(array_diff(
                array_keys($listed),
                $mine->whereNull('stop_requested_at')->pluck('id')->all(),
            ));

            // This Mac is read again among all of them, so that it counts with what it just reported.
            $macs = BuildMac::query()->get();
            $threads = Thread::query()->withoutGlobalScopes()
                ->whereIn('public_id', $macs->flatMap(fn (BuildMac $each): array => $each->vmThreadIds())->all())
                ->get(['id', 'public_id', 'root_thread_id', 'status', 'repo'])
                ->keyBy('public_id');
            $lastFinished = MacRun::query()->toBase()
                ->whereIn('thread_id', $threads->pluck('id'))
                ->whereNotNull('finished_at')
                ->groupBy('thread_id')
                ->selectRaw('thread_id, max(finished_at) as finished_at')
                ->pluck('finished_at', 'thread_id')
                ->all();

            if ($mac->canServe($mine->isNotEmpty())) {
                Cache::forget(self::NONE_CAN_SERVE);
            }

            $deleteVms = $this->idleVmsToDelete($mac, $unfinished, $threads, $lastFinished, $enabled);
            $run = $mac->takesWork() ? $this->claim($mac, $macs, $unfinished, $threads, $lastFinished, $deleteVms) : null;

            return ['run' => $run, 'stopRuns' => $stopRuns, 'deleteVms' => $deleteVms];
        });
    }

    /** A waiting run ends at once; the Mac of an active one is told to stop it. */
    public function stop(MacRun $run): void
    {
        $this->locked(function () use ($run): void {
            $current = MacRun::query()->find($run->id);

            if ($current?->state === MacRunState::Waiting) {
                $this->end($current, MacRunState::Stopped);
            } elseif ($current?->state->isActive()) {
                $this->requestStop($current);
            }
        });
    }

    /** Ends an active run. False when the run is not active. */
    public function finish(MacRun $run, MacRunState $state, ?int $exitCode, ?string $error): bool
    {
        return $this->locked(function () use ($run, $state, $exitCode, $error): bool {
            $current = MacRun::query()->find($run->id);

            return $current !== null && $current->state->isActive() && $this->end($current, $state, $exitCode, $error);
        });
    }

    /** Ends the runs that no Mac will end. */
    public function sweep(): void
    {
        $this->locked(function (): void {
            $sweptAt = Cache::get(self::SWEPT_AT);
            Cache::forever(self::SWEPT_AT, now()->getTimestamp());
            $trustsSilence = $sweptAt !== null && $sweptAt >= now()->subSeconds(self::SWEEP_GAP_SECONDS)->getTimestamp();

            $unfinished = $this->unfinishedRuns();
            $this->settle($unfinished, $this->enabledRepositories());
            $macs = BuildMac::query()->get()->keyBy('id');

            foreach ($unfinished->filter(fn (MacRun $run): bool => $run->state->isActive()) as $run) {
                $mac = $macs->get($run->build_mac_id);

                if ($run->stop_requested_at?->lt(now()->subMinutes(self::STOP_MINUTES)) === true) {
                    $this->end($run, MacRunState::Stopped);
                } elseif ($mac === null || ($trustsSilence && ! $mac->answers())) {
                    $this->end($run, MacRunState::Failed, null, 'The Mac stopped answering.');
                } elseif ($this->isPastItsLimit($run)) {
                    $this->end($run, MacRunState::Failed, null, 'The run took longer than its limit.');
                }
            }

            $busyMacIds = $unfinished->filter(fn (MacRun $run): bool => $run->state->isActive())->pluck('build_mac_id')->all();
            // One bad report is not enough: a deleted VM, for one, may show before the disk that it freed.
            $sawNoneCanServe = Cache::pull(self::NONE_CAN_SERVE, false);
            $noneCanServe = $trustsSilence && ! $this->anyCanServe($macs, $busyMacIds);

            if ($noneCanServe) {
                Cache::forever(self::NONE_CAN_SERVE, true);
            }

            $error = match (true) {
                // After a pause, the Mac that can serve may not have reported yet: the next sweep judges the waiting runs.
                ! $trustsSilence => null,
                ! $this->anyAnswers($macs) => 'No Mac answers.',
                $noneCanServe && $sawNoneCanServe => 'No Mac can take work right now.',
                default => null,
            };

            if ($error !== null) {
                foreach ($unfinished->where('state', MacRunState::Waiting) as $run) {
                    $this->end($run, MacRunState::Failed, null, $error);
                }
            }
        });

        $this->files->discardAbandoned();
    }

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $change
     * @return TReturn
     */
    private function locked(Closure $change): mixed
    {
        return Cache::lock('mac-line', 30)->block(10, fn (): mixed => DB::transaction($change));
    }

    /** @return Collection<int, MacRun> oldest first */
    private function unfinishedRuns(): Collection
    {
        // Every report reads these under the lock, so the long text columns of threads and turns stay out.
        return MacRun::query()->whereIn('state', MacRunState::UNFINISHED)->with(['thread:id,public_id,root_thread_id,status,repo', 'taskRun:id,turn_state'])->orderBy('id')->get();
    }

    /** @return \Illuminate\Support\Collection<string, int> the slugs of the repositories with Mac builds on, as keys */
    private function enabledRepositories(): \Illuminate\Support\Collection
    {
        return Repository::query()->withoutVisibilityScope()->where('mac_builds_enabled', true)->pluck('slug')->flip();
    }

    /**
     * Ends or stops the runs that nobody waits for.
     *
     * @param  Collection<int, MacRun>  $unfinished
     * @param  \Illuminate\Support\Collection<string, int>  $enabled
     */
    private function settle(Collection $unfinished, \Illuminate\Support\Collection $enabled): void
    {
        foreach ($unfinished as $run) {
            $thread = $run->thread;
            $isAbandoned = $thread === null
                || $thread->status === ThreadStatus::Closed
                || ! $enabled->has($thread->repo)
                || in_array($run->taskRun?->turn_state, [TurnState::Failed, TurnState::Interrupted, TurnState::StoppedByGuard], true);

            if (! $isAbandoned) {
                continue;
            }

            if ($run->state === MacRunState::Waiting) {
                $this->end($run, MacRunState::Stopped);
            } elseif ($run->state->isActive()) {
                $this->requestStop($run);
            }
        }
    }

    /**
     * The VMs of this Mac that have no active run on it and are not needed any more.
     *
     * @param  Collection<int, MacRun>  $unfinished
     * @param  \Illuminate\Support\Collection<string, Thread>  $threads  by public id
     * @param  array<int|string, mixed>  $lastFinished  by thread id
     * @param  \Illuminate\Support\Collection<string, int>  $enabled
     * @return list<string>
     */
    private function idleVmsToDelete(BuildMac $mac, Collection $unfinished, \Illuminate\Support\Collection $threads, array $lastFinished, \Illuminate\Support\Collection $enabled): array
    {
        $waiting = $unfinished->where('state', MacRunState::Waiting);
        $idleSince = now()->subMinutes(self::IDLE_MINUTES)->toDateTimeString();

        $mayBeInUse = $this->runsInUnknownVm($mac, $unfinished);

        return array_values(array_filter($mac->vmThreadIds(), function (string $vm) use ($mac, $unfinished, $waiting, $threads, $lastFinished, $idleSince, $enabled, $mayBeInUse): bool {
            $thread = $threads->get($vm);

            if ($thread === null) {
                return ! $mayBeInUse;
            }

            $active = $unfinished->first(fn (MacRun $run): bool => $run->state->isActive() && $run->thread_id === $thread->id);

            // While another Mac runs the thread, this copy goes, so that it does not live on beside the used one.
            if ($active !== null) {
                return $active->build_mac_id !== $mac->id;
            }

            if ($thread->status === ThreadStatus::Closed || ! $enabled->has($thread->repo)) {
                return true;
            }

            $own = $waiting->firstWhere('thread_id', $thread->id);
            $other = $waiting->first(fn (MacRun $run): bool => $run->family_thread_id === $this->familyOf($thread) && $run->thread_id !== $thread->id);

            if ($other !== null && ($own === null || $other->id < $own->id)) {
                return true;
            }

            return $own === null && (! isset($lastFinished[$thread->id]) || $lastFinished[$thread->id] < $idleSince);
        }));
    }

    /**
     * Gives the Mac the oldest waiting run that it can run. When that run needs a new VM and there is no room, the VM
     * that is idle longest is added to `$deleteVms`, and no younger run may take the room.
     *
     * @param  Collection<int, BuildMac>  $macs
     * @param  Collection<int, MacRun>  $unfinished
     * @param  \Illuminate\Support\Collection<string, Thread>  $threads  by public id
     * @param  array<int|string, mixed>  $lastFinished  by thread id
     * @param  list<string>  $deleteVms
     */
    private function claim(BuildMac $mac, Collection $macs, Collection $unfinished, \Illuminate\Support\Collection $threads, array $lastFinished, array &$deleteVms): ?MacRun
    {
        $active = $unfinished->filter(fn (MacRun $run): bool => $run->state->isActive());
        $busyFamilies = $active->pluck('family_thread_id')->flip();
        $vms = $mac->vmThreadIds();
        $taken = $this->takenSlots($mac, $active);

        foreach ($unfinished->where('state', MacRunState::Waiting) as $run) {
            $thread = $run->thread;

            if ($thread === null || $busyFamilies->has($run->family_thread_id) || $this->isHeldElsewhere($run, $thread, $mac, $macs, $threads)) {
                continue;
            }

            if (! in_array($thread->public_id, $vms, true) && ($taken >= $mac->slots || ! $mac->hasDiskForVm())) {
                // Another Mac takes the run without deleting anything, so a younger run may still use this one.
                if ($this->anotherHasRoom($mac, $macs, $active)) {
                    continue;
                }

                // A VM that this answer deletes already makes room, which the next report shows.
                if ($deleteVms !== []) {
                    return null;
                }

                $mayBeInUse = $this->runsInUnknownVm($mac, $active);
                $idle = collect($vms)
                    ->reject(fn (string $vm): bool => $mayBeInUse && ! $threads->has($vm))
                    ->reject(fn (string $vm): bool => $active->contains(fn (MacRun $other): bool => $other->build_mac_id === $mac->id && $other->thread?->public_id === $vm))
                    ->sortBy(fn (string $vm): string => (string) ($lastFinished[$threads->get($vm)->id ?? 0] ?? ''));

                if ($idle->isEmpty()) {
                    continue;
                }

                $deleteVms = [$idle->first()];

                return null;
            }

            if (in_array($thread->public_id, $deleteVms, true)) {
                continue;
            }

            if ($this->change($run, ['state' => MacRunState::Starting, 'build_mac_id' => $mac->id, 'claimed_at' => now()])) {
                return $run;
            }
        }

        return null;
    }

    /**
     * The slots of the Mac that are not free. A claimed run takes its slot before the Mac reports the VM.
     *
     * @param  Collection<int, MacRun>  $active
     */
    private function takenSlots(BuildMac $mac, Collection $active): int
    {
        $claimed = $active->where('build_mac_id', $mac->id)->map(fn (MacRun $run): ?string => $run->thread?->public_id)->filter();

        return count(array_unique([...$mac->vmThreadIds(), ...$claimed->all()]));
    }

    /**
     * Whether another Mac can start a new VM now.
     *
     * @param  Collection<int, BuildMac>  $macs
     * @param  Collection<int, MacRun>  $active
     */
    private function anotherHasRoom(BuildMac $mac, Collection $macs, Collection $active): bool
    {
        return $macs->contains(fn (BuildMac $each): bool => $each->id !== $mac->id && $each->takesWork() && $each->hasDiskForVm() && $this->takenSlots($each, $active) < $each->slots);
    }

    /**
     * Whether the run must wait for, or go to, a VM that another report has to deal with.
     *
     * @param  Collection<int, BuildMac>  $macs
     * @param  \Illuminate\Support\Collection<string, Thread>  $threads  by public id
     */
    private function isHeldElsewhere(MacRun $run, Thread $thread, BuildMac $mac, Collection $macs, \Illuminate\Support\Collection $threads): bool
    {
        return $macs->contains(function (BuildMac $each) use ($run, $thread, $mac, $threads): bool {
            foreach ($each->vmThreadIds() as $vm) {
                if ($vm === $thread->public_id) {
                    // A Mac that holds a copy itself does not wait for the other one.
                    if (! in_array($vm, $mac->vmThreadIds(), true) && $each->takesWork()) {
                        return true;
                    }

                    continue;
                }

                $other = $threads->get($vm);

                if ($other !== null && $this->familyOf($other) === $run->family_thread_id && $each->takesWork()) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Whether an active run of this Mac lost its thread. Its VM is then one of the unknown threads.
     *
     * @param  Collection<int, MacRun>  $runs
     */
    private function runsInUnknownVm(BuildMac $mac, Collection $runs): bool
    {
        return $runs->contains(fn (MacRun $run): bool => $run->state->isActive() && $run->build_mac_id === $mac->id && $run->thread === null);
    }

    private function familyOf(Thread $thread): int
    {
        return $thread->root_thread_id ?? $thread->id;
    }

    /** @param  Collection<int, BuildMac>  $macs */
    private function anyAnswers(Collection $macs): bool
    {
        return $macs->contains(fn (BuildMac $mac): bool => $mac->state === BuildMacState::Active && $mac->answers());
    }

    /**
     * @param  Collection<int, BuildMac>  $macs
     * @param  array<mixed>  $busyMacIds  the Macs with an active run
     */
    private function anyCanServe(Collection $macs, array $busyMacIds): bool
    {
        return $macs->contains(fn (BuildMac $mac): bool => $mac->canServe(in_array($mac->id, $busyMacIds, true)));
    }

    private function isPastItsLimit(MacRun $run): bool
    {
        return $run->state === MacRunState::Starting
            ? $run->claimed_at?->lt(now()->subMinutes(self::STARTING_MINUTES)) === true
            : $run->started_at?->lt(now()->subMinutes($run->minutes + self::GRACE_MINUTES)) === true;
    }

    private function setupOf(Thread $thread): ?string
    {
        $repository = Repository::query()->withoutVisibilityScope()->where('slug', $thread->repo)->firstOrFail();

        return $this->config->fromStorage($repository)->data('config.yml')['mac']['setup'] ?? null;
    }

    private function requestStop(MacRun $run): void
    {
        if ($run->stop_requested_at === null) {
            $this->change($run, ['stop_requested_at' => now()]);
        }
    }

    /** A run that was asked to stop ends as stopped, however it ended. */
    private function end(MacRun $run, MacRunState $state, ?int $exitCode = null, ?string $error = null): bool
    {
        $ended = $this->change($run, [
            'state' => $run->stop_requested_at === null ? $state : MacRunState::Stopped,
            'exit_code' => $exitCode,
            'error' => $error,
            'finished_at' => now(),
        ]);

        if ($ended) {
            DB::afterCommit(fn () => $this->files->forget($run));
        }

        return $ended;
    }

    /**
     * Writes the change only when the run is still in the state it was read in, and brings the model up to date.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function change(MacRun $run, array $attributes): bool
    {
        $changed = MacRun::query()->whereKey($run->id)->where('state', $run->state)->update($attributes) === 1;

        if ($changed) {
            $run->forceFill($attributes)->syncOriginal();
        }

        return $changed;
    }
}
