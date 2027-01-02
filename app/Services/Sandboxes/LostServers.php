<?php

namespace App\Services\Sandboxes;

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\RebuildElsewhereJob;
use App\Models\ActionRun;
use App\Models\PendingSteeringMessage;
use App\Models\SandboxServer;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\TaskLogger;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What happens to a thread while the server of its sandbox gives no answer: it is blocked and waits, and goes on when
 * the server is back. A person can give up that sandbox and get a new one on another server, and the thread of an
 * automation does so by itself. Nothing else ends its turn or its sandbox meanwhile.
 */
class LostServers
{
    /** The blocks that give way to this one. The steps of a failed restore stay, so it goes on where it stopped. */
    private const array REPLACED = [null, ThreadBlockReason::WaitingForAccount, ThreadBlockReason::WaitingForSandbox, ThreadBlockReason::RestoreFailed];

    public function __construct(private readonly SandboxServers $servers) {}

    /** Each minute: blocks the threads that work or wait on a lost server, and moves those of automations on. */
    public function sweep(): void
    {
        $this->continueReturned();

        $lost = SandboxServer::query()->pluck('name')
            ->filter(fn (string $server): bool => $this->isSilentFor($server, (int) config('yak.sandbox.server_lost_seconds')) && ! $this->servers->isReachable($server));

        if ($lost->isEmpty()) {
            return;
        }

        // Research sub-threads work in the sandbox of their parent, which decides for all of them.
        Thread::query()->withoutGlobalScopes()
            ->where('status', ThreadStatus::Open)
            ->whereIn('sandbox_host', $lost)
            ->get()
            ->map(fn (Thread $thread): Thread => $thread->sandboxParent() ?? $thread)
            ->unique('id')
            ->each(function (Thread $holder): void {
                rescue(function () use ($holder): void {
                    if ($this->isLost($holder) && $this->isInUse($holder)) {
                        $this->block($holder);
                    }

                    if ($this->mayRebuildByItself($holder->refresh())) {
                        $this->startRebuild($holder, null);
                    }
                });
            });
    }

    /**
     * Blocks the thread that the sandbox belongs to, because its server does not answer. One that is blocked for another
     * reason keeps that reason.
     */
    public function block(Thread $thread): void
    {
        $holder = $thread->sandboxParent() ?? $thread;

        $isBlocked = DB::transaction(function () use ($holder): bool {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->find($holder->id);

            if ($locked === null || ! in_array($locked->blocked_reason, self::REPLACED, true)) {
                return false;
            }

            return $locked->forceFill(['blocked_reason' => ThreadBlockReason::ServerUnreachable, 'blocked_at' => $this->lostAt($locked->sandboxServer())])->save();
        });

        $thread->refresh();

        if ($isBlocked) {
            $this->showOnSubThreads($holder);
        }
    }

    /** Nothing changed on the sub-threads that share the sandbox, so their open pages would not show the notice, or keep it. */
    private function showOnSubThreads(Thread $holder): void
    {
        $holder->sandboxUsers()->where('id', '!=', $holder->id)->each(fn (Thread $child) => ThreadPageRevision::bump($child->id));
    }

    /** Lifts the block of each thread whose server answers again, or whose sandbox there was given up. The thread driver asks each second. */
    public function continueReturned(): void
    {
        Thread::query()->withoutGlobalScopes()
            ->where('blocked_reason', ThreadBlockReason::ServerUnreachable)
            ->get()
            ->reject(fn (Thread $thread): bool => $this->isLost($thread))
            ->each(fn (Thread $thread) => rescue(fn () => $this->release($thread)));
    }

    /** Whether the thread has a sandbox on a server that gives no answer now. */
    public function isLost(Thread $thread): bool
    {
        return ! $thread->isWithoutSandbox() && ! $this->servers->isReachable($thread->sandboxServer());
    }

