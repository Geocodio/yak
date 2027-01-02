<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\SandboxWake;
use App\Enums\EvictionReason;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Exceptions\DatasetCommandFailed;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxNotCreated;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Sandboxes\DeleteUnnamedSandboxJob;
use App\Models\Repository;
use App\Models\SandboxEviction;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ask\AskSandboxes;
use App\Services\Datasets\DatasetClones;
use App\Services\Sandboxes\LostServers;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Stacks\ResearchChildRunner;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\Preview\ThreadPreviewActivity;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\Repos\RepositorySetupProgress;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * The thread sandbox lifecycle: wake, pause when idle, stop and destroy. Each
 * operation records the new state on the thread rows sharing the container.
 */
class ThreadSandbox
{
    private const TOUCH_THROTTLE_SECONDS = 30;

    /**
     * Longer than the sum of the limits of the commands inside: the data step (300 s deadline, 360 s with the quick
     * commands after it), the settle step (60 s) and the start. A killed worker blocks
     * wakes of that thread until the lock expires.
     */
    private const LOCK_SECONDS = 1500;

    public const AFTER_TURN_HOLDER = 'after-turn';

    /** Seconds the sweep leaves a sandbox alone after its work could not be pushed. */
    private const PRESERVE_BACKOFF_SECONDS = 3600;

    /** How long a data copy may fail to leave before a destroy goes on without the check for unsaved work. */
    private const DATA_STUCK_GIVE_UP_SECONDS = 86400;

    public function __construct(
        private SandboxManager $sandboxes,
        private SandboxCapacity $capacity,
        private BrokerStreams $streams,
        private SessionFileSync $sessions,
        private WipPreserver $wip,
        private SandboxRestorer $restorer,
        private AuthProxyPlaceholders $placeholders,
        private DatasetClones $datasetClones,
        private ThreadPreviewDevServer $previewServer,
        private RefreshTriggers $triggers,
        private RepositoryTemplateDrift $templateDrift,
    ) {}

    public function touch(Thread $thread): void
    {
        if (Cache::add("thread-sandbox:touch:{$thread->id}", true, self::TOUCH_THROTTLE_SECONDS)) {
            $thread->forceFill(['last_activity_at' => now()])->save();
        }
    }

    /**
     * Records a live terminal, ssh session or editor. Turn-end pause skips the thread until the flag expires.
     */
    public function markSessionOpen(Thread $thread): void
    {
        $this->touch($thread);
        Cache::put($this->sessionKey($thread), true, (int) config('yak.threads.session_activity_seconds'));
    }

    public function hasOpenSession(Thread $thread): bool
    {
        return Cache::has($this->sessionKey($thread));
    }

    /**
     * Keeps every pause off the sandbox while work runs in it. Each holder has its own entry, so one holder's release
     * leaves another's hold in place; the after-turn work shares the default holder, which the listener sets and the
     * finisher releases. The TTL frees a hold that a crashed job left.
     */
    public function holdAwake(Thread $thread, int $seconds, string $holder = self::AFTER_TURN_HOLDER): void
    {
        $this->updateHolds($thread, function (array $holds) use ($holder, $seconds): array {
            $holds[$holder] = now()->getTimestamp() + $seconds;

            return $holds;
        });
    }

    public function releaseHold(Thread $thread, string $holder = self::AFTER_TURN_HOLDER): void
    {
        $this->updateHolds($thread, function (array $holds) use ($holder): array {
            unset($holds[$holder]);

            return $holds;
        });
    }

    public function isHeld(Thread $thread): bool
    {
        return $this->liveHolds($thread) !== [];
    }

    /**
     * Whether Yak is changing the sandbox now, or has already put it to sleep or removed it. Incus calls a container
     * running until its stop has ended, so a command that fails in it does not say why. The lock is read first: an
     * operation records the new state before it lets go of the lock.
     */
    public function isChangingOrGone(Thread $thread): bool
    {
        $owner = $thread->sharesParentSandbox() ? $thread->sandboxParent() : $thread;

        return $owner === null
            || SandboxCapacity::isLocked(SandboxCapacity::sandboxLockName($owner))
            || $owner->fresh()?->sandbox_state !== ThreadSandboxState::Running;
    }

