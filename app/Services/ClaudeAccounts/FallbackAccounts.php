<?php

namespace App\Services\ClaudeAccounts;

use App\Actions\CoverSharedAccount;
use App\Jobs\ContinueOnFallbackAccountJob;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The account an admin chose, a shared one or their own, to take new team work while another account that runs team work
 * waits for its usage limit. It starts the same cover a person can start by hand, so the work moves the same way. A thread
 * that ran a turn never moves by itself: its conversation cannot safely go on with the credential of another organization.
 */
class FallbackAccounts
{
    public function __construct(private readonly CoverSharedAccount $covers) {}

    public function current(): ?ClaudeAccount
    {
        return ClaudeAccount::query()->where('is_fallback', true)->first();
    }

    /** Whether this account runs work of the whole team: a shared one, or one that team work is routed to. */
    public function isTeamAccount(ClaudeAccount $account): bool
    {
        return $account->isSystem() || ClaudeAccountRoute::query()->where('claude_account_id', $account->id)->exists();
    }

    /**
     * Whether the fallback can take the team work of this account now. The fallback itself has none, so work never
     * moves twice.
     */
    public function canTake(ClaudeAccount $account, ClaudeAccount $fallback): bool
    {
        return $account->id !== $fallback->id
            && $fallback->isUsable()
            && $this->covers->limitResetsAt($fallback) === null
            && $this->covers->limitResetsAt($account) !== null
            && $this->isTeamAccount($account);
    }

    /**
     * Lets the fallback cover every team account that waits for its limit, and has what waits there go on. Safe to call
     * at any time: a cover that a person ended stays ended until the reset.
     */
    public function apply(): void
    {
        $fallback = $this->current();

        if ($fallback === null) {
            return;
        }

        // Only an admin may put their own account to work for the team.
        if ($fallback->owner?->isAdmin() === false) {
            $this->choose(null);

            return;
        }

        foreach (ClaudeAccount::query()->whereKeyNot($fallback->id)->get() as $account) {
            if (! $account->covered_until?->isFuture() && $this->canTake($account, $fallback) && $this->covers->start($account, $fallback)) {
                $account->refresh();
            }

            if ($account->standIn()->is($fallback)) {
                // The work that hit the limit stores how it ended only after this.
                ContinueOnFallbackAccountJob::dispatch($account->id)->delay(now()->addMinute())->afterCommit();
            }
        }
    }

    /**
     * Sets the fallback, or turns it off. Work that the earlier one took goes back, and a cover that a person ended may
     * start again with the new one.
     */
    public function choose(?ClaudeAccount $fallback): void
    {
        DB::transaction(function () use ($fallback): void {
            $previous = $this->current();

            if ($previous?->id === $fallback?->id) {
                return;
            }

            ClaudeAccount::query()->where('is_fallback', true)->update(['is_fallback' => false]);
            $fallback?->forceFill(['is_fallback' => true])->save();

            ClaudeAccount::query()
                ->where('covered_until', '>', now())
                ->where(fn (Builder $query) => $query->whereNull('covered_by_account_id')
                    ->when($previous !== null, fn (Builder $inner) => $inner->orWhere('covered_by_account_id', $previous?->id)))
                ->update(['covered_by_account_id' => null, 'covered_until' => null]);
        });

        $this->apply();
    }
}
