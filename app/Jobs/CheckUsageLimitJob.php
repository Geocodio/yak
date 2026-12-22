<?php

namespace App\Jobs;

use App\Models\ClaudeAccount;
use App\Services\ClaudeAccounts\HostClaudeTurn;
use App\Services\ClaudeAccounts\UsageLimitCheck;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Checks one account that waits for its usage limit, so an early reset is noticed without anyone asking.
 */
class CheckUsageLimitJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = HostClaudeTurn::TIMEOUT_SECONDS + 30;

    public function __construct(public readonly int $accountId) {}

    public static function dispatchForLimitedAccounts(): void
    {
        ClaudeAccount::query()
            ->where('usage_limit_resets_at', '>', now())
            ->get()
            ->filter(fn (ClaudeAccount $account): bool => $account->isUsable())
            ->each(fn (ClaudeAccount $account) => self::dispatch($account->id));
    }

    public function handle(UsageLimitCheck $check): void
    {
        $account = ClaudeAccount::query()->find($this->accountId);

        if ($account?->usage_limit_resets_at?->isFuture()) {
            $check->isStillAtLimit($account);
        }
    }
}
