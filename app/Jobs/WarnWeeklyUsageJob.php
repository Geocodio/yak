<?php

namespace App\Jobs;

use App\Models\ClaudeAccount;
use App\Services\ClaudeAccounts\AccountNotifier;
use App\Services\ClaudeAccounts\FallbackAccounts;
use App\Services\Push\AccountProblemPush;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells the owner of an account, or the admins, that it has used most of its week.
 */
class WarnWeeklyUsageJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $accountId, public readonly int $resetsAt) {}

    public function handle(FallbackAccounts $fallbacks, AccountNotifier $notifier, AccountProblemPush $push): void
    {
        $account = ClaudeAccount::query()->find($this->accountId);

        if ($account === null) {
            return;
        }

        $fallback = $fallbacks->current();
        $takesOver = $fallback !== null && $fallback->id !== $account->id && $fallback->isUsable() && $fallbacks->isTeamAccount($account) ? $fallback : null;

        $push->send($account, "\"{$account->name}\" has used 90% of its week.", $notifier->owners($account));
        $notifier->weeklyUsage($account, CarbonImmutable::createFromTimestamp($this->resetsAt, (string) config('app.timezone')), $takesOver);
    }
}
