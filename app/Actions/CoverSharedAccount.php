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
     * Whether the person may cover the shared account with this account of theirs.
     */
    public function canCover(User $user, ClaudeAccount $shared, ClaudeAccount $cover): bool
    {
        return $shared->isSystem()
            && $cover->owner_user_id === $user->id
            && $cover->isUsable()
            && $this->limitResetsAt($shared) !== null;
    }

    public function start(ClaudeAccount $shared, ClaudeAccount $cover): void
    {
        $shared->forceFill(['covered_by_account_id' => $cover->id, 'covered_until' => $this->limitResetsAt($shared)])->save();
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
