<?php

namespace App\Services\ClaudeAccounts;

use App\Actions\CoverSharedAccount;
use App\Enums\ClaudeAccountKind;
use App\Enums\QueuePauseReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Enums\UsageWindow;
use App\Events\TurnFailed;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\ResumeWaitingTurnJob;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadQueue;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Collection;
use Throwable;

/**
 * A person moves a thread, and its sub-threads on the same account, to one of their own accounts or a shared one. What an
 * account problem stopped goes on. Yak never does this by itself.
 *
 * @phpstan-type AccountOption array{id: int, name: string, icon: string, color: string, isShared: bool, isCurrent: bool, state: 'ready'|'at_limit'|'unusable', hasLimit: bool, fiveHour: ?int, week: ?int, resetsAt: ?string}
 */
class ThreadAccountSwitch
{
    public function __construct(
        private readonly ThreadAccountMove $move,
        private readonly CoverSharedAccount $limits,
        private readonly ThreadRecovery $recovery,
        private readonly QueuedMessageRunner $runner,
        private readonly ThreadQueue $queue,
        private readonly ThreadActions $actions,
    ) {}

    public static function isPossible(Thread $thread, ?User $viewer): bool
    {
        return $viewer !== null
            && $thread->status === ThreadStatus::Open
            && $thread->owner_side === ThreadOwnerSide::Yak
            && $thread->claude_account_id !== null
            && app(ThreadAccess::class)->canDrive($viewer, $thread);
    }

    /**
     * The accounts the person can choose from, with their latest usage: their own first, then the shared ones.
     *
     * @return list<AccountOption>
     */
    public function options(Thread $thread, User $viewer): array
    {
        $accounts = ClaudeAccount::query()
            ->checked()
            ->where(fn ($query) => $query->whereNull('owner_user_id')->orWhere('owner_user_id', $viewer->id))
            ->orderByRaw('owner_user_id is null')
            ->orderBy('name')
            ->get();
        $options = [];

        foreach ($accounts as $account) {
            $options[] = $this->option($account, $thread);
        }

        return $options;
    }

    /**
     * The usable account with the most left: the person's own ones first, and one that bills each request last.
     *
     * @param  list<AccountOption>  $options
     */
    public static function suggestedId(array $options): ?int
    {
        return (new Collection($options))
            ->filter(fn (array $option): bool => $option['state'] === 'ready' && ! $option['isCurrent'])
            ->sortBy([['isShared', 'asc'], ['hasLimit', 'desc'], fn (array $one, array $other): int => max($one['fiveHour'], $one['week']) <=> max($other['fiveHour'], $other['week'])])
            ->first()['id'] ?? null;
    }

    /**
     * @throws ThreadActionRefused when the thread stays where it is
     */
    public function switch(Thread $thread, int $accountId, User $user): void
    {
        $from = $thread->claudeAccount;
        $to = ClaudeAccount::query()->checked()->find($accountId);

        if (! self::isPossible($thread, $user) || $from === null) {
            throw ThreadActionRefused::because('account_not_switched', 'This thread cannot switch its account now.');
        }

        if ($to === null || ! $to->isVisibleTo($user) || ! $to->isUsable()) {
            throw ThreadActionRefused::because('account_not_usable', 'This account cannot be used. Pick another one.');
        }

        if ($to->is($from)) {
            return;
        }

        if ($this->limits->limitResetsAt($to) !== null) {
            throw ThreadActionRefused::because('account_at_limit', 'This account is at its usage limit too, so the thread stays where it is. Pick another account.');
        }

        $wasBlocked = $this->move->moveAny($thread->id, $from, $to)
            ?? throw ThreadActionRefused::because('account_not_switched', 'The thread changed in the meantime. Try again.');

        $this->finish($thread, $wasBlocked, $from, $to, $user);

        foreach ($this->subThreadIds($thread, $from) as $subThreadId) {
            // One sub-thread that cannot move or go on must not hold up the others.
            rescue(function () use ($subThreadId, $from, $to, $user): void {
                $wasBlocked = $this->move->moveAny($subThreadId, $from, $to);

                if ($wasBlocked !== null) {
                    $this->finish(Thread::query()->withoutGlobalScopes()->findOrFail($subThreadId), $wasBlocked, $from, $to, $user);
                }
            });
        }
    }

    /**
     * Goes on with a turn that a problem of the earlier account ended after the thread was switched. Nobody pressed a
     * button for it, so the turn keeps its own requester, also when that is Yak.
     */
    public function continueAfter(TaskRun $failedRun): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($failedRun->thread_id);

        if ($thread === null || $thread->status !== ThreadStatus::Open) {
            return;
        }

        try {
            $isContinued = $this->continueLastTurn($thread, null);
        } catch (Throwable $exception) {
            report($exception);
            $isContinued = false;
        }

