<?php

namespace App\Services\ClaudeAccounts;

use App\Enums\UsageWindow;
use App\Models\ClaudeAccountUsageSample;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;

/**
 * Turns one account's stored readings into what the usage limits page shows:
 * the latest reading of each window, five weekly windows of history, the
 * 5-hour windows inside them and a pace for the current week.
 *
 * @phpstan-type Meter array{percent: int, resetsAt: string, status: string, recordedAt: string, isReset: bool}
 * @phpstan-type Week array{startsAt: string, endsAt: string, used: int, isCurrent: bool, limitReached: bool, waitMinutes: int}
 * @phpstan-type FiveHourWindow array{startsAt: string, endsAt: string, lastReadAt: string, peak: int, limitReached: bool, waitMinutes: int, weeklyAfter: ?int}
 * @phpstan-type Pace array{runsOutAt: ?string, endPercent: ?int}
 */
class UsageHistory
{
    public const HISTORY_DAYS = 35;

    private const WEEKS = 5;

    private const FIVE_HOUR_FALLBACK_DAYS = 7;

    private const SERIES_BUCKET_SECONDS = 3600;

    /** Runs side by side report slightly different readings, so a smaller drop is not a reset. */
    private const RESET_DROP = 0.02;

    /**
     * @param  Collection<int, ClaudeAccountUsageSample>  $samples  the account's samples, oldest first
     * @return array{
     *     readAt: ?string,
     *     firstSampleAt: ?string,
     *     hasFiveHour: bool,
     *     current: array{fiveHour: ?Meter, sevenDay: ?Meter, fable: ?Meter},
     *     pace: ?Pace,
     *     weeks: list<Week>,
     *     windows: list<FiveHourWindow>,
     *     weeklySeries: list<array{at: string, percent: int}>,
     * }
     */
    public function for(Collection $samples, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $since = $now->subDays(self::HISTORY_DAYS);

        $fiveHourAll = $samples->filter(fn (ClaudeAccountUsageSample $sample): bool => $sample->window === UsageWindow::FiveHour);
        $sevenDayAll = $samples->filter(fn (ClaudeAccountUsageSample $sample): bool => $sample->window === UsageWindow::SevenDay);
        $latestBucket = $samples->max(fn (ClaudeAccountUsageSample $sample): int => $sample->bucket_at->getTimestamp());

        $hasFiveHour = $fiveHourAll->contains(fn (ClaudeAccountUsageSample $sample): bool => $sample->bucket_at->getTimestamp() === $latestBucket)
            || $fiveHourAll->contains(fn (ClaudeAccountUsageSample $sample): bool => $sample->recorded_at->gte($now->subDays(self::FIVE_HOUR_FALLBACK_DAYS)));

        $sevenDay = $sevenDayAll->filter(fn (ClaudeAccountUsageSample $sample): bool => $sample->recorded_at->gte($since))->values();
        $fiveHour = $hasFiveHour ? $fiveHourAll->filter(fn (ClaudeAccountUsageSample $sample): bool => $sample->recorded_at->gte($since))->values() : collect();

        $weeks = $this->weeks($sevenDay, $now);
        $currentSevenDay = $this->meter($sevenDayAll->last(), $now);

        return [
            'readAt' => $samples->max('recorded_at')?->toIso8601String(),
            'firstSampleAt' => $samples->filter(fn (ClaudeAccountUsageSample $sample): bool => $sample->recorded_at->gte($since))->min('recorded_at')?->toIso8601String(),
            'hasFiveHour' => $hasFiveHour,
            'current' => [
                'fiveHour' => $hasFiveHour ? $this->meter($fiveHourAll->last(), $now) : null,
                'sevenDay' => $currentSevenDay,
                'fable' => $this->meter($samples->last(fn (ClaudeAccountUsageSample $sample): bool => $sample->window === UsageWindow::Fable), $now),
            ],
            'pace' => $currentSevenDay === null || $currentSevenDay['isReset'] ? null : $this->pace($currentSevenDay, $weeks === [] ? 0 : $weeks[array_key_last($weeks)]['used'], $now),
            'weeks' => $weeks,
            'windows' => $this->windows($fiveHour, $sevenDay, $now),
            'weeklySeries' => $this->series($sevenDay),
        ];
    }

