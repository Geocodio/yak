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

it('runs on every chosen day of the week', function () {
    $schedule = ['every' => 'week', 'at' => '09:00', 'daysOfWeek' => [1, 4]];

    expect(nextTime($schedule, '2027-03-10 10:00'))->toBe('2027-03-11 09:00')
        ->and(nextTime($schedule, '2027-03-11 10:00'))->toBe('2027-03-15 09:00');
});

it('an hourly run keeps its minute in a zone that is half an hour off', function () {
    expect(nextTime(['every' => 'hour', 'at' => '00:15'], '2027-03-10 10:20', 'Asia/Kolkata'))->toBe('2027-03-10 10:45');
});

it('stores one shape for a schedule', function (mixed $given, array $stored) {
    expect(AutomationSchedule::normalize($given))->toBe($stored);
})->with([
    'days in any order, twice' => [['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [4, '1', 4, 9]], ['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [1, 4]]],
    'a single day' => [['every' => 'week', 'at' => '08:30', 'dayOfWeek' => 5], ['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [5]]],
    'all days' => [['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [1, 2, 3, 4, 5, 6, 7]], ['every' => 'day', 'at' => '08:30']],
    'Monday to Friday' => [['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [5, 4, 3, 2, 1]], ['every' => 'weekday', 'at' => '08:30']],
    'a day that not every month has' => [['every' => 'month', 'at' => '08:30', 'dayOfMonth' => 31], ['every' => 'month', 'at' => '08:30', 'dayOfMonth' => 28]],
    'nonsense' => ['soon', ['every' => 'day', 'at' => '09:00']],
]);
