<?php

namespace App\Console\Commands;

use App\DataTransferObjects\SandboxReference;
use App\Enums\EvictionReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Models\SandboxEviction;
use App\Models\Thread;
use App\Services\Ask\AskSandboxes;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\RefreshTriggers;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadChannel;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\UnpushedCommits;
use App\Services\Threads\WaitingPlace;
use App\Services\Threads\WaitingThreadMove;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

#[Signature('yak:thread-sandboxes')]
#[Description('Run the thread sandbox lifecycle: stop idle, destroy old, enforce capacity, release waiting threads')]
class ThreadSandboxesCommand extends Command
{
    /** A step that takes longer makes the sweep ask whether the Incus of that server still answers. */
    private const SLOW_AFTER_SECONDS = 120;

    /** @var array<string, true> servers other than the main one that this run leaves alone, because Incus does not answer there */
    private array $hangingServers = [];

    public function handle(ThreadSandbox $sandboxes, SandboxCapacity $capacity, SandboxManager $manager): int
    {
        $this->hangingServers = [];
        $this->reconcile($manager);
        $this->isolated(fn () => app(UnpushedCommits::class)->publishReleased());
        $this->isolated(fn () => app(UnpushedCommits::class)->retryDue());
        $this->destroyBusyClosed($sandboxes);
        $this->pauseWokenWithoutTurn($sandboxes);
        $this->stopIdlePaused($sandboxes);
        $this->destroyOldStopped($sandboxes);
        $this->enforcePoolWatermark($sandboxes, $capacity);
        $this->enforceMemoryFloor($sandboxes, $capacity);
        $this->isolated(fn () => app(WaitingPlace::class)->handOut());
        // After the line, which leaves only places that no waiting thread can use where its sandbox is.
        $this->isolated(fn () => app(WaitingThreadMove::class)->queue());

        return self::SUCCESS;
    }

    /**
     * Records sandboxes that stopped, froze or woke behind our back, so the steps below act on what Incus
     * reports. A failed lookup is left alone: it cannot tell a missing container from a slow daemon.
     */
    private function reconcile(SandboxManager $manager): void
    {
        if (! $manager instanceof IncusThreadSandboxManager) {
            return;
        }

        foreach ($this->withState([ThreadSandboxState::Running, ThreadSandboxState::Paused])->get()->unique('sandbox_container') as $thread) {
            // A lookup on the main server that hangs ends the sweep here: every step after it would hang as well.
            $thread->sandboxServer() === SandboxReference::LOCAL
                ? $this->reconcileThread($manager, $thread)
                : $this->isolatedOn($thread, fn () => $this->reconcileThread($manager, $thread));
        }
    }

    private function reconcileThread(IncusThreadSandboxManager $manager, Thread $thread): void
    {
        $actual = $manager->reconcile($thread);

        if ($actual === ThreadSandboxState::Destroyed || $actual === $thread->sandbox_state) {
            return;
        }

        Log::warning('Thread sandbox state drifted from Incus', [
            'thread' => $thread->id,
            'container' => $thread->sandbox_container,
            'recorded' => $thread->sandbox_state->value,
            'recorded_at' => $thread->sandbox_state_changed_at?->toIso8601String(),
            'incus' => $actual->value,
        ]);

        // Only the row that was read: a delete can have ended since, or a start.
        Thread::withoutGlobalScopes()->where('sandbox_container', $thread->sandbox_container)
            ->where('sandbox_state', $thread->sandbox_state->value)
            ->where('sandbox_host', $thread->sandbox_host)
            ->update(['sandbox_state' => $actual->value, 'sandbox_state_changed_at' => now()]);
    }

    /**
     * Work left in a closed thread has no channel that could end it, so its sandbox would count as busy forever.
     */
    private function destroyBusyClosed(ThreadSandbox $sandboxes): void
    {
        $this->withState([ThreadSandboxState::Running, ThreadSandboxState::Paused, ThreadSandboxState::Stopped])
            ->where('status', ThreadStatus::Closed)
            ->get()
            ->filter(fn (Thread $thread): bool => $thread->isSandboxBusy())
            ->each(fn (Thread $thread) => $this->isolatedOn($thread, function () use ($sandboxes, $thread): void {
                if ($thread->refresh()->isOpen()) {
                    return;
                }

                app(ThreadTurns::class)->endForRemoval($thread);
                // Before the sandbox: once nothing works in it, the next sweep does not come back here.
                app(AutomationOutcomes::class)->threadGoesAway($thread);
                // Named before the sandbox goes, because the thread forgets its server with it.
                $channel = ThreadChannel::for($thread);
                $sandboxes->destroy($thread);
                // Ending the work opened the channel again.
                $streams = app(BrokerStreams::class);
                $streams->unregister($channel);
                $streams->delete($channel);
            }));
    }

    private function pauseWokenWithoutTurn(ThreadSandbox $sandboxes): void
    {
        $cutoff = now()->subMinutes((int) config('yak.threads.wake_pause_grace_minutes'));

        $this->withState([ThreadSandboxState::Running])
            ->where(fn (Builder $query) => $query->whereNull('last_activity_at')->orWhere('last_activity_at', '<=', $cutoff))
            ->where('sandbox_state_changed_at', '<=', $cutoff)
            ->get()
            ->each(fn (Thread $thread) => $this->isolatedOn($thread, fn () => $sandboxes->pauseIfIdle($thread)));
    }

