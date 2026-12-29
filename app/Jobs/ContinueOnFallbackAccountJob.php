<?php

namespace App\Jobs;

use App\Actions\RequestPullRequestReview;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\ClaudeAccounts\FallbackAccounts;
use App\Services\ClaudeAccounts\StoppedReviews;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\RunawayGuard;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Has the work that waits on a covered account go on with the fallback: the reviews that stopped there run again, and
 * the threads Yak opened that still wait for their first turn move to the fallback.
 */
class ContinueOnFallbackAccountJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $accountId) {}

    public function handle(FallbackAccounts $fallbacks, StoppedReviews $stoppedReviews, RequestPullRequestReview $requestReview, QueuedMessageRunner $runner, AccountConcurrency $concurrency): void
    {
        $account = ClaudeAccount::query()->find($this->accountId);
        $fallback = $fallbacks->current();

        // standIn() is the fallback only while it covers the account and can take work itself.
        if ($account === null || $fallback === null || ! $account->standIn()->is($fallback) || $account->covered_until === null) {
            return;
        }

        foreach ($stoppedReviews->on($account) as $review) {
            $repository = Repository::query()->where('slug', $review['repo'])->where('is_active', true)->first();

            // Once for each cover: a review that cannot run again is left for a person, not asked for on every check.
            if ($repository !== null && Cache::add("fallback-review:{$account->id}:{$account->covered_until->getTimestamp()}:{$review['repo']}#{$review['number']}", true, $account->covered_until)) {
                $requestReview($repository, $review['number'], null);
            }
        }

        foreach ($this->waitingThreadIds($account, $fallback) as $threadId) {
            // A queued turn starts by itself; only a thread blocked at the limit has to be started.
            if ($this->move($threadId, $account, $fallback, $concurrency)) {
                $runner->startNext(Thread::query()->withoutGlobalScopes()->findOrFail($threadId), resumedBecause: 'moved to the fallback Claude account');
            }
        }
    }

    /**
     * The threads Yak opened by itself that have no Claude conversation yet: queued for the account, a sandbox or their
     * repository. A thread a person started keeps its account, and a person's own account takes only the observations.
     *
     * @return list<int>
     */
    private function waitingThreadIds(ClaudeAccount $account, ClaudeAccount $fallback): array
    {
        return array_values(Thread::query()->withoutGlobalScopes()
            ->where('claude_account_id', $account->id)
            ->where('status', ThreadStatus::Open)
            ->whereNull('created_by_user_id')
            ->where('runner_state', RunnerState::None)
            ->whereDoesntHave('sessions')
            ->when(! $fallback->isSystem(), fn (Builder $query) => $query->whereHas('tasks', fn (Builder $tasks) => $tasks->withoutGlobalScopes()->whereIn('source', RunawayGuard::SELF_STARTED_SOURCES)))
            ->pluck('id')
            ->all());
    }

    /**
     * Moves the thread and its queued turns, and says whether it was blocked at the limit and waits to be started. A
     * turn that is being started right now is left alone; the next check of the fallback comes back to it.
     */
    private function move(int $threadId, ClaudeAccount $from, ClaudeAccount $to, AccountConcurrency $concurrency): bool
    {
        $locks = [];
        $lockedRunIds = [];

        try {
            foreach (TaskRun::query()->where('thread_id', $threadId)->whereNull('finished_at')->pluck('id') as $runId) {
                // The lock that starting a turn holds.
                $lock = Cache::lock("thread-turns:advance:{$runId}", ThreadTurns::ADVANCE_LOCK_SECONDS);

                if (! $lock->get()) {
                    return false;
                }

                $locks[] = $lock;
                $lockedRunIds[] = $runId;
            }

            return DB::transaction(fn (): bool => $this->moveLocked($threadId, $from, $to, $concurrency, $lockedRunIds));
        } finally {
            foreach ($locks as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * @param  list<int>  $lockedRunIds  the turns whose start is held off
     */
    private function moveLocked(int $threadId, ClaudeAccount $from, ClaudeAccount $to, AccountConcurrency $concurrency, array $lockedRunIds): bool
    {
        $thread = Thread::query()->withoutGlobalScopes()->lockForUpdate()->find($threadId);

        if ($thread === null || $thread->claude_account_id !== $from->id || $thread->status !== ThreadStatus::Open
            || $thread->runner_state !== RunnerState::None || $thread->sessions()->exists()) {
            return false;
        }

        $runs = TaskRun::query()->where('thread_id', $threadId)->whereNull('finished_at')->get();

        // A turn made since the locks were taken can be starting already.
        if ($runs->contains(fn (TaskRun $run): bool => $run->getAttribute('turn_state') === TurnState::Running || ! in_array($run->id, $lockedRunIds, true))) {
            return false;
        }

        $isBlocked = $thread->blocked_reason === ThreadBlockReason::UsageLimit;
        $changes = ['claude_account_id' => $to->id, ...($isBlocked ? ['blocked_reason' => null, 'blocked_at' => null] : [])];

        foreach ($runs as $run) {
            if ($run->account_slot_held_at === null) {
                $run->forceFill(['claude_account_id' => $to->id])->save();

                continue;
            }

            // A slot is of one account: it goes back, and the turn takes one of the fallback's or queues for it.
            $concurrency->releaseRun($run);

            if (! $concurrency->acquire($to, $run)) {
                $changes = [...$changes, 'blocked_reason' => ThreadBlockReason::WaitingForAccount, 'blocked_at' => now()];
            }
        }

        $thread->forceFill($changes)->save();

        return $isBlocked;
    }
}
