<?php

namespace App\Jobs;

use App\Actions\RequestPullRequestReview;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\ClaudeAccounts\FallbackAccounts;
use App\Services\ClaudeAccounts\StoppedReviews;
use App\Services\Threads\QueuedMessageRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Has the work that waits on a covered account go on with the fallback: the reviews that stopped there run again, and
 * the threads Yak opened that never ran a turn move to the fallback and start.
 */
class ContinueOnFallbackAccountJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $accountId) {}

    public function handle(FallbackAccounts $fallbacks, StoppedReviews $stoppedReviews, RequestPullRequestReview $requestReview, QueuedMessageRunner $runner): void
    {
        $account = ClaudeAccount::query()->find($this->accountId);
        $fallback = $fallbacks->current();

        if ($account === null || $fallback === null || ! $fallback->isUsable()
            || $account->covered_by_account_id !== $fallback->id || $account->covered_until?->isFuture() !== true) {
            return;
        }

        foreach ($stoppedReviews->on($account) as $review) {
            $repository = Repository::query()->where('slug', $review['repo'])->where('is_active', true)->first();

            // Once for each cover: a review that cannot run again is left for a person, not asked for on every check.
            if ($repository !== null && Cache::add("fallback-review:{$account->id}:{$account->covered_until->getTimestamp()}:{$review['repo']}#{$review['number']}", true, $account->covered_until)) {
                $requestReview($repository, $review['number'], null);
            }
        }

        foreach ($this->waitingThreadIds($account) as $threadId) {
            if ($this->move($threadId, $account, $fallback)) {
                $runner->startNext(Thread::query()->withoutGlobalScopes()->findOrFail($threadId), resumedBecause: 'moved to the fallback Claude account');
            }
        }
    }

    /**
     * The blocked threads Yak opened by itself that have no Claude conversation yet. A thread a person started keeps its
     * account.
     *
     * @return list<int>
     */
    private function waitingThreadIds(ClaudeAccount $account): array
    {
        return array_values(Thread::query()->withoutGlobalScopes()
            ->where('claude_account_id', $account->id)
            ->where('blocked_reason', ThreadBlockReason::UsageLimit)
            ->whereNull('created_by_user_id')
            ->where('runner_state', RunnerState::None)
            ->whereDoesntHave('sessions')
            ->pluck('id')
            ->all());
    }

    private function move(int $threadId, ClaudeAccount $from, ClaudeAccount $to): bool
    {
        return DB::transaction(function () use ($threadId, $from, $to): bool {
            $thread = Thread::query()->withoutGlobalScopes()->lockForUpdate()->find($threadId);

            if ($thread === null || $thread->claude_account_id !== $from->id || $thread->blocked_reason !== ThreadBlockReason::UsageLimit || $thread->sessions()->exists()) {
                return false;
            }

            $thread->forceFill(['claude_account_id' => $to->id, 'blocked_reason' => null, 'blocked_at' => null])->save();
            TaskRun::query()->where('thread_id', $threadId)->whereNull('finished_at')->update(['claude_account_id' => $to->id]);

            return true;
        });
    }
}
