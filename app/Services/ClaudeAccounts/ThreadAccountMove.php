<?php

namespace App\Services\ClaudeAccounts;

use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Moves a thread and its waiting turns from one Claude account to another.
 */
class ThreadAccountMove
{
    public function __construct(private readonly AccountConcurrency $concurrency) {}

    /**
     * Moves a thread that never ran a turn. A turn that is being started right now keeps the whole thread where it is.
     *
     * @return ?bool whether the thread was blocked at the limit and waits to be started, or null when it did not move
     */
    public function moveUnstarted(int $threadId, ClaudeAccount $from, ClaudeAccount $to): ?bool
    {
        return $this->move($threadId, $from, $to, mayHaveStarted: false);
    }

    /**
     * Moves any open thread. A turn that runs or is being started ends on the earlier account; the next one uses the new.
     *
     * @return ?bool whether a problem with the earlier account blocked the thread, or null when it did not move
     */
    public function moveAny(int $threadId, ClaudeAccount $from, ClaudeAccount $to): ?bool
    {
        return $this->move($threadId, $from, $to, mayHaveStarted: true);
    }

    private function move(int $threadId, ClaudeAccount $from, ClaudeAccount $to, bool $mayHaveStarted): ?bool
    {
        /** @var array<int, Lock> $locks by turn */
        $locks = [];

        try {
            foreach (TaskRun::query()->where('thread_id', $threadId)->whereNull('finished_at')->pluck('id') as $runId) {
                // The lock that starting a turn holds.
                $lock = Cache::lock("thread-turns:advance:{$runId}", ThreadTurns::ADVANCE_LOCK_SECONDS);

                if ($lock->get()) {
                    $locks[$runId] = $lock;
                } elseif (! $mayHaveStarted) {
                    return null;
                }
            }

            return DB::transaction(fn (): ?bool => $this->moveLocked($threadId, $from, $to, array_keys($locks), $mayHaveStarted));
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * @param  list<int>  $lockedRunIds  the turns whose start is held off
     */
    private function moveLocked(int $threadId, ClaudeAccount $from, ClaudeAccount $to, array $lockedRunIds, bool $mayHaveStarted): ?bool
    {
        $thread = Thread::query()->withoutGlobalScopes()->lockForUpdate()->find($threadId);

        if ($thread === null || $thread->claude_account_id !== $from->id || $thread->status !== ThreadStatus::Open) {
            return null;
        }

        if (! $mayHaveStarted && ($thread->runner_state !== RunnerState::None || $thread->sessions()->exists())) {
            return null;
        }

        // A turn made since the locks were taken can be starting already.
        $runs = TaskRun::query()->where('thread_id', $threadId)->whereNull('finished_at')->get();
        $waiting = $runs->filter(fn (TaskRun $run): bool => $run->getAttribute('turn_state') !== TurnState::Running && in_array($run->id, $lockedRunIds, true));

        if (! $mayHaveStarted && $waiting->count() < $runs->count()) {
            return null;
        }

        $accountProblems = $mayHaveStarted
            ? [ThreadBlockReason::UsageLimit, ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired]
            : [ThreadBlockReason::UsageLimit];
        $isBlocked = in_array($thread->blocked_reason, $accountProblems, true);
        $changes = [
            'claude_account_id' => $to->id,
            // A runner that an earlier release started did not record its account.
            'runner_claude_account_id' => $thread->runner_claude_account_id ?? $from->id,
            ...($isBlocked ? ['blocked_reason' => null, 'blocked_at' => null] : []),
        ];

        foreach ($waiting as $run) {
            if ($run->account_slot_held_at === null) {
                $run->forceFill(['claude_account_id' => $to->id])->save();

                continue;
            }

            // A slot is of one account: it goes back, and the turn takes one of the new account or queues for it.
            $this->concurrency->releaseRun($run);

            if (! $this->concurrency->acquire($to, $run)) {
                $changes = [...$changes, 'blocked_reason' => ThreadBlockReason::WaitingForAccount, 'blocked_at' => now()];
            }
        }

        $thread->forceFill($changes)->save();

        return $isBlocked;
    }
}
