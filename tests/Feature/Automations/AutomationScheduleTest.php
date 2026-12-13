<?php

use App\Models\Automation;
use App\Services\Automations\AutomationSchedule;
use Carbon\CarbonImmutable;

function nextTime(array $schedule, string $after, string $timezone = 'UTC'): string
{
    $automation = Automation::factory()->make(['schedule' => $schedule, 'timezone' => $timezone]);

    return app(AutomationSchedule::class)->next($automation, CarbonImmutable::parse($after, 'UTC'))->utc()->format('Y-m-d H:i');
}

it('hour, day, weekday, week and month give the right next time in the time zone', function () {
    expect(nextTime(['every' => 'hour', 'at' => '09:15'], '2027-03-10 10:20'))->toBe('2027-03-10 11:15')
        ->and(nextTime(['every' => 'day', 'at' => '08:00'], '2027-03-10 12:00', 'Europe/Copenhagen'))->toBe('2027-03-11 07:00')
        ->and(nextTime(['every' => 'day', 'at' => '08:00'], '2027-03-10 06:00', 'Europe/Copenhagen'))->toBe('2027-03-10 07:00')
        ->and(nextTime(['every' => 'weekday', 'at' => '09:00'], '2027-03-12 10:00'))->toBe('2027-03-15 09:00')
        ->and(nextTime(['every' => 'week', 'at' => '09:00', 'dayOfWeek' => 3], '2027-03-10 10:00'))->toBe('2027-03-17 09:00')
        ->and(nextTime(['every' => 'month', 'at' => '06:30', 'dayOfMonth' => 5], '2027-03-10 10:00'))->toBe('2027-04-05 06:30');
});

it('a time that does not exist or exists twice on a clock change runs once', function () {
    // 2027-03-14: New York skips 02:00 to 03:00. A daily 02:30 run happens once, at 03:30 local.
    $first = nextTime(['every' => 'day', 'at' => '02:30'], '2027-03-14 04:00', 'America/New_York');
    $second = nextTime(['every' => 'day', 'at' => '02:30'], $first, 'America/New_York');

    expect($first)->toBe('2027-03-14 07:30')->and($second)->toBe('2027-03-15 06:30');

    // 2027-11-07: New York repeats 01:00 to 02:00. A daily 01:30 run happens once, at the first 01:30.
    $firstOfTwo = nextTime(['every' => 'day', 'at' => '01:30'], '2027-11-07 03:00', 'America/New_York');
    $afterIt = nextTime(['every' => 'day', 'at' => '01:30'], $firstOfTwo, 'America/New_York');

    expect($firstOfTwo)->toBe('2027-11-07 05:30')->and($afterIt)->toBe('2027-11-08 06:30');
});
