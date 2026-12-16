<?php

namespace App\Services\ClaudeAccounts;

use App\Enums\UsageWindow;
use App\Models\ClaudeAccountUsageSample;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Turns one account's stored readings into what the usage limits page shows:
 * the latest reading of each window, five weekly windows of history, the
 * 5-hour windows inside them and a pace for the current week.
 *
 * @phpstan-type Meter array{percent: int, resetsAt: string, status: string, recordedAt: string, isReset: bool}
 * @phpstan-type Week array{startsAt: string, endsAt: string, peak: int, isCurrent: bool, limitReached: bool, waitMinutes: int}
 * @phpstan-type FiveHourWindow array{startsAt: string, endsAt: string, lastReadAt: string, peak: int, limitReached: bool, waitMinutes: int, weeklyAfter: ?int}
 * @phpstan-type Pace array{runsOutAt: ?string, endPercent: ?int}
 */
class UsageHistory
{
    public const HISTORY_DAYS = 35;

    private const WEEKS = 5;

    private const FIVE_HOUR_FALLBACK_DAYS = 7;

    private const SERIES_BUCKET_SECONDS = 3600;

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
            'pace' => $currentSevenDay === null || $currentSevenDay['isReset'] ? null : $this->pace($currentSevenDay, $now),
            'weeks' => $weeks,
            'windows' => $this->windows($fiveHour, $sevenDay, $now),
            'weeklySeries' => $this->series($sevenDay),
        ];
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
                $peak = $this->percent((float) $group->max('utilisation'));
                $limit = $this->limit($group, $peak, $endsAt, $now);

                return [
                    'startsAt' => $endsAt->subDays(7)->toIso8601String(),
                    'endsAt' => $endsAt->toIso8601String(),
                    'peak' => $peak,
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
                $limit = $this->limit($group, $peak, $endsAt, $now);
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
     * Whether a window hit its limit and for how long work waited: from the
     * first rejected reading to the reset, or to now while the window runs.
     *
     * @param  Collection<int, ClaudeAccountUsageSample>  $group
     * @return array{reached: bool, waitMinutes: int}
     */
    private function limit(Collection $group, int $peak, CarbonImmutable $endsAt, CarbonImmutable $now): array
    {
        $firstRejected = $group->first(fn (ClaudeAccountUsageSample $sample): bool => $sample->status === 'rejected');
        $waitUntil = $endsAt->lt($now) ? $endsAt : $now;
        $waitMinutes = $firstRejected === null ? 0 : max(0, (int) round($firstRejected->recorded_at->diffInMinutes($waitUntil, false)));

        return ['reached' => $firstRejected !== null || $peak >= 100, 'waitMinutes' => $waitMinutes];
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
     * A straight-line projection of the week's use: when it runs out, or where it ends.
     *
     * @param  Meter  $weekly
     * @return ?Pace
     */
    private function pace(array $weekly, CarbonImmutable $now): ?array
    {
        $endsAt = CarbonImmutable::parse($weekly['resetsAt']);
        $elapsedSeconds = $now->getTimestamp() - $endsAt->subDays(7)->getTimestamp();
        $weekSeconds = 7 * 86400;

        if ($weekly['percent'] <= 0 || $elapsedSeconds < 3600 || $elapsedSeconds > $weekSeconds) {
            return null;
        }

        $projected = $weekly['percent'] / ($elapsedSeconds / $weekSeconds);

        if ($projected < 100) {
            return ['runsOutAt' => null, 'endPercent' => (int) (round($projected / 5) * 5)];
        }

        $secondsLeft = (100 - $weekly['percent']) / ($weekly['percent'] / $elapsedSeconds);
        $runsOutAt = (int) (round(($now->getTimestamp() + $secondsLeft) / 600) * 600);

        return ['runsOutAt' => CarbonImmutable::createFromTimestampUTC($runsOutAt)->toIso8601String(), 'endPercent' => null];
    }

    private function percent(float $utilisation): int
    {
        return (int) round($utilisation * 100);
    }
}