    private function stopIdlePaused(ThreadSandbox $sandboxes): void
    {
        $cutoff = now()->subMinutes((int) config('yak.threads.pause_to_stop_minutes'));

        $this->withState([ThreadSandboxState::Paused])
            ->where('last_activity_at', '<=', $cutoff)
            ->orderBy('last_activity_at')
            ->get()
            ->each(fn (Thread $thread) => $this->isolatedOn($thread, fn () => $sandboxes->stop($thread, true)));
    }

    private function destroyOldStopped(ThreadSandbox $sandboxes): void
    {
        $defaultHours = (int) config('yak.threads.stop_to_destroy_hours');

        $this->withState([ThreadSandboxState::Stopped])
            ->get()
            ->filter(function (Thread $thread) use ($defaultHours): bool {
                if ($thread->status === ThreadStatus::Closed) {
                    return true;
                }

                $idleSince = $thread->last_activity_at ?? $thread->sandbox_state_changed_at;

                return $idleSince !== null && $idleSince->lte(now()->subHours(RefreshTriggers::clampDestroyAfterHours($thread->destroy_after_hours) ?? $defaultHours));
            })
            ->each(fn (Thread $thread) => $this->isolatedOn($thread, fn () => $sandboxes->destroy($thread)));
    }

    private function enforcePoolWatermark(ThreadSandbox $sandboxes, SandboxCapacity $capacity): void
    {
        foreach ($capacity->destroyCandidates(SandboxReference::LOCAL) as $candidate) {
            if (! $capacity->poolOverWatermark()) {
                break;
            }

            $this->isolatedOn($candidate, fn () => $sandboxes->destroy($candidate));
        }

        foreach ($this->otherReachableServers() as $server) {
            if (! $capacity->poolOverWatermark($server)) {
                continue;
            }

            // The reading is some seconds old, so one sandbox per run. A sandbox that destroy() refuses does not block the step.
            foreach ($capacity->destroyCandidates($server) as $candidate) {
                $this->isolatedOn($candidate, fn () => $sandboxes->destroy($candidate));

                if ($candidate->fresh()?->sandbox_state === ThreadSandboxState::Destroyed) {
                    break;
                }
            }
        }
    }

    private function enforceMemoryFloor(ThreadSandbox $sandboxes, SandboxCapacity $capacity): void
    {
        while ($capacity->ramBelowFloor()) {
            if (! app(AskSandboxes::class)->evictOne() && ! $this->evictForMemory($sandboxes, $capacity, SandboxReference::LOCAL)) {
                break;
            }
        }

        foreach ($this->otherReachableServers() as $server) {
            // One sandbox per run, for the same reason as the disk step.
            $this->isolated(function () use ($sandboxes, $capacity, $server): void {
                if ($capacity->ramBelowFloor($server)) {
                    $this->evictForMemory($sandboxes, $capacity, $server);
                }
            });
        }
    }

    /** True when a sandbox of the server was stopped. */
    private function evictForMemory(ThreadSandbox $sandboxes, SandboxCapacity $capacity, string $server): bool
    {
        $candidate = $capacity->evictionCandidate(new Thread, EvictionReason::MemoryFloor, $server);

        if ($candidate === null) {
            return false;
        }

        $this->isolatedOn($candidate, fn () => $sandboxes->stop($candidate, true));

        if ($candidate->fresh()?->sandbox_state !== ThreadSandboxState::Stopped) {
            return false;
        }

        SandboxEviction::query()->create(['server' => $server, 'reason' => EvictionReason::MemoryFloor, 'created_at' => now()]);

        return true;
    }

    /**
     * @return list<string>
     */
    private function otherReachableServers(): array
    {
        $servers = app(SandboxServers::class);

        return array_values(array_filter($servers->names(), fn (string $server): bool => $server !== SandboxReference::LOCAL && ! isset($this->hangingServers[$server]) && $servers->isReachable($server)));
    }

    /**
     * A step for one thread. When it hung because the Incus of its server does not answer, this run sends nothing more
     * to that server, unless it is the main one.
     *
     * @param  Closure(): void  $step
     */
    private function isolatedOn(Thread $thread, Closure $step): void
    {
        $server = $thread->sandboxServer();

        if (isset($this->hangingServers[$server])) {
            return;
        }

        $startedAt = now()->getTimestamp();
        $failure = null;

        try {
            $step();
        } catch (Throwable $failure) {
            report($failure);
        }

        // The lifecycle catches some timeouts itself, so a slow step counts too.
        $isSlow = $failure instanceof ProcessTimedOutException || now()->getTimestamp() - $startedAt >= self::SLOW_AFTER_SECONDS;

        if ($isSlow && $server !== SandboxReference::LOCAL && ! $this->incusAnswers($server)) {
            $this->hangingServers[$server] = true;
        }
    }

    /** Asks Incus itself: work inside one sandbox can be slow on purpose, and must not end the sweep for the others there. */
    private function incusAnswers(string $server): bool
    {
        try {
            return Process::timeout(10)->run(['incus', 'query', "{$server}:/1.0"])->successful();
        } catch (ProcessTimedOutException) {
            return false;
        }
    }

    /**
     * One thread's failure is reported and the sweep carries on for the others.
     *
     * @param  Closure(): void  $step
     */
    private function isolated(Closure $step): void
    {
        try {
            $step();
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param  list<ThreadSandboxState>  $states
     * @return Builder<Thread>
     */
    private function withState(array $states): Builder
    {
        return Thread::query()->withoutGlobalScopes()
            ->whereIn('sandbox_state', array_map(fn (ThreadSandboxState $state): string => $state->value, $states))
            ->whereNotNull('sandbox_container')
            ->where(fn (Builder $query) => $query->whereNull('parent_thread_id')->orWhere('kind', '!=', ThreadKind::Research->value));
    }
}
