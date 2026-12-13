<?php

namespace App\Services\Automations;

use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who sees and who changes an automation. One on a shared account is visible to the team, one on a personal
 * account only to the person who turned it on and to admins. The person who turned it on and admins may change it.
 */
class AutomationAccess
{
    public function __construct(private readonly ThreadAccess $threads) {}

    /**
     * @param  Builder<Automation>  $query
     * @return Builder<Automation>
     */
    public function visibleTo(Builder $query, User $user): Builder
    {
        if ($user->isAdmin()) {
            return $query->where(fn (Builder $inner) => $inner->where('is_draft', false)->orWhere('created_by_user_id', $user->id));
        }

        $personalAccounts = ClaudeAccount::query()->whereNotNull('owner_user_id')->select('id');

        return $query->where(fn (Builder $inner) => $inner
            ->where('created_by_user_id', $user->id)
            ->orWhere(fn (Builder $team) => $team->where('is_draft', false)->where(fn (Builder $shared) => $shared->whereNull('claude_account_id')->orWhereNotIn('claude_account_id', $personalAccounts))));
    }

    public function canChange(Automation $automation, User $user): bool
    {
        if ($user->isAdmin() || $automation->created_by_user_id === $user->id) {
            return true;
        }

        // A draft that a thread proposed belongs to nobody yet: whoever may open that thread may turn it on.
        $thread = $automation->created_by_user_id === null && $automation->thread_id !== null ? Thread::query()->find($automation->thread_id) : null;

        return $thread !== null && $this->threads->canSee($user, $thread);
    }
}