    public function pauseIfIdle(Thread $thread): void
    {
        if ($thread->sharesParentSandbox()) {
            return;
        }

        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            $thread->refresh();

            if ($thread->sandbox_state !== ThreadSandboxState::Running || $this->isHeld($thread) || $thread->isSandboxBusy() || app(ThreadPreviewActivity::class)->isActive($thread) || $this->hasOpenSession($thread) || $this->previewServer->isStarting($thread)) {
                return;
            }

            $this->sandboxes->pause($thread);
            $this->record($thread, ThreadSandboxState::Paused);
        } finally {
            $lock->release();
        }
    }

    public function stop(Thread $thread, bool $preserveWork = false): void
    {
        if ($thread->sharesParentSandbox()) {
            $this->releaseResearchChild($thread);

            return;
        }

        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            $this->stopLocked($thread, $preserveWork);
        } finally {
            $lock->release();
        }
    }

    /**
     * Ends the runner without touching the sandbox or the stored session, so the next turn starts a runner that
     * reads the session file as it is on disk. A paused sandbox is left alone: its runner is frozen and the wake
     * path ends it.
     */
    public function endRunner(Thread $thread): void
    {
        $thread->refresh();

        if ($thread->runner_state === RunnerState::None || $thread->sandbox_state !== ThreadSandboxState::Running) {
            return;
        }

        $this->streams->command(ThreadChannel::for($thread), ['type' => 'end']);
        $this->waitForRunnerExit($thread, (int) config('yak.threads.stop_timeout_seconds'));
        $thread->forceFill(['runner_state' => RunnerState::None])->save();
    }

    /**
     * @param  bool  $isStrict  For a sandbox that was not idle for long. It stays while a terminal, an editor or after-turn work is in it, and when it has files that no push would save or cannot be checked for them. A turn that waits in the line for a place does not keep it: it gets a new sandbox.
     */
    public function destroy(Thread $thread, bool $preserveWork = true, bool $isStrict = false): void
    {
        $this->destroyUnlessHeld($thread, $preserveWork, $isStrict);
    }

    /**
     * The same as {@see destroy()}. False when something else holds the sandbox, so nothing was looked at.
     *
     * @param  (Closure(): bool)|null  $isStillWanted  Asked right before the delete, because saving takes minutes. When it says no, the sandbox goes back to the state it was in.
     */
    public function destroyUnlessHeld(Thread $thread, bool $preserveWork = true, bool $isStrict = false, ?Closure $isStillWanted = null): bool
    {
        if ($thread->sharesParentSandbox()) {
            $this->releaseResearchChild($thread);

            return true;
        }

        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return false;
        }

        try {
            $thread->refresh();

            // Also on the main server: a first start that was cut off left a container there that nothing else deletes.
            if ($thread->hasUndeletedCopy() || ($thread->sandbox_state === ThreadSandboxState::None && $thread->sandbox_container !== null)) {
                try {
                    $this->sandboxes->destroy($thread);
                } catch (Throwable $exception) {
                    report($exception);
                    $this->leaveCopy($thread);
                }

                $this->recordDestroyed($thread);

                return true;
            }

            if ($thread->isSandboxBusy(ignoresWaitingTurn: $isStrict) || ! $this->exists($thread) || ($preserveWork && Cache::has($this->preserveBackoffKey($thread)))) {
                return true;
            }

            if ($isStrict && $this->isUsedOutsideTurns($thread)) {
                return true;
            }

            // A stopped sandbox that waits for the owner of a private thread is not woken to find that out again.
            if ($preserveWork && $thread->sandbox_state === ThreadSandboxState::Stopped && ThreadPublishGuard::hasHeldWork($thread)) {
                return true;
            }

            $isWoken = null;

            // Deleting a thread discards its sandbox as is: nothing is synced or pushed, so the branch stays untouched.
            if ($preserveWork) {
                $priorState = $thread->sandbox_state;

                try {
                    $isWoken = $this->wakeForPreserveUnlessDataStops($thread);
                } catch (Throwable $exception) {
                    if ($this->forgetIfMissing($thread)) {
                        return true;
                    }

                    throw $exception;
                }

                // The data copy cannot leave yet: the wake stopped before the sandbox changed state, so the work stays and the sweep retries.
                if ($isWoken === null || ($isStrict && ! $isWoken)) {
                    $this->forgetIfMissing($thread);

                    return true;
                }

                if ($isWoken) {
                    try {
                        $this->syncSession($thread);
                    } catch (Throwable $exception) {
                        Log::warning('Session sync failed while destroying a thread sandbox', ['thread' => $thread->id, 'error' => $exception->getMessage()]);

                        if ($isStrict) {
                            $this->wip->rememberUnsavedConversation($thread);
                            $this->restorePriorState($thread, $priorState);

                            return true;
                        }
                    }
                }

                $isHeld = $isWoken ? $this->preserveWork($thread, $isStrict) : false;

                // Never destroy a sandbox whose work could not be pushed; the sweep retries.
                if ($isHeld === null) {
                    if ($this->forgetIfMissing($thread)) {
                        return true;
                    }

                    $this->restorePriorState($thread, $priorState);

                    return true;
                }

                // The only copy of the work waits here, stopped, until the owner publishes it or deletes the thread.
                if ($isHeld) {
                    $this->restorePriorState($thread, ThreadSandboxState::Stopped);
                    $thread->update(['runner_state' => RunnerState::None]);

                    return true;
                }

                // Saving takes minutes, and somebody can have come in since.
                if (($isStrict && $this->isUsedOutsideTurns($thread)) || ($isStillWanted !== null && ! $isStillWanted())) {
                    $this->restorePriorState($thread, $priorState);

                    return true;
                }
            }

            // The reasons come from the copy, so they are read before the copy is deleted.
            $uncheckedNote = $isWoken === false ? $this->uncheckedNote($thread) : null;

            $this->deleteContainer($thread);
            $this->forgetSandbox($thread);

            if ($uncheckedNote !== null) {
                Thread::withoutGlobalScopes()->whereKey($thread->id)->update(['sandbox_deleted_unchecked_reason' => $uncheckedNote]);
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    /** A delete can end with an error, or too late, after Incus deleted the container. */
    private function deleteContainer(Thread $thread): void
    {
        try {
            $this->sandboxes->destroy($thread);
        } catch (Throwable $exception) {
            if (! $this->isContainerGone($thread)) {
                throw $exception;
            }

            report($exception);
        }
    }

    /** Whether Incus says that there is no such container. False when it gives no answer. */
    private function isContainerGone(Thread $thread): bool
    {
        try {
            return $this->sandboxes->reconcile($thread) === ThreadSandboxState::Destroyed;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /** Whether the row names a sandbox that nobody starts or deletes right now, and Incus has no such container. */
    private function isMissing(Thread $thread): bool
    {
        return in_array($thread->sandbox_state, [ThreadSandboxState::Running, ThreadSandboxState::Paused, ThreadSandboxState::Stopped], true)
            && $this->isContainerGone($thread);
    }

    /** Asked after a failure, and before a turn is let into a sandbox that runs. True when the thread has no sandbox any more. */
    private function forgetIfMissing(Thread $thread): bool
    {
        if (! $this->isMissing($thread)) {
            return false;
        }

        $this->forgetMissingSandbox($thread);

        return true;
    }

    /**
     * The container went away without Yak: somebody deleted it, its server was set up again, or a worker died in a delete.
     * What was not pushed went with it, so nothing may offer it any more.
     */
    private function forgetMissingSandbox(Thread $thread): void
    {
        $server = $thread->sandboxServer() === SandboxReference::LOCAL ? 'the main server' : $thread->sandboxServer();
        Log::warning('The container of a thread sandbox is gone', ['thread' => $thread->id, 'container' => $thread->sandbox_container, 'server' => $server, 'recorded' => $thread->sandbox_state->value]);

        foreach ($this->sharing($thread) as $loser) {
            if (! LostServers::noteMissingSandbox($loser, $server) && $loser->unpushed_commits_error === null) {
                continue;
            }

            $loser->forceFill(['unpushed_commits_error' => null, 'unpushed_commits_attempts' => 0, 'unpushed_commits_at' => null])->save();
            rescue(fn () => app(ThreadActions::class)->recordByYak($loser, 'changes.lost', $server));
        }

        $this->wip->forgetFailure($thread);
        Cache::forget($this->preserveBackoffKey($thread));
        $this->forgetSandbox($thread->refresh());
    }

    /** What is left to do when the container is gone. */
    private function forgetSandbox(Thread $thread): void
    {
        $this->datasetClones->destroyFor($thread);
        $this->recordDestroyed($thread);
        $this->revokeSharedPlaceholders($thread);
        Cache::forget($this->dataStuckKey($thread));
    }

    /**
     * Everybody who is about to use a sandbox comes through here: a turn, a terminal, an SSH connection, a teleport. So
     * its GitHub token changes here too, for a thread that became private while its sandbox was asleep.
     */
    public function ensureAwake(Thread $thread): SandboxWake
    {
        if ($thread->sharesParentSandbox()) {
            return $this->ensureAwake(Thread::query()->withoutGlobalScopes()->findOrFail($thread->parent_thread_id));
        }

        $wake = $this->wake($thread);

        if ($wake->ready) {
            app(ThreadGitHubCredentials::class)->ensureFresh($thread);
        }

        return $wake;
    }

    private function wake(Thread $thread): SandboxWake
    {
        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return SandboxWake::wakingElsewhere();
        }

        try {
            $thread->refresh();
            $lost = app(LostServers::class);

            if ($lost->isLost($thread)) {
                $lost->block($thread);

                return SandboxWake::serverUnreachable();
            }

            // A first sandbox that was never finished holds no work, so its silent server does not hold the thread up.
            if ($thread->hasUndeletedCopy() && ! app(SandboxServers::class)->isReachable($thread->sandboxServer())) {
                $this->leaveCopy($thread);
            }

            if ($thread->sandbox_state === ThreadSandboxState::Running) {
                $this->forgetIfMissing($thread);
            }

            if ($this->isRestoreUnfinished($thread)) {
                return $this->restoreAwake($thread);
            }

            $isAsleep = in_array($thread->sandbox_state, [ThreadSandboxState::Paused, ThreadSandboxState::Stopped], true);

            try {
                return $this->wakeRecorded($thread);
            } catch (Throwable $exception) {
                // Asked only after a failure, so that a resume stays fast.
                if (! $isAsleep || ! $this->forgetIfMissing($thread->refresh())) {
                    throw $exception;
                }

                report($exception);

                return $this->restoreAwake($thread);
            }
        } finally {
            $lock->release();
        }
    }

    /** Wakes the sandbox as its row describes it. */
    private function wakeRecorded(Thread $thread): SandboxWake
    {
        if ($thread->needs_sandbox_restart) {
            if (in_array($thread->sandbox_state, [ThreadSandboxState::Running, ThreadSandboxState::Paused], true)) {
                $this->restartLocked($thread, null);

                return SandboxWake::ready();
            }

            if ($thread->sandbox_state === ThreadSandboxState::Stopped) {
                $this->sandboxes->setMemoryLimit($thread, (string) config('yak.sandbox.memory_limit', '8GB'));
                $thread->forceFill(['needs_sandbox_restart' => false])->save();
            }
        }

        return match ($thread->sandbox_state) {
            ThreadSandboxState::Running => SandboxWake::ready(),
            ThreadSandboxState::Starting => SandboxWake::wakingElsewhere(),
            ThreadSandboxState::Paused => $this->resume($thread),
            ThreadSandboxState::Stopped => $this->startStopped($thread),
            ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed => $this->restoreAwake($thread),
        };
    }

    /**
     * Whether Incus says that the thread's own container is stopped, whatever the row says. False when Incus does not answer.
     */
    public function hasStopped(Thread $thread): bool
    {
        if ($thread->sandbox_container === null || $thread->sharesParentSandbox()) {
            return false;
        }

        try {
            return $this->sandboxes->reconcile($thread) === ThreadSandboxState::Stopped;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Stops and starts the container, which ends every process left in it, under the given memory limit
     * or the normal one. Files and Claude's session stay on the container disk. False when the sandbox is
     * shared or another sandbox operation holds the lock.
     */
    public function restart(Thread $thread, ?string $memoryLimit = null): bool
    {
        if ($thread->sharesParentSandbox()) {
            return false;
        }

        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return false;
        }

        try {
            $this->restartLocked($thread, $memoryLimit);

            return true;
        } finally {
            $lock->release();
        }
    }

    private function restartLocked(Thread $thread, ?string $memoryLimit): void
    {
        // Incus refuses to resume or stop a container that is already stopped.
        if (! $this->hasStopped($thread)) {
            if ($thread->sandbox_state === ThreadSandboxState::Paused) {
                $this->sandboxes->resume($thread);
                $this->record($thread, ThreadSandboxState::Running);
            }

            $this->sandboxes->stop($thread, (int) config('yak.threads.stop_timeout_seconds'));
        }

        try {
            $this->prepareData($thread, true);
        } catch (Throwable $exception) {
            $this->record($thread, ThreadSandboxState::Stopped);

            throw $exception;
        }

        $this->sandboxes->setMemoryLimit($thread, $memoryLimit ?? (string) config('yak.sandbox.memory_limit', '8GB'));
        $this->sandboxes->start($thread);
        $this->datasetClones->settleStarted($thread, $this->containerOf($thread));
        $this->record($thread, ThreadSandboxState::Running);

        $thread->forceFill(['runner_state' => RunnerState::None, 'needs_sandbox_restart' => false]);
        app(SandboxMemory::class)->containerRestarted($thread);
        $thread->save();
        $this->runColdStart($thread);
    }

    /**
     * A research child owns no container: its runner is killed, its worktree
     * and config directory go, its placeholder is revoked and it lets go of
     * the parent's container. The container itself is never touched.
     */
    private function releaseResearchChild(Thread $child): void
    {
        $parent = Thread::query()->withoutGlobalScopes()->findOrFail($child->parent_thread_id);

        $channel = ThreadChannel::for($child);
        $this->streams->command($channel, ['type' => 'kill']);

        if (in_array($parent->sandbox_state, [ThreadSandboxState::Running, ThreadSandboxState::Paused], true)) {
            try {
                $this->sessions->syncFromSandbox($child);
            } catch (Throwable $exception) {
                Log::warning('Syncing a research child session before release failed', ['thread' => $child->id, 'error' => $exception->getMessage()]);
            }

            try {
                $this->sandboxes->exec($parent, ['bash', '-c', 'git worktree remove --force "$1"; chmod -R u+w "$1" 2>/dev/null; rm -rf "$1" "$2"', 'bash', ResearchChildRunner::worktreePath($child), $child->claude_config_dir]);
            } catch (Throwable $exception) {
                Log::warning('Dropping a research worktree failed', ['thread' => $child->id, 'error' => $exception->getMessage()]);
            }
        }

        $this->placeholders->revoke($child);
        // The broker deletes the streams itself, after it ended the runner.
        $this->closeChannels($child);
        $child->forceFill([
            'sandbox_container' => null,
            'sandbox_host' => null,
            'sandbox_ip' => null,
            'sandbox_state' => ThreadSandboxState::Destroyed,
            'sandbox_state_changed_at' => now(),
            'runner_state' => RunnerState::None,
        ])->save();
    }

    private function resume(Thread $thread): SandboxWake
    {
        $this->sandboxes->resume($thread);
        $this->record($thread, ThreadSandboxState::Running);

        return SandboxWake::ready();
    }

    /**
     * Builds the first sandbox of a sub-thread, whose starter took its place already. A terminal that opens meanwhile waits
     * for the lock instead of restoring too. Waits for a place when its server failed and no other one has room. Not ready
     * when a step failed or something else holds the lock.
     */
    public function build(Thread $child): SandboxWake
    {
        $lock = Cache::lock(SandboxCapacity::sandboxLockName($child), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return SandboxWake::wakingElsewhere();
        }

        try {
            while (true) {
                try {
                    return $this->restorer->restore($child) ? SandboxWake::ready() : new SandboxWake(false, false, false);
                } catch (SandboxNotCreated) {
                    $this->capacity->leavePlace($child);

                    if (! $this->takePlace($child)) {
                        return SandboxWake::waitingForSlot();
                    }
                }
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Gives up the sandbox of a thread whose server gives no answer, with everything in it that is not on GitHub: the
     * thread and all that share the sandbox have none after it, and their turns start again from the prompt. Each step
     * can run twice. False when something else holds the sandbox.
     *
     * @param  User|null  $confirmedBy  who said that the only copy of unpublished work may go
     * @param  bool  $isRemoval  the thread itself is deleted, which discards its work anyway
     *
     * @throws ThreadActionRefused when the server answers after all, or the sandbox has the only copy of work that nobody gave up
     */
    public function abandon(Thread $thread, ?User $confirmedBy = null, bool $isRemoval = false): bool
    {
        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return false;
        }

        /** @var list<Lock> $turnLocks */
        $turnLocks = [];

        try {
            if (! $thread->refresh()->isWithoutSandbox()) {
                if (! app(LostServers::class)->isLost($thread)) {
                    throw ThreadActionRefused::because(ThreadActionRefused::SERVER_ANSWERS, ThreadActionRefused::SERVER_ANSWERS_SENTENCE);
                }

                $assertMayGo = function () use ($thread, $confirmedBy, $isRemoval): void {
                    if (! $isRemoval) {
                        app(LostServers::class)->assertMayLoseOnlyCopy($thread, $confirmedBy);
                    }
                };
                $assertMayGo();

                // A worker that starts a turn in this sandbox right now would write into rows that change under it.
                foreach ($this->sharing($thread) as $sharer) {
                    $turn = ThreadTurns::activeTurn($sharer);
                    $turnLock = $turn === null ? null : ThreadTurns::advanceLock($turn);

                    if ($turnLock?->get() === false) {
                        return false;
                    }

                    $turnLocks = array_values(array_filter([...$turnLocks, $turnLock]));
                }

                try {
                    app(ThreadGitHubCredentials::class)->leaveSandbox($thread, array_values($this->sharing($thread)->modelKeys()));
                } catch (LockTimeoutException) {
                    return false;
                }

                // Ending the tokens can take a while, and what follows ends the turns in the sandbox.
                $assertMayGo();
                $this->revokeSharedPlaceholders($thread);

                foreach ($this->sharing($thread) as $sharer) {
                    $this->closeChannels($sharer);
                }

                $this->letGo($thread, $assertMayGo);
            }

            return true;
        } finally {
            foreach ($turnLocks as $turnLock) {
                $turnLock->release();
            }

            $lock->release();
        }
    }

    /** The thread lets go of a container that could not be deleted. A job deletes it, because it can hold private files. */
    private function leaveCopy(Thread $thread): void
    {
        DeleteUnnamedSandboxJob::dispatch($thread->sandboxServer(), (string) $thread->sandbox_container);
        // The place was on that server too, and would count for the main server without one.
        $thread->forceFill(['sandbox_container' => null, 'sandbox_host' => null, 'sandbox_ip' => null, 'place_taken_at' => null])->save();
    }

    /** @param  Closure(): void  $assertMayGo  throws when the sandbox has work that nobody gave up */
    private function letGo(Thread $thread, Closure $assertMayGo): void
    {
        $old = SandboxReference::of($thread);
        $ids = $this->sharing($thread)->pluck('id');
        /** @var list<object> $events */
        $events = [];
        /** @var list<Thread> $losers */
        $losers = [];

        // Before the rows change, so a crash in between leaves a job that finds the name in use, and no lost container.
        DeleteUnnamedSandboxJob::dispatch($old->server, $old->container);
        app(SandboxPlacement::class)->avoid($thread, $old->server);

        $leftAt = now()->getTimestamp();

        DB::transaction(function () use ($assertMayGo, $thread, $old, $ids, $leftAt, &$events, &$losers): void {
            $sharers = Thread::withoutGlobalScopes()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            $assertMayGo();

            foreach ($sharers as $sharer) {
                if ($sharer->unpushed_commits_error !== null || TaskRun::query()->where('thread_id', $sharer->id)->whereNotNull('saving_since')->exists()) {
                    $losers[] = $sharer;
                }

                $sharer->forceFill([
                    'sandbox_container' => null,
                    'sandbox_host' => null,
                    'sandbox_ip' => null,
                    'sandbox_state' => ThreadSandboxState::Destroyed,
                    'sandbox_state_changed_at' => now(),
                    'runner_state' => RunnerState::None,
                    'runner_restart_at' => null,
                    'oom_restart' => null,
                    'needs_sandbox_restart' => false,
                    'left_sandbox_servers' => [...$sharer->left_sandbox_servers ?? [], $old->server => $leftAt],
                    // Above every generation of the old runner, so its late lines count as old, also with a new sandbox there.
                    'runner_generation' => $leftAt,
                    'applied_generation' => $leftAt,
                    'applied_sequence' => 0,
                    // The commits that could not be pushed are gone with the sandbox.
                    'unpushed_commits_error' => null,
                    'unpushed_commits_attempts' => 0,
                    'unpushed_commits_at' => null,
                ]);
                app(ThreadTurns::class)->startOver($sharer, $events);
                $sharer->save();
            }

            $thread->restoreSteps()->delete();
        });

        $thread->refresh();
        $this->wip->forgetFailure($thread);
        Cache::forget($this->preserveBackoffKey($thread));
        app(TurnFinisher::class)->dispatch($events);
        // The finisher of the turn ends its task as failed, see LostServers::lostChangesSentence().
        collect($losers)->each(fn (Thread $loser) => rescue(fn () => app(ThreadActions::class)->recordByYak($loser, 'changes.lost', $old->server)));
        $ids->each(fn (int $id) => ThreadShowChanged::publish($id));
    }

    /** Rebuilds the sandbox, or resumes a restore that failed part way. True when the sandbox runs after it. */
    public function restore(Thread $thread): bool
    {
        return $this->restoreIfNeeded($thread)?->ready === true && $thread->sandbox_state === ThreadSandboxState::Running;
    }

    /**
     * Restores only while a restore is still needed, checked under the sandbox lock: a removed sandbox or a
     * failed restore. Null when the lock is held by a removal or another wake.
     */
    public function restoreIfNeeded(Thread $thread): ?SandboxWake
    {
        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        try {
            $thread->refresh();

            if ($this->isMadeByItsStarter($thread)) {
                return null;
            }

            if ($this->isRestoreUnfinished($thread)) {
                $this->forgetIfMissing($thread);
            }

            $needed = $this->isRestoreUnfinished($thread)
                || in_array($thread->sandbox_state, [ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed], true);

            return $needed ? $this->restoreAwake($thread) : SandboxWake::ready();
        } finally {
            $lock->release();
        }
    }

    /**
     * The first restore step already records the sandbox as running, and a wait for a place can replace the block of a
     * failed restore, so the steps say whether the rest was done. The steps use private credentials, so they stay undone
     * for a thread that was stopped because its repository became public.
     */
    private function isRestoreUnfinished(Thread $thread): bool
    {
        return ($thread->blocked_reason === ThreadBlockReason::RestoreFailed || $thread->hasUnfinishedRestore())
            && ! $thread->repositoryBecamePublic();
    }

    private function restoreAwake(Thread $thread): SandboxWake
    {
        if (! $thread->hasRepository()) {
            return new SandboxWake(false, false, false);
        }

        if ($this->isMadeByItsStarter($thread)) {
            return SandboxWake::wakingElsewhere();
        }

        if ($this->mustWaitForRepository($thread)) {
            return SandboxWake::restoring();
        }

        $restore = function () use ($thread): SandboxWake {
            $this->wakeForPreserve($thread);

            if (! $this->restorer->restore($thread)) {
                return $thread->blocked_reason === ThreadBlockReason::ServerUnreachable ? SandboxWake::serverUnreachable() : new SandboxWake(false, false, false);
            }

            $thread->update(['runner_state' => RunnerState::None]);
            $this->runColdStart($thread);
            $this->clearWaiting($thread);

            return SandboxWake::ready();
        };
        $needsPlace = in_array($thread->sandbox_state, [ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed, ThreadSandboxState::Stopped], true);

        return $needsPlace ? $this->inPlace($thread, $restore) : $restore();
    }

    /** The starter of a sub-thread copies the parent without the sandbox lock, on the server where the place is. */
    private function isMadeByItsStarter(Thread $thread): bool
    {
        return in_array($thread->sandbox_state, [ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed], true)
            && SandboxCapacity::isChildStarting($thread);
    }

    /**
     * A sandbox without a container is cloned from the repository template. A stale or missing template is
     * never cloned: the thread waits for the setup that builds it, or shows the setup that failed.
     */
    private function mustWaitForRepository(Thread $thread): bool
    {
        if (! in_array($thread->sandbox_state, [ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed], true)) {
            return false;
        }

        $repository = Repository::query()->where('slug', $thread->repo)->first();

        if ($repository === null || ! $this->templateDrift->mustWait($repository)) {
            return false;
        }

        $thread->update(['blocked_reason' => RepositorySetupProgress::blockReason($repository), 'blocked_at' => $thread->blocked_at ?? now()]);

        return true;
    }

    private function startStopped(Thread $thread): SandboxWake
    {
        return $this->inPlace($thread, function () use ($thread): SandboxWake {
            $this->startContainer($thread, true);
            $this->record($thread, ThreadSandboxState::Running);
            $thread->update(['runner_state' => RunnerState::None]);
            $this->runColdStart($thread);
            $this->clearWaiting($thread);

            return SandboxWake::ready();
        });
    }

    /**
     * Every start of a stopped sandbox comes through here, under the sandbox lock of the thread, so nobody starts the
     * container between the status check and the disk change. A copy that the repository may not hold leaves first, and
     * when it cannot leave the start fails. Newer data comes only when `$withNewerData` is set; a start that only saves
     * work gives none.
     */
    private function startContainer(Thread $thread, bool $withNewerData): void
    {
        $this->prepareData($thread, $withNewerData);
        Cache::forget($this->dataStuckKey($thread));

        try {
            $this->sandboxes->start($thread);
        } catch (SandboxCommandFailed $failure) {
            if (! str_contains(strtolower($failure->getMessage()), 'already running')) {
                throw $failure;
            }

            // An earlier start ended after Incus started the container but before the row said so. The data step skips a
            // running container, so it stops and goes through the whole start again.
            $this->sandboxes->stop($thread, (int) config('yak.threads.stop_timeout_seconds'));
            $this->prepareData($thread, $withNewerData);
            $this->sandboxes->start($thread);
        }

        $this->datasetClones->settleStarted($thread, $this->containerOf($thread));
    }

    /** The data step of a start, before the container starts. */
    private function prepareData(Thread $thread, bool $withNewerData): void
    {
        $repository = Repository::query()->where('slug', $thread->repo)->first();

        if ($repository !== null && ! $repository->is_workspace) {
            $this->datasetClones->refresh($thread, $repository, $this->containerOf($thread), $withNewerData);
        }
    }

    private function containerOf(Thread $thread): string
    {
        return $thread->sandbox_container ?? 'yak-thread-' . $thread->id;
    }

    /**
     * The sweep gives up the old data copy of a stopped sandbox, so the old snapshot can go. Works only in the
     * state Stopped, under the sandbox lock of the thread; false when it is held or there was nothing to release.
     */
    public function releaseStaleData(Thread $thread): bool
    {
        if ($thread->sharesParentSandbox()) {
            return false;
        }

        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return false;
        }

        try {
            $thread->refresh();

            return $thread->sandbox_state === ThreadSandboxState::Stopped && $this->datasetClones->releaseStale($thread);
        } finally {
            $lock->release();
        }
    }

    /**
     * Starts the sandbox inside a place, or leaves the thread waiting for one. When the server of a first sandbox fails, the
     * thread takes a place on another one; the restorer never offers the failed server to it again.
     *
     * @param  Closure(): SandboxWake  $start
     */
    private function inPlace(Thread $thread, Closure $start): SandboxWake
    {
        while ($this->takePlace($thread)) {
            try {
                return $start();
            } catch (SandboxNotCreated) {
                // The next round asks for a place again.
            } finally {
                $this->capacity->leavePlace($thread);
            }
        }

        SandboxCapacity::withoutPlace($thread)->forceFill(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => $thread->blocked_at ?? now()])->save();

        return SandboxWake::waitingForSlot();
    }

    /**
     * Takes a place for the sandbox, and stops idle sandboxes until there is one. False when the thread has to wait. The
     * caller gives the place back when the start is over.
     */
    public function takePlace(Thread $thread): bool
    {
        while (($reason = $this->capacity->takePlace($thread)) instanceof EvictionReason) {
            // A sandbox warmed for somebody who is still typing gives way first: nobody works in it yet.
            // So does a sleeping one of a conversation with Yak, on the main server only: it comes back in seconds.
            if ($reason === EvictionReason::MemoryFloor && $this->evictUnused($this->capacity->serversShortOfMemory($thread))) {
                continue;
            }

            $candidate = $this->capacity->evictionCandidate($thread, $reason);

            if ($candidate === null) {
                return false;
            }

            if ($this->capacity->isShortWhereItStops($thread, $reason, $candidate) && $this->evictUnused([$candidate->sandboxServer()])) {
                continue;
            }

            $this->stop($candidate, true);
            $candidate->refresh();

            if ($candidate->sandbox_state !== ThreadSandboxState::Stopped) {
                // The candidate could not be stopped; do not loop on it.
                return false;
            }

            SandboxEviction::query()->create(['server' => $candidate->sandboxServer(), 'reason' => $reason, 'created_at' => now()]);
        }

        return $reason === true;
    }

    /** @param  list<string>  $servers */
    private function evictUnused(array $servers): bool
    {
        return app(WarmSandboxes::class)->evictOne($servers)
            || (in_array(SandboxReference::LOCAL, $servers, true) && app(AskSandboxes::class)->evictOne());
    }

    /** The sandbox is awake: the thread leaves the line, and the rank it had there goes with it. */
    private function clearWaiting(Thread $thread): void
    {
        if (in_array($thread->blocked_reason, [null, ThreadBlockReason::WaitingForSandbox, ThreadBlockReason::WaitingForRepository], true)) {
            $thread->update(['blocked_reason' => null, 'blocked_at' => null, 'waiting_priority_at' => null]);
        }
    }

    private function runColdStart(Thread $thread): void
    {
        $this->previewServer->ensureStarted($thread);
    }

    /** A half-built sandbox has none of the stored session files, or a template's copies of them, which must not replace the stored ones. */
    private function syncSession(Thread $thread): void
    {
        if (! $thread->hasUnfinishedRestore()) {
            $this->sessions->syncFromSandbox($thread);
        }
    }

    private function stopLocked(Thread $thread, bool $preserveWork): void
    {
        $thread->refresh();

        if ($thread->isSandboxBusy() || ! in_array($thread->sandbox_state, [ThreadSandboxState::Running, ThreadSandboxState::Paused], true)) {
            return;
        }

        if ($preserveWork && Cache::has($this->preserveBackoffKey($thread))) {
            return;
        }

        if ($thread->sandbox_state === ThreadSandboxState::Paused) {
            $this->sandboxes->resume($thread);
            $this->record($thread, ThreadSandboxState::Running);
        }

        $timeout = (int) config('yak.threads.stop_timeout_seconds');
        $this->storeDestroyDelay($thread);
        $this->streams->command(ThreadChannel::for($thread), ['type' => 'end']);
        $this->waitForRunnerExit($thread, $timeout);

        try {
            $this->syncSession($thread);
        } catch (Throwable $exception) {
            Log::warning('Session sync failed while stopping a thread sandbox', ['thread' => $thread->id, 'error' => $exception->getMessage()]);
        }

        if ($preserveWork && $this->preserveWork($thread) === null) {
            return;
        }

        $this->sandboxes->stop($thread, $timeout);
        $this->record($thread, ThreadSandboxState::Stopped);
        $thread->update(['runner_state' => RunnerState::None]);
        $this->capacity->noteFreedMemory($thread->sandboxServer());
    }

    /** Read from the stored default-branch config; a failure never blocks the stop. */
    private function storeDestroyDelay(Thread $thread): void
    {
        try {
            $hours = $this->triggers->destroyAfterHours($thread);

            if ($hours !== null) {
                $thread->forceFill(['destroy_after_hours' => $hours])->save();
            }
        } catch (Throwable $exception) {
            $thread->setAttribute('destroy_after_hours', $thread->getOriginal('destroy_after_hours'));
            $thread->syncOriginalAttribute('destroy_after_hours');
            Log::warning('Storing the destroy delay failed while stopping a thread sandbox', ['thread' => $thread->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Wakes a sandbox for the check for unsaved work. A data copy that may not stay and cannot leave stops the wake:
     * the work stays and the preserve backoff is stored, like a failed push (null), and the sweep retries. Only when
     * the copy has failed to leave for 24 hours does the destroy go on without the check (false). True: woken.
     */
    private function wakeForPreserveUnlessDataStops(Thread $thread): ?bool
    {
        try {
            $this->wakeForPreserve($thread);
            Cache::forget($this->dataStuckKey($thread));

            return true;
        } catch (DatasetCommandFailed $failure) {
            $stuckSince = (int) Cache::get($this->dataStuckKey($thread), 0);

            if ($stuckSince === 0) {
                Cache::put($this->dataStuckKey($thread), now()->getTimestamp(), self::DATA_STUCK_GIVE_UP_SECONDS * 2);
            }

            if ($stuckSince === 0 || now()->getTimestamp() - $stuckSince < self::DATA_STUCK_GIVE_UP_SECONDS) {
                Log::warning('A thread sandbox is kept, because its data copy could not leave', ['thread' => $thread->id, 'error' => $failure->getMessage()]);
                Cache::put($this->preserveBackoffKey($thread), true, self::PRESERVE_BACKOFF_SECONDS);

                return null;
            }

            Log::warning('A thread sandbox is destroyed without a check for unsaved work, because its data copy could not leave for a day', ['thread' => $thread->id, 'error' => $failure->getMessage()]);

            return false;
        }
    }

    /** The sentence of the thread's notice: the sandbox was deleted without a check for unsaved work. */
    private function uncheckedNote(Thread $thread): string
    {
        $reasons = $this->datasetClones->reasonsCopyMayNotStay($thread);

        return 'The sandbox was deleted and could not be checked for unsaved work first, because a data copy that Yak may not keep could not be removed'
            . ($reasons === [] ? '.' : ': ' . implode(', and ', $reasons) . '.');
    }

    private function dataStuckKey(Thread $thread): string
    {
        return 'thread-sandbox:data-stuck:' . $thread->id;
    }

    private function wakeForPreserve(Thread $thread): void
    {
        if ($thread->sandbox_state === ThreadSandboxState::Paused) {
            $this->sandboxes->resume($thread);
            $this->record($thread, ThreadSandboxState::Running);
        } elseif ($thread->sandbox_state === ThreadSandboxState::Stopped) {
            $this->startContainer($thread, false);
            $this->record($thread, ThreadSandboxState::Running);
        }
    }

    /** Puts a sandbox that destroy() woke back to the state it was in. */
    private function restorePriorState(Thread $thread, ?ThreadSandboxState $priorState): void
    {
        if ($priorState === ThreadSandboxState::Stopped) {
            $this->sandboxes->stop($thread, (int) config('yak.threads.stop_timeout_seconds'));
            $this->record($thread, ThreadSandboxState::Stopped);
        } elseif ($priorState === ThreadSandboxState::Paused) {
            $this->sandboxes->pause($thread);
            $this->record($thread, ThreadSandboxState::Paused);
        }
    }

    /**
     * False when all of the work is on GitHub, true when the sandbox has the only copy because a private thread holds it
     * back, null when it could not be pushed.
     */
    private function preserveWork(Thread $thread, bool $isStrict = false): ?bool
    {
        try {
            return $this->wip->preserveAll($thread, $isStrict);
        } catch (Throwable $exception) {
            Log::error('Preserving work failed for a thread sandbox', ['thread' => $thread->id, 'error' => $exception->getMessage()]);

            // Only strict mode minds files without a branch, so the sweeps do not wait because of them.
            if (WipPreserver::lastFailure($thread) !== WipPreserver::WITHOUT_BRANCH) {
                Cache::put($this->preserveBackoffKey($thread), true, self::PRESERVE_BACKOFF_SECONDS);
            }

            return null;
        }
    }

    private function waitForRunnerExit(Thread $thread, int $timeoutSeconds): void
    {
        for ($waited = 0; $waited < $timeoutSeconds; $waited++) {
            if ($thread->fresh()?->runner_state === RunnerState::None) {
                return;
            }

            Sleep::for(1)->second();
        }
    }

    private function exists(Thread $thread): bool
    {
        return ! in_array($thread->sandbox_state, [ThreadSandboxState::None, ThreadSandboxState::Destroyed], true);
    }

    private function revokeSharedPlaceholders(Thread $thread): void
    {
        foreach ($this->sharing($thread) as $sharer) {
            $this->placeholders->revoke($sharer);
        }
    }

    /**
     * Closes the channel of the server that the thread leaves, and the one of the main server, where a command to a thread
     * without a sandbox goes. That one would number the next runner there from an older clock, so its lines would count as old.
     */
    private function closeChannels(Thread $thread): void
    {
        $channel = ThreadChannel::for($thread);

        foreach (array_unique([$channel, ThreadChannel::plain($channel)]) as $name) {
            $this->streams->unregister($name);
        }
    }

    /**
     * The sandbox is gone, so its threads belong to no server any more. Their channels there close first, while the rows
     * still name the server; the broker there then ends what is left of the runner and deletes the streams.
     */
    private function recordDestroyed(Thread $thread): void
    {
        foreach ($this->sharing($thread) as $sharer) {
            // The container is gone, so the row has to say that also when a channel stays behind.
            rescue(fn () => $this->closeChannels($sharer));
        }

        $this->record($thread, ThreadSandboxState::Destroyed, ['sandbox_host' => null, 'sandbox_ip' => null, 'runner_state' => RunnerState::None]);
    }

    /**
     * Every thread that uses the container of the thread, itself included.
     *
     * @return Collection<int, Thread>
     */
    public function sharing(Thread $thread): Collection
    {
        return Thread::withoutGlobalScopes()
            ->when(
                $thread->sandbox_container === null,
                fn (Builder $query) => $query->whereKey($thread->id),
                fn (Builder $query) => $query->where('sandbox_container', $thread->sandbox_container),
            )
            ->get();
    }

    /** @param  array<string, mixed>  $with  written in the same step, for every thread that uses the container */
    private function record(Thread $thread, ThreadSandboxState $state, array $with = []): void
    {
        Log::info('Thread sandbox state recorded', [
            'thread' => $thread->id,
            'container' => $thread->sandbox_container,
            'from' => $thread->sandbox_state->value,
            'to' => $state->value,
        ]);

        $values = ['sandbox_state' => $state->value, 'sandbox_state_changed_at' => now(), ...$with];

        // A sandbox that runs again is no longer the one that was deleted without a check.
        if ($state === ThreadSandboxState::Running) {
            $values['sandbox_deleted_unchecked_reason'] = null;
        }

        if ($thread->sandbox_container !== null) {
            Thread::withoutGlobalScopes()->where('sandbox_container', $thread->sandbox_container)->update($values);
        }

        $thread->forceFill($values)->save();
        $thread->refresh();

        // An open page names the sandbox in its waiting row, so it hears of a pause or a wake as it happens.
        ThreadShowChanged::publish($thread->id);
    }

    /** Whether a terminal, an editor or after-turn work is in the sandbox, from any thread that shares it. */
    private function isUsedOutsideTurns(Thread $thread): bool
    {
        return $this->sharing($thread)->contains(fn (Thread $sharer): bool => $this->hasOpenSession($sharer) || $this->isHeld($sharer));
    }

    private function sessionKey(Thread $thread): string
    {
        return "thread-sandbox:session:{$thread->id}";
    }

    private function preserveBackoffKey(Thread $thread): string
    {
        return "thread-sandbox:preserve-backoff:{$thread->id}";
    }

    private function holdKey(Thread $thread): string
    {
        return "thread-sandbox:hold:{$thread->id}";
    }

    /** @return array<string, int> each holder and the Unix time its hold ends */
    private function liveHolds(Thread $thread): array
    {
        $holds = Cache::get($this->holdKey($thread));

        return is_array($holds) ? array_filter($holds, fn (int $until): bool => $until > now()->getTimestamp()) : [];
    }

    /** @param  callable(array<string, int>): array<string, int>  $change */
    private function updateHolds(Thread $thread, callable $change): void
    {
        Cache::lock($this->holdKey($thread) . ':lock', 10)->block(5, function () use ($thread, $change): void {
            $holds = $change($this->liveHolds($thread));

            if ($holds === []) {
                Cache::forget($this->holdKey($thread));

                return;
            }

            Cache::put($this->holdKey($thread), $holds, max($holds) - now()->getTimestamp());
        });
    }
}
