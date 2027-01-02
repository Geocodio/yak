<?php

namespace App\Services\ClaudeAccounts;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\TaskRunKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Events\AccountSlotFreed;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\Scopes\VisibleTaskRunScope;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\TurnRequester;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Per-account turn slots. A slot is `task_runs.account_slot_held_at`; the
 * account row lock serialises acquisition.
 */
class AccountConcurrency
{
    public function acquire(ClaudeAccount $account, TaskRun $run): bool
    {
        return DB::transaction(function () use ($account, $run): bool {
            $locked = ClaudeAccount::query()->lockForUpdate()->findOrFail($account->id);
            $fresh = TaskRun::query()->findOrFail($run->id);

            if ($fresh->account_slot_held_at !== null && $fresh->claude_account_id === $locked->id) {
                return true;
            }

            // Deep reviews poll for a place instead of queueing, so a full set of them never holds up other work.
            if ($fresh->kind === TaskRunKind::ReviewDeep && ! $this->hasRoomForDeepReview($locked)) {
                return false;
            }

            if (! $this->waitersAhead($locked->id, $fresh)->exists() && $this->heldCount($locked) < $locked->max_concurrent_turns) {
                $run->forceFill(['account_slot_held_at' => now(), 'claude_account_id' => $locked->id])->save();

                return true;
            }

            $run->forceFill(['turn_state' => TurnState::WaitingForAccount, 'claude_account_id' => $locked->id])->save();

            return false;
        });
    }

    /** Counts the runs of every thread, also of a private one that the signed-in person cannot see. */
    public function heldCount(ClaudeAccount $account): int
    {
        return TaskRun::query()->withoutGlobalScope(VisibleTaskRunScope::class)
            ->where('claude_account_id', $account->id)
            ->whereNotNull('account_slot_held_at')
            ->count();
    }

    /** Counts the runs of every thread, as {@see heldCount()} does. */
    public function hasRoomForDeepReview(ClaudeAccount $account): bool
    {
        return TaskRun::query()->withoutGlobalScope(VisibleTaskRunScope::class)
            ->where('claude_account_id', $account->id)
            ->where('kind', TaskRunKind::ReviewDeep)
            ->whereNotNull('account_slot_held_at')
            ->count() < $account->max_concurrent_deep_reviews;
    }

    public function release(ClaudeAccount $account, TaskRun $run): void
    {
        if (TaskRun::query()->whereKey($run->id)->value('account_slot_held_at') === null) {
            return;
        }

        $run->forceFill(['account_slot_held_at' => null])->save();
        AccountSlotFreed::dispatch($account->id);
    }

    /**
     * Frees the slot a run holds, resolving its account from the run itself.
     */
    public function releaseRun(TaskRun $run): void
    {
        $accountId = TaskRun::query()->whereKey($run->id)->whereNotNull('account_slot_held_at')->value('claude_account_id');

        if ($accountId === null) {
            return;
        }

        $this->release(ClaudeAccount::query()->whereKey($accountId)->firstOrFail(), $run);
    }

    public function position(TaskRun $run): int
    {
        if ($run->turn_state !== TurnState::WaitingForAccount || $run->claude_account_id === null) {
            return 0;
        }

        if (! $this->healthyWaiters($run->claude_account_id)->whereKey($run->id)->exists()) {
            return 0;
        }

        return $this->waitersAhead($run->claude_account_id, $run)->count() + 1;
    }

    /**
     * The waiting runs that go before this one: older ones of its own kind, and for an automation turn every person's
     * turn, so a person is never held up by automation work. Person turns ignore waiting automation turns. A turn a
     * person asked for in a thread an automation started is a person's turn, as {@see TurnRequester::isAutomationTurn()} says.
     *
     * @return Builder<TaskRun>
     */
    private function waitersAhead(int $claudeAccountId, TaskRun $run): Builder
    {
        $messages = fn (QueryBuilder $query): QueryBuilder => $query->select(DB::raw(1))->from('thread_turn_messages')->whereColumn('thread_turn_messages.task_run_id', 'task_runs.id');
        // The same test as TurnRequester::personsRequest(): a message up to the prompt from an outside source, or one a person wrote in the thread.
        $personsRequest = fn (QueryBuilder $query): QueryBuilder => $messages($query)
            ->whereRaw('thread_turn_messages.id <= (select min(prompts.id) from thread_turn_messages as prompts where prompts.task_run_id = task_runs.id and prompts.kind = ?)', [TurnMessageKind::Prompt->value])
            ->where(fn (QueryBuilder $source) => $source->whereIn('thread_turn_messages.source', TurnSpeaker::OUTSIDE_SOURCES)
                ->orWhere(fn (QueryBuilder $thread) => $thread->where('thread_turn_messages.source', 'thread')
                    ->where(fn (QueryBuilder $written) => $written->where('thread_turn_messages.text', '!=', '')->orWhereNotNull('thread_turn_messages.note_set'))));
        $isAutomation = fn (Builder $query): Builder => $query->where('source', PendingSteeringMessage::AUTOMATION_SOURCE)->where(
            fn (Builder $inner) => $inner->whereExists(fn (QueryBuilder $sub) => $messages($sub)->where('thread_turn_messages.source', PendingSteeringMessage::AUTOMATION_SOURCE))
                ->orWhereNotExists($personsRequest),
        );
        $isPerson = fn (Builder $query): Builder => $query->whereNot($isAutomation);

        return $this->healthyWaiters($claudeAccountId)->whereKeyNot($run->id)->where(
            TurnRequester::isAutomationTurn($run)
                ? fn (Builder $query) => $query->where('id', '<', $run->id)->orWhere($isPerson)
                : fn (Builder $query) => $query->where('id', '<', $run->id)->where($isPerson),
        );
    }

    /**
     * Waiting runs that can still advance: one-shot runs, or runs on an open
     * thread that is unblocked or only waiting for capacity. Waiters on closed
     * or blocked threads keep their turn but do not hold the queue. Private
     * threads that the signed-in person cannot see count too.
     *
     * @return Builder<TaskRun>
     */
    public function healthyWaiters(int $claudeAccountId): Builder
    {
        return TaskRun::query()->withoutGlobalScope(VisibleTaskRunScope::class)
            ->where('claude_account_id', $claudeAccountId)
            ->where('turn_state', TurnState::WaitingForAccount)
            ->where(function (Builder $query): void {
                $query->whereNull('thread_id')->orWhereHas('thread', function (Builder $thread): void {
                    $thread->withoutGlobalScopes()
                        ->where('status', ThreadStatus::Open)
                        ->where(function (Builder $reason): void {
                            $reason->whereNull('blocked_reason')->orWhereIn('blocked_reason', [
                                ThreadBlockReason::WaitingForAccount,
                                ThreadBlockReason::WaitingForSandbox,
                            ]);
                        });
                });
            });
    }
}