        if (! $isContinued) {
            $this->reportNotContinued($failedRun);
        }
    }

    /**
     * The end of the turn told nobody that it failed, because it was to go on by itself. It did not, so they hear it now,
     * unless the thread closed or has a newer turn.
     */
    public function reportNotContinued(TaskRun $failedRun): void
    {
        $isOpen = Thread::query()->withoutGlobalScopes()->whereKey($failedRun->thread_id)->where('status', ThreadStatus::Open)->exists();

        if ($isOpen && ! TaskRun::query()->where('thread_id', $failedRun->thread_id)->where('id', '>', $failedRun->id)->exists()) {
            event(new TurnFailed($failedRun));
        }
    }

    private function finish(Thread $thread, bool $wasBlocked, ClaudeAccount $from, ClaudeAccount $to, User $user): void
    {
        $thread->refresh();
        // Everyone in the thread reads the line, so a person's own account shows only whose it is.
        $this->actions->record($thread, 'account.switched', $user, ['text' => $to->teamName(), 'from' => $from->teamName(), 'isAlwaysShown' => true]);
        ThreadPageRevision::bump($thread->id);

        if ($wasBlocked) {
            $this->goOn($thread, $user);
        }

        $waiting = ThreadTurns::activeTurn($thread);

        if ($waiting !== null && in_array($waiting->turn_state, ThreadTurns::WAITING_STATES, true)) {
            ResumeWaitingTurnJob::dispatch($waiting->id);
        }
    }

    /**
     * Continues the turn that the account ended, or else starts the next waiting request.
     */
    private function goOn(Thread $thread, User $user): void
    {
        if (! $this->continueLastTurn($thread, $user)) {
            $this->runner->startNext($thread, resumedBecause: 'moved to another Claude account');
        }
    }

    /**
     * False when the last turn did not end by its account, or cannot go on now.
     */
    private function continueLastTurn(Thread $thread, ?User $user): bool
    {
        $lastRun = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first();

        if ($lastRun === null || $lastRun->turn_state !== TurnState::Failed || ! $this->wasEndedByAccount($lastRun)) {
            return false;
        }

        try {
            $this->recovery->retryFailedRequest($thread, $lastRun, $user);
        } catch (ThreadActionRefused) {
            // The thread did switch. What keeps the turn from going on, such as a held step, shows in the thread.
            return false;
        }

        if ($thread->refresh()->queue_paused_reason === QueuePauseReason::Failed) {
            $this->queue->resume($thread, $user);
        }

        return true;
    }

    private function wasEndedByAccount(TaskRun $run): bool
    {
        $state = json_decode((string) $run->getAttribute('tracker_state'), true);

        return in_array($state['failure']['kind'] ?? null, [AccountFailureKind::UsageLimit->value, AccountFailureKind::AuthFailed->value], true);
    }

    /**
     * @return list<int> the open sub-threads on the earlier account, at any depth
     */
    private function subThreadIds(Thread $thread, ClaudeAccount $from): array
    {
        $found = [];
        $parentIds = [$thread->id];

        while ($parentIds !== []) {
            $children = Thread::query()->withoutGlobalScopes()->whereIn('parent_thread_id', $parentIds)->get(['id', 'claude_account_id', 'status', 'owner_side']);
            $parentIds = $children->pluck('id')->all();
            array_push($found, ...$children
                ->filter(fn (Thread $child): bool => $child->claude_account_id === $from->id && $child->status === ThreadStatus::Open && $child->owner_side === ThreadOwnerSide::Yak)
                ->pluck('id')->all());
        }

        return $found;
    }

    /**
     * @return AccountOption
     */
    private function option(ClaudeAccount $account, Thread $thread): array
    {
        $resetsAt = $this->limits->limitResetsAt($account);

        return [
            'id' => $account->id,
            'name' => $account->name,
            'icon' => $account->icon->value,
            'color' => $account->color->value,
            'isShared' => $account->isSystem(),
            'isCurrent' => $account->id === $thread->claude_account_id,
            'state' => ! $account->isUsable() ? 'unusable' : ($resetsAt !== null ? 'at_limit' : 'ready'),
            'hasLimit' => $account->kind !== ClaudeAccountKind::ApiKey,
            'fiveHour' => $this->percentUsed($account, UsageWindow::FiveHour),
            'week' => $this->percentUsed($account, UsageWindow::SevenDay),
            'resetsAt' => $resetsAt?->toIso8601String(),
        ];
    }

    private function percentUsed(ClaudeAccount $account, UsageWindow $window): ?int
    {
        $latest = ClaudeAccountUsageSample::query()->where('claude_account_id', $account->id)->where('window', $window)->latest('recorded_at')->first();

        return match (true) {
            $latest === null => null,
            $latest->resets_at->isPast() => 0,
            default => (int) floor($latest->utilisation * 100),
        };
    }
}