    /**
     * The 5-hour and weekly meter of each account now, for a page that shows no history. Reads only the latest sample of
     * each window, which is all that `current` is made of.
     *
     * @param  list<int>  $accountIds
     * @return array<int, array{fiveHour: ?Meter, weekly: ?Meter}>
     */
    public function currentMeters(array $accountIds): array
    {
        $now = CarbonImmutable::now();
        $latest = ClaudeAccountUsageSample::query()
            ->select('claude_account_id', 'window')
            ->selectRaw('max(bucket_at) as latest_bucket_at')
            ->whereIn('claude_account_id', $accountIds)
            ->groupBy('claude_account_id', 'window');

        $samples = ClaudeAccountUsageSample::query()
            ->select('claude_account_usage_samples.*')
            ->joinSub($latest, 'latest', fn (JoinClause $join) => $join
                ->on('latest.claude_account_id', '=', 'claude_account_usage_samples.claude_account_id')
                ->on('latest.window', '=', 'claude_account_usage_samples.window')
                ->on('latest.latest_bucket_at', '=', 'claude_account_usage_samples.bucket_at'))
            ->where('recorded_at', '>=', $now->subDays(self::HISTORY_DAYS + 7))
            ->get()
            ->groupBy('claude_account_id');

        $meters = [];

        foreach ($accountIds as $accountId) {
            $current = $this->for($samples->get($accountId, collect()), $now)['current'];
            $meters[$accountId] = ['fiveHour' => $current['fiveHour'], 'weekly' => $current['sevenDay']];
        }

        return $meters;
    }

    /**
     * @return ?Meter
     */
    private function meter(?ClaudeAccountUsageSample $sample, CarbonImmutable $now): ?array
    {
        if ($sample === null) {
            return null;
        }

        $isReset = $sample->resets_at->lte($now);

        return [
            'percent' => $isReset ? 0 : $this->percent($sample->utilisation),
            'resetsAt' => $sample->resets_at->toIso8601String(),
            'status' => $sample->status,
            'recordedAt' => $sample->recorded_at->toIso8601String(),
            'isReset' => $isReset,
        ];
    }

    /**
     * @param  Collection<int, ClaudeAccountUsageSample>  $sevenDay
     * @return list<Week>
     */
    private function weeks(Collection $sevenDay, CarbonImmutable $now): array
    {
        return array_values($sevenDay
            ->groupBy(fn (ClaudeAccountUsageSample $sample): int => $sample->resets_at->getTimestamp())
            ->sortKeys()
            ->take(-self::WEEKS)
            ->map(function (Collection $group, int $resetsAt) use ($now): array {
                $endsAt = CarbonImmutable::createFromTimestampUTC($resetsAt);
                $stretches = $this->stretches($group);
                $limit = $this->limit($stretches, $endsAt, $now);

                return [
                    'startsAt' => $endsAt->subDays(7)->toIso8601String(),
                    'endsAt' => $endsAt->toIso8601String(),
                    'used' => $this->percent($this->used($stretches)),
                    'isCurrent' => $endsAt->gt($now),
                    'limitReached' => $limit['reached'],
                    'waitMinutes' => $limit['waitMinutes'],
                ];
            })
            ->all());
    }

    /**
     * @param  Collection<int, ClaudeAccountUsageSample>  $fiveHour
     * @param  Collection<int, ClaudeAccountUsageSample>  $sevenDay
     * @return list<FiveHourWindow>
     */
    private function windows(Collection $fiveHour, Collection $sevenDay, CarbonImmutable $now): array
    {
        $weekly = $sevenDay->values();

        return array_values($fiveHour
            ->groupBy(fn (ClaudeAccountUsageSample $sample): int => $sample->resets_at->getTimestamp())
            ->sortKeys()
            ->map(function (Collection $group, int $resetsAt) use ($weekly, $now): array {
                $endsAt = CarbonImmutable::createFromTimestampUTC($resetsAt);
                $peak = $this->percent((float) $group->max('utilisation'));
                $limit = $this->limit($this->stretches($group), $endsAt, $now);
                $lastReadAt = $group->max('recorded_at');
                $weeklyAfter = $weekly->last(fn (ClaudeAccountUsageSample $sample): bool => $sample->recorded_at->lte($lastReadAt));

                return [
                    'startsAt' => $endsAt->subHours(5)->toIso8601String(),
                    'endsAt' => $endsAt->toIso8601String(),
                    'lastReadAt' => $lastReadAt->toIso8601String(),
                    'peak' => $peak,
                    'limitReached' => $limit['reached'],
                    'waitMinutes' => $limit['waitMinutes'],
                    'weeklyAfter' => $weeklyAfter === null ? null : $this->percent($weeklyAfter->utilisation),
                ];
            })
            ->all());
    }

