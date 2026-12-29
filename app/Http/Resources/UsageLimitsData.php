<?php

namespace App\Http\Resources;

use App\Actions\CoverSharedAccount;
use App\Enums\ClaudeAccountKind;
use App\Enums\ThreadBlockReason;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\UsageBreakdown;
use App\Services\ClaudeAccounts\UsageHistory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The props of the usage limits page: each account a person can see, with its
 * latest readings and five weeks of history. Mirrored by
 * resources/js/types/usageLimits.ts.
 *
 * @phpstan-import-type Meter from UsageHistory
 * @phpstan-import-type Week from UsageHistory
 * @phpstan-import-type FiveHourWindow from UsageHistory
 * @phpstan-import-type Pace from UsageHistory
 * @phpstan-import-type Period from UsageBreakdown
 */
final class UsageLimitsData
{
    /**
     * @return array{
     *     now: string,
     *     historyDays: int,
     *     firstSampleAt: ?string,
     *     hasOwnAccount: bool,
     *     coverAccountIds: list<int>,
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
     *         current: array{fiveHour: ?Meter, sevenDay: ?Meter, fable: ?Meter},
     *         pace: ?Pace,
     *         weeks: list<Week>,
     *         windows: list<FiveHourWindow>,
     *         weeklySeries: list<array{at: string, percent: int}>,
     *         coverUntil: ?string,
     *         cover: ?array{accountName: string, ownerName: string, isMine: bool, until: string, canStop: bool},
     *         covering: list<array{sharedName: string, until: string}>,
     *     }>,
     *     breakdown: list<Period>,
     * }
     */
    public static function for(User $user, UsageHistory $history): array
    {
        $now = CarbonImmutable::now();

        $accounts = self::accounts($user);

        $samples = ClaudeAccountUsageSample::query()
            ->whereIn('claude_account_id', $accounts->modelKeys())
            ->where('recorded_at', '>=', $now->subDays(UsageHistory::HISTORY_DAYS + 7))
            ->orderBy('recorded_at')
            ->get()
            ->groupBy('claude_account_id');

        $blocked = Thread::query()
            ->where('blocked_reason', ThreadBlockReason::UsageLimit)
            ->whereIn('claude_account_id', $accounts->modelKeys())
            ->selectRaw('claude_account_id, count(*) as total')
            ->groupBy('claude_account_id')
            ->pluck('total', 'claude_account_id');

        $covers = app(CoverSharedAccount::class);
        $coverAccounts = ClaudeAccount::query()->with('owner')->whereIn('id', $accounts->pluck('covered_by_account_id')->filter())->get()->keyBy('id');
        $coverOf = [];

        foreach ($accounts as $account) {
            $cover = $account->isSystem() && $account->covered_until?->isFuture() ? $coverAccounts->get((int) $account->covered_by_account_id) : null;

            if ($cover !== null) {
                $coverOf[$account->id] = $cover;
            }
        }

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
                'coverUntil' => $account->isSystem() && ! isset($coverOf[$account->id]) ? $covers->limitResetsAt($account, $now)?->toIso8601String() : null,
                'cover' => isset($coverOf[$account->id]) ? self::cover($account, $coverOf[$account->id], $user, $covers) : null,
                'covering' => array_values($accounts
                    ->filter(fn (ClaudeAccount $shared): bool => ($coverOf[$shared->id] ?? null)?->id === $account->id)
                    ->map(fn (ClaudeAccount $shared): array => ['sharedName' => $shared->name, 'until' => (string) $shared->covered_until?->toIso8601String()])
                    ->all()),
            ];
        }

        return [
            'now' => $now->toIso8601String(),
            'historyDays' => UsageHistory::HISTORY_DAYS,
            'firstSampleAt' => $firstSampleAt === [] ? null : min($firstSampleAt),
            'hasOwnAccount' => $accounts->contains(fn (ClaudeAccount $account): bool => ! $account->isSystem()),
            'coverAccountIds' => array_values($accounts->filter(fn (ClaudeAccount $account): bool => ! $account->isSystem() && $account->isUsable())->map(fn (ClaudeAccount $account): int => $account->id)->all()),
            'accounts' => $rows,
            'breakdown' => app(UsageBreakdown::class)->periods(array_map(intval(...), $accounts->modelKeys()), $now),
        ];
    }

    /**
     * A person sees their own accounts and the shared ones; API keys have no 5-hour or weekly limit.
     *
     * @return Collection<int, ClaudeAccount>
     */
    public static function accounts(User $user): Collection
    {
        return ClaudeAccount::query()
            ->where('kind', '!=', ClaudeAccountKind::ApiKey)
            ->where(fn ($query) => $query->whereNull('owner_user_id')->orWhere('owner_user_id', $user->id))
            ->orderByRaw('owner_user_id is null desc')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array{accountName: string, ownerName: string, isMine: bool, until: string, canStop: bool}
     */
    private static function cover(ClaudeAccount $shared, ClaudeAccount $cover, User $user, CoverSharedAccount $covers): array
    {
        $shared->setRelation('coveredBy', $cover);

        return [
            'accountName' => $cover->is_fallback ? $cover->nameFor($user) : $cover->name,
            'ownerName' => (string) $cover->owner?->name,
            'isMine' => $cover->owner_user_id === $user->id,
            'until' => (string) $shared->covered_until?->toIso8601String(),
            'canStop' => $covers->canStop($user, $shared),
        ];
    }
}
