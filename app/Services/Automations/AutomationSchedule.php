<?php

namespace App\Services\Automations;

use App\Models\Automation;
use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * Works out when a time automation runs next, on the wall clock of its time zone.
 */
class AutomationSchedule
{
    /**
     * The first run time after the given moment. A local time that does not exist on a clock
     * change runs shifted forward, one that exists twice runs at its first occurrence, and
     * because the next time always lies after the moment given, a missed time runs once.
     */
    public function next(Automation $automation, CarbonImmutable $after): CarbonImmutable
    {
        $schedule = $automation->schedule ?? ['every' => 'day', 'at' => '09:00'];
        [$hour, $minute] = array_map('intval', explode(':', $schedule['at'] ?? '09:00'));

        if ($schedule['every'] === 'hour') {
            $candidate = $after->setTimezone($automation->timezone ?: 'UTC')->startOfHour()->addMinutes($minute);

            return ($candidate->greaterThan($after) ? $candidate : $candidate->addHour())->utc();
        }

        $local = $after->setTimezone($automation->timezone ?: 'UTC');

        for ($day = 0; $day < 400; $day++) {
            $date = $local->startOfDay()->addDays($day);
            $candidate = $date->setTime($hour, $minute);

            if ($candidate->greaterThan($after) && $this->matchesDay($schedule, $date)) {
                return $candidate->utc();
            }
        }

        return $after->addDay();
    }

    /**
     * @param  array<string, mixed>  $schedule
     */
    private function matchesDay(array $schedule, CarbonImmutable $date): bool
    {
        return match ($schedule['every']) {
            'weekday' => $date->isWeekday(),
            'week' => in_array($date->dayOfWeekIso, self::daysOfWeek($schedule), true),
            'month' => $date->day === (int) ($schedule['dayOfMonth'] ?? 1),
            default => true,
        };
    }

    /**
     * A schedule from a person or an agent, in the one shape that is stored. What cannot be used becomes every day at 09:00.
     *
     * @return array{every: 'hour'|'day'|'weekday'|'week'|'month', at: string, daysOfWeek?: list<int>, dayOfMonth?: int}
     */
    public static function normalize(mixed $schedule): array
    {
        $schedule = is_array($schedule) ? $schedule : [];
        $every = in_array($schedule['every'] ?? null, ['hour', 'day', 'weekday', 'week', 'month'], true) ? $schedule['every'] : 'day';
        $at = is_string($schedule['at'] ?? null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $schedule['at']) === 1 ? $schedule['at'] : '09:00';

        if ($every === 'month') {
            return ['every' => 'month', 'at' => $at, 'dayOfMonth' => min(28, max(1, (int) ($schedule['dayOfMonth'] ?? 1)))];
        }

        if ($every !== 'week') {
            return ['every' => $every, 'at' => $at];
        }

        $days = self::daysOfWeek($schedule);

        return match ($days) {
            [1, 2, 3, 4, 5, 6, 7] => ['every' => 'day', 'at' => $at],
            [1, 2, 3, 4, 5] => ['every' => 'weekday', 'at' => $at],
            default => ['every' => 'week', 'at' => $at, 'daysOfWeek' => $days],
        };
    }

    /**
     * Time zones that PHP knows, with the older names that some browsers still report, like Asia/Calcutta.
     *
     * @return list<string>
     */
    public static function timezones(): array
    {
        return timezone_identifiers_list(DateTimeZone::ALL_WITH_BC);
    }

    /**
     * The most runs a day for a new automation: enough for every run of its schedule.
     *
     * @param  array<string, mixed>|null  $schedule
     */
    public static function dailyLimit(?array $schedule): int
    {
        return ($schedule['every'] ?? null) === 'hour' ? 24 : 4;
    }

    /**
     * The days of a weekly schedule, Monday is 1. `dayOfWeek` is the single day of a schedule that was saved with one.
     *
     * @param  array<string, mixed>  $schedule
     * @return list<int>
     */
    private static function daysOfWeek(array $schedule): array
    {
        $days = array_filter(array_map(intval(...), (array) ($schedule['daysOfWeek'] ?? $schedule['dayOfWeek'] ?? [])), fn (int $day): bool => $day >= 1 && $day <= 7);
        $days = array_values(array_unique($days));
        sort($days);

        return $days === [] ? [1] : $days;
    }
}
