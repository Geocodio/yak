<?php

namespace App\Console\Commands;

use App\Enums\RunnerState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Throwable;

#[Signature('yak:reap-account-slots')]
#[Description('Free account slots and auth proxy placeholders leaked by workers that died mid-run')]
class ReapAccountSlotsCommand extends Command
{
    private const MINIMUM_HELD_MINUTES = 2;

    private const HEARTBEAT_GRACE_MINUTES = 3;

    public function handle(AccountConcurrency $concurrency, AuthProxyPlaceholders $placeholders): int
    {
        $reaped = 0;

        TaskRun::query()
            ->whereNotNull('account_slot_held_at')
            ->where('account_slot_held_at', '<=', now()->subMinutes(self::MINIMUM_HELD_MINUTES))
            ->with('thread')
            ->chunkById(100, function (Collection $runs) use ($concurrency, $placeholders, &$reaped): void {
                foreach ($runs as $run) {
                    if (! $this->isDead($run)) {
                        continue;
                    }

                    $concurrency->releaseRun($run);

                    if ($run->thread_id === null) {
                        $placeholders->revoke('run:' . $run->id);
                    } elseif ($run->thread !== null && $this->runnerIsGone($run)) {
                        $placeholders->revoke($run->thread);
                    }

                    $reaped++;
                }
            });

        $this->info("Reaped {$reaped} account slot(s).");

        $cleared = 0;

        TaskRun::query()
            ->where('turn_state', TurnState::WaitingForAccount)
            ->whereNotNull('thread_id')
            ->where(fn ($query) => $query
                ->whereDoesntHave('thread', fn ($thread) => $thread->withoutGlobalScopes())
                ->orWhereHas('thread', fn ($thread) => $thread->withoutGlobalScopes()->where('status', '!=', ThreadStatus::Open)))
            ->oldest('id')
            ->get()
            ->each(function (TaskRun $run) use (&$cleared): void {
                try {
                    app(ThreadTurns::class)->failWaiter($run);
                    $cleared++;
                } catch (Throwable $exception) {
                    report($exception);
                }
            });

        $this->info("Cleared {$cleared} stale waiter(s).");

        return self::SUCCESS;
    }

    private function isDead(TaskRun $run): bool
    {
        if ($run->thread_id === null) {
            $lastAlive = $run->oneshot_heartbeat_at ?? $run->account_slot_held_at;

            return $run->finished_at !== null
                || ($run->oneshot_deadline_at !== null && $run->oneshot_deadline_at->isPast())
                || ($lastAlive !== null && $lastAlive->lt(now()->subMinutes(self::HEARTBEAT_GRACE_MINUTES)));
        }

        // A turn waiting for a sandbox holds its slot with no runner while the sandbox wakes.
        return in_array($run->turn_state, [TurnState::Completed, TurnState::Failed, TurnState::StoppedByGuard, TurnState::Interrupted], true)
            || $this->runnerIsGone($run);
    }

    private function runnerIsGone(TaskRun $run): bool
    {
        $thread = $run->thread;

        if ($thread === null || ! $thread->isOpen()) {
            return true;
        }

        // A turn that waits for Claude has no runner on purpose. It keeps its place, so the turns that go on together after
        // an outage never exceed the limit of the account.
        $claudeRetryAt = $run->claude_wait['retryAt'] ?? null;

        if ($claudeRetryAt !== null && CarbonImmutable::parse($claudeRetryAt)->gte(now()->subMinutes(self::HEARTBEAT_GRACE_MINUTES))) {
            return false;
        }

        // The turn of a server that gives no answer waits for it, and goes on with what it holds.
        return $run->turn_state === TurnState::Running && $thread->runner_state === RunnerState::None
            && app(SandboxServers::class)->isReachable($thread->sandboxServer());
    }
}