    /**
     * The thread goes on: a turn that ran keeps running, one that waits starts with the next look of the thread driver,
     * and without a turn the next waiting request starts here.
     */
    public function release(Thread $thread): void
    {
        $isReleased = DB::transaction(function () use ($thread): bool {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->find($thread->id);

            if ($locked === null || $locked->blocked_reason !== ThreadBlockReason::ServerUnreachable) {
                return false;
            }

            foreach ($locked->sandboxUsers() as $user) {
                $run = ThreadTurns::activeTurn($user);

                // The time without the server does not count towards the wall clock of the turn, nor as silence of the turn or its task.
                if ($run?->turn_state === TurnState::Running && $locked->blocked_at !== null) {
                    $clock = $run->agent_started_at === null ? 'started_at' : 'agent_started_at';
                    $startedAt = $run->getAttribute($clock);
                    // A turn that began after the last answer did not wait before that.
                    $run->forceFill([$clock => $startedAt?->addSeconds((int) $startedAt->max($locked->blocked_at)->diffInSeconds(now(), true))])->save();
                    Thread::query()->withoutGlobalScopes()->whereKey($user->id)->update(['last_activity_at' => now()]);
                }

                if ($run?->task !== null) {
                    TaskLogger::info($run->task, 'sandbox_server_wait_ended', ['since' => $locked->blocked_at?->toIso8601String()]);
                }
            }

            $locked->forceFill(['blocked_reason' => null, 'blocked_at' => null])->save();

            return true;
        });

        $thread->refresh();

        if ($isReleased) {
            $this->showOnSubThreads($thread);
            $thread->sandboxUsers()->each(fn (Thread $user) => app(QueuedMessageRunner::class)->startNext($user, resumedBecause: 'resumed after the wait for the server of its sandbox'));

            // A turn restores its sandbox itself.
            if (ThreadTurns::activeTurn($thread) === null && $thread->hasUnfinishedRestore()) {
                app(ThreadRecovery::class)->retryRestore($thread, null);
            }
        }
    }

    /**
     * Starts the rebuild on another server. A second press joins the one that is under way.
     *
     * @param  bool  $losesUnpublishedWork  the person confirmed that the only copy of unpublished work may go
     *
     * @throws ThreadActionRefused when nothing is lost, or the thread cannot work now
     */
    public function startRebuild(Thread $thread, ?User $by, bool $losesUnpublishedWork = false): ActionRun
    {
        // A research sub-thread works in the sandbox of its parent.
        $holder = $thread->sandboxParent() ?? $thread;
        $latest = ActionRuns::latest($holder, RebuildElsewhereJob::KIND);

        if ($latest?->status === 'pending' && ! $latest->isStale()) {
            return $latest;
        }

        $this->assertMayRebuild($holder);

        return ActionRuns::startAndDispatch($holder, RebuildElsewhereJob::KIND, $by, fn (ActionRun $run) => RebuildElsewhereJob::dispatch($run->id), $losesUnpublishedWork ? [RebuildElsewhereJob::CONFIRMED => true] : []);
    }

    /**
     * What a person reads when the only copy of what a finished turn changed is gone, with a sandbox that was given up or
     * whose container went away. Null when the changes are saved, or still wait to be.
     */
    public static function lostChangesSentence(TaskRun $run): ?string
    {
        if ($run->saving_since === null) {
            return null;
        }

        $leftSince = array_filter($run->thread->left_sandbox_servers ?? [], fn (int $leftAt): bool => $leftAt >= $run->saving_since->getTimestamp());

        $server = array_key_last($leftSince);

        return $server === null
            ? Cache::get(self::missingSandboxKey($run->id))
            : "The changes of the last turn were on {$server}. That server stopped answering, so they are lost.";
    }

    /** The container of the thread is gone, and with it what its finished turns did not save yet. True when there was any. */
    public static function noteMissingSandbox(Thread $thread, string $server): bool
    {
        $unsaved = TaskRun::query()->where('thread_id', $thread->id)->whereNotNull('saving_since')->pluck('id');

        foreach ($unsaved as $runId) {
            Cache::put(self::missingSandboxKey($runId), "The changes of the last turn were in a sandbox on {$server}. That sandbox is gone, so they are lost.", now()->addWeek());
        }

        return $unsaved->isNotEmpty();
    }

    private static function missingSandboxKey(int $runId): string
    {
        return "missing-sandbox-of-run:{$runId}";
    }

