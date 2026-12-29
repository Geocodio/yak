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
use App\Models\Thread;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\TaskLogger;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadTurns;
use DateTimeInterface;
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

        $lost = SandboxServer::query()->where('unreachable_since', '<=', now()->subSeconds((int) config('yak.sandbox.server_lost_seconds')))->pluck('name')
            ->reject(fn (string $server): bool => $this->servers->isReachable($server));

        if ($lost->isEmpty()) {
            return;
        }

        Thread::query()->withoutGlobalScopes()
            ->where('status', ThreadStatus::Open)
            ->whereIn('sandbox_host', $lost)
            ->get()
            ->each(function (Thread $thread): void {
                rescue(function () use ($thread): void {
                    if ($this->isLost($thread) && $this->isInUse($thread)) {
                        $this->block($thread);
                    }

                    if ($this->mayRebuildByItself($thread->refresh())) {
                        $this->startRebuild($thread, null);
                    }
                });
            });
    }

    /**
     * Blocks the thread because its server does not answer. One that is blocked for another reason keeps that reason.
     */
    public function block(Thread $thread): void
    {
        DB::transaction(function () use ($thread): void {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->find($thread->id);

            if ($locked === null || ! in_array($locked->blocked_reason, self::REPLACED, true)) {
                return;
            }

            $locked->forceFill(['blocked_reason' => ThreadBlockReason::ServerUnreachable, 'blocked_at' => $this->lostAt($locked->sandboxServer())])->save();
        });

        $thread->refresh();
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

            $run = ThreadTurns::activeTurn($locked);

            // The time without the server does not count towards the wall clock of the turn, nor as silence of its task.
            if ($run?->turn_state === TurnState::Running && $locked->blocked_at !== null) {
                $silentSeconds = (int) $locked->blocked_at->diffInSeconds(now(), true);
                $clock = $run->agent_started_at === null ? 'started_at' : 'agent_started_at';
                $run->forceFill([$clock => $run->getAttribute($clock)?->addSeconds($silentSeconds)])->save();
            }

            if ($run?->task !== null) {
                TaskLogger::info($run->task, 'sandbox_server_wait_ended', ['since' => $locked->blocked_at?->toIso8601String()]);
            }

            $locked->forceFill(['blocked_reason' => null, 'blocked_at' => null])->save();

            return true;
        });

        $thread->refresh();

        if ($isReleased) {
            app(QueuedMessageRunner::class)->startNext($thread, resumedBecause: 'resumed after the wait for the server of its sandbox');
        }
    }

    /**
     * Starts the rebuild on another server. A second press joins the one that is under way.
     *
     * @throws ThreadActionRefused when nothing is lost, or the thread cannot work now
     */
    public function startRebuild(Thread $thread, ?User $by): ActionRun
    {
        // A research sub-thread works in the sandbox of its parent.
        $holder = $thread->sandboxParent() ?? $thread;
        $latest = ActionRuns::latest($holder, RebuildElsewhereJob::KIND);

        if ($latest?->status === 'pending' && ! $latest->isStale()) {
            return $latest;
        }

        $this->assertMayRebuild($holder);

        return ActionRuns::startAndDispatch($holder, RebuildElsewhereJob::KIND, $by, fn (ActionRun $run) => RebuildElsewhereJob::dispatch($run->id));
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

    /** Nobody is there to press the button. What a private thread did not publish yet has its only copy in the sandbox, so only a person gives that up. */
    private function mayRebuildByItself(Thread $thread): bool
    {
        return $thread->blocked_reason === ThreadBlockReason::ServerUnreachable
            && $thread->blocked_at?->lte(now()->subSeconds((int) config('yak.sandbox.automation_rebuild_seconds'))) === true
            && ! $thread->sharesParentSandbox()
            && $thread->isOfAutomation()
            && $this->isLost($thread)
            && ! $thread->lostPrivateAccess()
            && ! ThreadPublishGuard::waitsForOwner($thread)
            && ! (ThreadPublishGuard::requiresAcknowledgement($thread) && $thread->unpushed_commits_error !== null);
    }

    private function isInUse(Thread $thread): bool
    {
        return ThreadTurns::activeTurn($thread) !== null || PendingSteeringMessage::queuedRequestsFor($thread)->exists();
    }

    /** When the server answered last, which is the time that the person reads. */
    private function lostAt(string $server): DateTimeInterface
    {
        $answeredAt = $this->servers->answeredAt($server);

        return SandboxServer::query()->where('name', $server)->first()->unreachable_since
            ?? ($answeredAt === null ? now() : now()->setTimestamp($answeredAt));
    }
}