    /**
     * Splits a window's readings wherever the use drops: Claude reset all or a part of the limit early.
     *
     * @param  Collection<int, ClaudeAccountUsageSample>  $group
     * @return list<non-empty-list<ClaudeAccountUsageSample>>
     */
    private function stretches(Collection $group): array
    {
        $stretches = [];
        $current = [];
        $highest = 0.0;

        foreach ($group as $sample) {
            if ($current !== [] && $sample->utilisation < $highest - self::RESET_DROP) {
                $stretches[] = $current;
                $current = [];
                $highest = 0.0;
            }

            $current[] = $sample;
            $highest = max($highest, $sample->utilisation);
        }

        return $current === [] ? $stretches : [...$stretches, $current];
    }

    /**
     * The sum of the increases, so an early reset hides no use. It passes 1.0 when more than one limit was used.
     *
     * @param  list<non-empty-list<ClaudeAccountUsageSample>>  $stretches
     */
    private function used(array $stretches): float
    {
        $used = 0.0;

        foreach ($stretches as $index => $stretch) {
            $used += $this->highest($stretch) - ($index === 0 ? 0.0 : $stretch[0]->utilisation);
        }

        return $used;
    }

    /**
     * @param  non-empty-list<ClaudeAccountUsageSample>  $stretch
     */
    private function highest(array $stretch): float
    {
        return max(array_map(fn (ClaudeAccountUsageSample $sample): float => $sample->utilisation, $stretch));
    }

    /**
     * Whether a window hit its limit and for how long work waited: from the first rejected reading of each stretch to
     * the drop that ended it, to the reset, or to now while the window runs.
     *
     * @param  list<non-empty-list<ClaudeAccountUsageSample>>  $stretches
     * @return array{reached: bool, waitMinutes: int}
     */
    private function limit(array $stretches, CarbonImmutable $endsAt, CarbonImmutable $now): array
    {
        $isReached = false;
        $waitMinutes = 0;

        foreach ($stretches as $index => $stretch) {
            $firstRejected = array_find($stretch, fn (ClaudeAccountUsageSample $sample): bool => $sample->status === 'rejected');
            $isReached = $isReached || $firstRejected !== null || $this->percent($this->highest($stretch)) >= 100;

            if ($firstRejected !== null) {
                $waitUntil = isset($stretches[$index + 1]) ? $stretches[$index + 1][0]->recorded_at : $endsAt->min($now);
                $waitMinutes += max(0, (int) round($firstRejected->recorded_at->diffInMinutes($waitUntil, false)));
            }
        }

        return ['reached' => $isReached, 'waitMinutes' => $waitMinutes];
    }

    /**
     * The weekly line: the last reading of each hour, so a drop at a reset stays visible.
     *
     * @param  Collection<int, ClaudeAccountUsageSample>  $sevenDay
     * @return list<array{at: string, percent: int}>
     */
    private function series(Collection $sevenDay): array
    {
        return array_values($sevenDay
            ->groupBy(fn (ClaudeAccountUsageSample $sample): int => intdiv($sample->recorded_at->getTimestamp(), self::SERIES_BUCKET_SECONDS))
            ->map(fn (Collection $group): array => [
                'at' => $group->last()?->recorded_at->toIso8601String() ?? '',
                'percent' => $this->percent((float) $group->last()?->utilisation),
            ])
            ->all());
    }

    /**
     * A straight-line projection from the week's use so far: when the limit runs out, or where it ends.
     *
     * @param  Meter  $weekly
     * @param  int  $used  the percent used this week, also from before an early reset
     * @return ?Pace
     */
    private function pace(array $weekly, int $used, CarbonImmutable $now): ?array
    {
        $endsAt = CarbonImmutable::parse($weekly['resetsAt']);
        $elapsedSeconds = $now->getTimestamp() - $endsAt->subDays(7)->getTimestamp();
        $weekSeconds = 7 * 86400;

        if ($used <= 0 || $elapsedSeconds < 3600 || $elapsedSeconds > $weekSeconds) {
            return null;
        }

        $projected = $weekly['percent'] + $used / $elapsedSeconds * ($weekSeconds - $elapsedSeconds);

        if ($projected < 100) {
            return ['runsOutAt' => null, 'endPercent' => (int) (round($projected / 5) * 5)];
        }

        $secondsLeft = (100 - $weekly['percent']) / ($used / $elapsedSeconds);
        $runsOutAt = (int) (round(($now->getTimestamp() + $secondsLeft) / 600) * 600);

        return ['runsOutAt' => CarbonImmutable::createFromTimestampUTC($runsOutAt)->toIso8601String(), 'endPercent' => null];
    }

    private function percent(float $utilisation): int
    {
        return (int) round($utilisation * 100);
    }
}
