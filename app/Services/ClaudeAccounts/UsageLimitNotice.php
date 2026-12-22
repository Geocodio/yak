<?php

namespace App\Services\ClaudeAccounts;

use App\Models\ClaudeAccount;
use App\Models\User;
use App\Services\Push\AccountProblemPush;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells people that a Claude account hit its usage limit: one push per account, and one Slack and email notice per
 * account and driver, however much work the limit stops.
 */
class UsageLimitNotice
{
    private const int EPISODE_MINUTES = 360;

    public function __construct(private readonly AccountProblemPush $accountProblems, private readonly AccountNotifier $accountNotifier) {}

    /**
     * Ends the episode before its reset time, so the next limit of the account is told again.
     */
    public function forget(ClaudeAccount $account): void
    {
        Cache::forget("account-problem:{$account->id}:usage-limit");

        foreach (['none', ...User::query()->pluck('id')] as $driverId) {
            Cache::forget("account-problem:{$account->id}:usage-limit:{$driverId}");
        }
    }

    public function send(ClaudeAccount $account, ?CarbonImmutable $resetsAt, ?User $driver = null): void
    {
        // A weekly limit lasts for days, and it is one episode until it resets.
        $expiresAt = CarbonImmutable::now()->addMinutes(self::EPISODE_MINUTES)->max($resetsAt ?? CarbonImmutable::now())->min(ClaudeAccount::latestReset());

        if (Cache::add("account-problem:{$account->id}:usage-limit", true, $expiresAt)) {
            $this->accountProblems->send($account, "{$account->name} hit its usage limit.");
        }

        if (! Cache::add("account-problem:{$account->id}:usage-limit:" . ($driver->id ?? 'none'), true, $expiresAt)) {
            return;
        }

        try {
            $this->accountNotifier->usageLimit($account, $resetsAt, $driver);
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Claude account notice failed', ['account_id' => $account->id, 'error' => $exception->getMessage()]);
        }
    }
}