    /** @throws ThreadActionRefused */
    public function assertMayRebuild(Thread $thread): void
    {
        if (! $thread->isOpen()) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, ThreadRecovery::CLOSED_SENTENCE);
        }

        if ($thread->owner_side === ThreadOwnerSide::Device) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_OWNED_BY_DEVICE, ThreadRecovery::DEVICE_SENTENCE);
        }

        // The main server is never lost, so its sandboxes are never given up here.
        if (! $this->isLost($thread)) {
            $this->release($thread);

            throw ThreadActionRefused::because(ThreadActionRefused::SERVER_ANSWERS, ThreadActionRefused::SERVER_ANSWERS_SENTENCE);
        }
    }

    /**
     * Whether a thread that loses this sandbox is private and has finished work in it that is nowhere else. Only its owner
     * may publish that, so only the owner may give it up.
     */
    public function holdsOnlyCopy(Thread $holder): bool
    {
        return $this->ownersOfOnlyCopies($holder) !== [];
    }

    public function mayGiveUpOnlyCopy(Thread $holder, ?User $person): bool
    {
        return $person !== null && array_all($this->ownersOfOnlyCopies($holder), fn (?int $ownerId): bool => $ownerId === $person->id);
    }

    /**
     * The check right before the sandbox goes: what it holds can have changed since somebody pressed the button.
     *
     * @param  User|null  $confirmedBy  who said that the unpublished work may go
     *
     * @throws ThreadActionRefused
     */
    public function assertMayLoseOnlyCopy(Thread $holder, ?User $confirmedBy): void
    {
        if ($this->holdsOnlyCopy($holder) && ! $this->mayGiveUpOnlyCopy($holder, $confirmedBy)) {
            throw ThreadActionRefused::because(ThreadActionRefused::UNPUBLISHED_WORK, self::onlyCopyWarning($holder));
        }
    }

    /** @return list<int|null> the owner of each thread that has the only copy of its work in this sandbox */
    private function ownersOfOnlyCopies(Thread $holder): array
    {
        return array_values(app(ThreadSandbox::class)->sharing($holder)
            ->filter(fn (Thread $thread): bool => ThreadPublishGuard::requiresAcknowledgement($thread)
                && ($thread->unpushed_commits_error !== null
                    || (ThreadPublishGuard::waitsForOwner($thread) && $this->hasUnsavedTurn($thread))))
            ->map(fn (Thread $thread): ?int => $thread->effectiveOwnerUserId())
            ->all());
    }

    /**
     * Whether a finished turn waits to be saved, or the last turn that worked was stopped or failed after the last save.
     * Nothing looks at the commits of such a turn, so they can be there.
     */
    private function hasUnsavedTurn(Thread $thread): bool
    {
        $runs = TaskRun::query()->where('thread_id', $thread->id);

        if ((clone $runs)->whereNotNull('saving_since')->exists()) {
            return true;
        }

        if (! $thread->hasRepository() || $thread->isWorkspaceOnly()) {
            return false;
        }

        $last = $runs->whereNotNull('agent_started_at')
            ->where(fn (Builder $ended) => $ended->whereIn('turn_state', [TurnState::Failed, TurnState::StoppedByGuard, TurnState::Interrupted])
                ->orWhere(fn (Builder $completed) => $completed->where('turn_state', TurnState::Completed)->whereNotNull('completion_dispatched_at')))
            ->latest('id')
            ->first();

        // What was in a sandbox that was given up is gone already.
        $savedAt = max([$thread->work_saved_at?->getTimestamp() ?? 0, ...array_values($thread->left_sandbox_servers ?? [])]);

        return $last !== null && $last->turn_state !== TurnState::Completed && ($last->finished_at?->getTimestamp() ?? 0) > $savedAt;
    }

    /** What a person reads before they give up the only copy. */
    public static function onlyCopyWarning(Thread $holder): string
    {
        return "This thread has work that is not published. The only copy is on {$holder->sandboxServer()}. If you rebuild, that work is lost.";
    }

    /** What everybody but the owner reads instead of the button. */
    public static function onlyOwnerSentence(Thread $holder): string
    {
        return 'Only ' . ThreadPublishGuard::ownerFirstName($holder) . ' can rebuild it.';
    }

    /** Nobody is there to press the button. What a private thread did not publish yet has its only copy in the sandbox, so only a person gives that up. */
    private function mayRebuildByItself(Thread $thread): bool
    {
        return $thread->blocked_reason === ThreadBlockReason::ServerUnreachable
            && $this->isSilentFor($thread->sandboxServer(), (int) config('yak.sandbox.automation_rebuild_seconds'))
            && $thread->isOfAutomation()
            && $this->isLost($thread)
            && ! $thread->lostPrivateAccess()
            && ! ThreadPublishGuard::waitsForOwner($thread)
            && ! $this->holdsOnlyCopy($thread);
    }

    private function isSilentFor(string $server, int $seconds): bool
    {
        $since = $this->servers->silentSince($server);

        return $since !== null && $since <= now()->getTimestamp() - $seconds;
    }

    /** Whether a thread works or waits in the sandbox of the holder, or a sub-thread waits to start from it. */
    private function isInUse(Thread $holder): bool
    {
        return $holder->sandboxUsers()->contains(fn (Thread $user): bool => ThreadTurns::activeTurn($user) !== null || PendingSteeringMessage::queuedRequestsFor($user)->exists())
            || ($holder->rootThread()->stack_stopped_at === null && Thread::query()->withoutGlobalScopes()
                ->where('parent_thread_id', $holder->id)
                ->where('status', ThreadStatus::Open)
                ->whereNotNull('queued_for_slot_at')
                ->get()
                ->contains(fn (Thread $child): bool => app(SandboxPlacement::class)->waitsForParentServer($child)));
    }

    /** When the server answered last. Only the text shows it: no limit counts from it. */
    private function lostAt(string $server): DateTimeInterface
    {
        $answeredAt = $this->servers->answeredAt($server);

        return SandboxServer::query()->where('name', $server)->first()->unreachable_since
            ?? ($answeredAt === null ? now() : now()->setTimestamp($answeredAt));
    }
}
