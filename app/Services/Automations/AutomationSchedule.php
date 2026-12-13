<?php

namespace App\Services\Automations;

use App\Models\Automation;
use Carbon\CarbonImmutable;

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
            $candidate = $after->utc()->startOfHour()->addMinutes($minute);

            return $candidate->greaterThan($after) ? $candidate : $candidate->addHour();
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
            'week' => $date->dayOfWeekIso === (int) ($schedule['dayOfWeek'] ?? 1),
            'month' => $date->day === (int) ($schedule['dayOfMonth'] ?? 1),
            default => true,
        };
    }
}
