<?php

namespace App\Actions;

use App\Enums\UsageWindow;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Lends a person's own Claude account to a shared one that hit its usage limit, until that limit resets. Only
 * reviews and other unattended runs use the cover; threads keep waiting for the reset.
 */
class CoverSharedAccount
{
    /**
     * When the shared account's usage limit resets, or null when it is not at a limit.
     */
    public function limitResetsAt(ClaudeAccount $shared, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $now ??= CarbonImmutable::now();

        if ($shared->usage_limit_resets_at?->gt($now)) {
            return $shared->usage_limit_resets_at;
        }

        $resets = [];

        foreach ([UsageWindow::FiveHour, UsageWindow::SevenDay] as $window) {
            $latest = ClaudeAccountUsageSample::query()
                ->where('claude_account_id', $shared->id)
                ->where('window', $window)
                ->latest('recorded_at')
                ->first();

            if ($latest !== null && $latest->resets_at->gt($now) && ($latest->utilisation >= 1.0 || $latest->status === 'rejected')) {
                $resets[] = $latest->resets_at;
            }
        }

        return $resets === [] ? null : max($resets);
    }

    /**
     * Whether the person may cover the shared account with this account of theirs. A cover that is on can only be
     * replaced by someone who may stop it.
     */
    public function canCover(User $user, ClaudeAccount $shared, ClaudeAccount $cover): bool
    {
        return $shared->isSystem()
            && $cover->owner_user_id === $user->id
            && $cover->isUsable()
            && (! $this->isCovered($shared) || $this->canStop($user, $shared))
            && $this->limitResetsAt($shared) !== null;
    }

    /**
     * Starts the cover unless another one began since the request was checked; says whether it started.
     */
    public function start(ClaudeAccount $shared, ClaudeAccount $cover): bool
    {
        $isUnchanged = static fn ($query) => $shared->covered_by_account_id === null
            ? $query->whereNull('covered_by_account_id')->orWhere('covered_until', '<=', now())
            : $query->where('covered_by_account_id', $shared->covered_by_account_id);

        return ClaudeAccount::query()
            ->whereKey($shared->id)
            ->where($isUnchanged)
            ->update(['covered_by_account_id' => $cover->id, 'covered_until' => $this->limitResetsAt($shared)]) === 1;
    }

    public function isCovered(ClaudeAccount $shared): bool
    {
        return $shared->covered_by_account_id !== null && (bool) $shared->covered_until?->isFuture();
    }

    /**
     * The owner of the covering account and admins may end a cover early.
     */
    public function canStop(User $user, ClaudeAccount $shared): bool
    {
        return $user->isAdmin() || ($shared->coveredBy !== null && $shared->coveredBy->owner_user_id === $user->id);
    }

    public function stop(ClaudeAccount $shared): void
    {
        $shared->forceFill(['covered_by_account_id' => null, 'covered_until' => null])->save();
    }
}
