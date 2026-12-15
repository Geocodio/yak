<?php

namespace App\Http\Resources;

use App\Enums\ClaudeAccountKind;
use App\Enums\ThreadBlockReason;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\UsageHistory;
use Carbon\CarbonImmutable;

/**
 * The props of the usage limits page: each account a person can see, with its
 * latest readings and five weeks of history. Mirrored by
 * resources/js/types/usageLimits.ts.
 *
 * @phpstan-import-type Meter from UsageHistory
 * @phpstan-import-type Week from UsageHistory
 * @phpstan-import-type FiveHourWindow from UsageHistory
 * @phpstan-import-type Pace from UsageHistory
 */
final class UsageLimitsData
{
    /**
     * @return array{
     *     now: string,
     *     historyDays: int,
     *     firstSampleAt: ?string,
     *     hasOwnAccount: bool,
     *     accounts: list<array{
     *         id: int,
     *         name: string,
     *         icon: string,
     *         color: string,
     *         isShared: bool,
     *         status: string,
     *         blockedThreads: ?int,
     *         readAt: ?string,
     *         hasFiveHour: bool,
     *         current: array{fiveHour: ?Meter, sevenDay: ?Meter},
     *         pace: ?Pace,
     *         weeks: list<Week>,
     *         windows: list<FiveHourWindow>,
     *         weeklySeries: list<array{at: string, percent: int}>,
     *     }>,
     * }
     */
    public static function for(User $user, UsageHistory $history): array
    {
        $now = CarbonImmutable::now();

        // A person sees their own accounts and the shared ones; API keys have no 5-hour or weekly limit.
        $accounts = ClaudeAccount::query()
            ->where('kind', '!=', ClaudeAccountKind::ApiKey)
            ->where(fn ($query) => $query->whereNull('owner_user_id')->orWhere('owner_user_id', $user->id))
            ->orderByRaw('owner_user_id is null desc')
            ->orderBy('name')
            ->get();

        $samples = ClaudeAccountUsageSample::query()
            ->whereIn('claude_account_id', $accounts->modelKeys())
            ->where('recorded_at', '>=', $now->subDays(ClaudeAccountUsageSample::RETENTION_DAYS))
            ->orderBy('recorded_at')
            ->get()
            ->groupBy('claude_account_id');

        $blocked = Thread::query()
            ->where('blocked_reason', ThreadBlockReason::UsageLimit)
            ->whereIn('claude_account_id', $accounts->modelKeys())
            ->selectRaw('claude_account_id, count(*) as total')
            ->groupBy('claude_account_id')
            ->pluck('total', 'claude_account_id');

        $firstSampleAt = [];
        $rows = [];

        foreach ($accounts as $account) {
            $readings = $history->for($samples->get($account->id, collect()), $now);
            if ($readings['firstSampleAt'] !== null) {
                $firstSampleAt[] = $readings['firstSampleAt'];
            }

            $rows[] = [
                'id' => $account->id,
                'name' => $account->name,
                'icon' => $account->icon->value,
                'color' => $account->color->value,
                'isShared' => $account->isSystem(),
                'status' => $account->status->value,
                'blockedThreads' => $account->isSystem() ? (int) $blocked->get($account->id, 0) : null,
                'readAt' => $readings['readAt'],
                'hasFiveHour' => $readings['hasFiveHour'],
                'current' => $readings['current'],
                'pace' => $readings['pace'],
                'weeks' => $readings['weeks'],
                'windows' => $readings['windows'],
                'weeklySeries' => $readings['weeklySeries'],
            ];
        }

        return [
            'now' => $now->toIso8601String(),
            'historyDays' => UsageHistory::HISTORY_DAYS,
            'firstSampleAt' => $firstSampleAt === [] ? null : min($firstSampleAt),
            'hasOwnAccount' => $accounts->contains(fn (ClaudeAccount $account): bool => ! $account->isSystem()),
            'accounts' => $rows,
        ];
    }
}
