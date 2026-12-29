<?php

use App\Models\Automation;
use App\Services\Automations\AutomationSchedule;
use Carbon\CarbonImmutable;

function runnerAreaNextTime(array $schedule, string $after, string $timezone = 'UTC'): string
{
    $automation = new Automation(['schedule' => $schedule, 'timezone' => $timezone]);

    return (new AutomationSchedule)->next($automation, CarbonImmutable::parse($after, 'UTC'))->format('Y-m-d H:i e');
}

it('finds the next time on the wall clock of the time zone', function (array $schedule, string $after, string $expected, string $timezone = 'UTC') {
    expect(runnerAreaNextTime($schedule, $after, $timezone))->toBe("{$expected} UTC");
})->with([
    'each hour at a minute' => [['every' => 'hour', 'at' => '09:15'], '2027-03-10 10:20', '2027-03-10 11:15'],
    'later in the same hour' => [['every' => 'hour', 'at' => '00:15'], '2027-03-10 10:14', '2027-03-10 10:15'],
    'the moment itself is past' => [['every' => 'hour', 'at' => '00:15'], '2027-03-10 10:15', '2027-03-10 11:15'],
    'each hour in a zone half an hour off' => [['every' => 'hour', 'at' => '00:15'], '2027-03-10 10:20', '2027-03-10 10:45', 'Asia/Kolkata'],
    'each day, tomorrow' => [['every' => 'day', 'at' => '08:00'], '2027-03-10 12:00', '2027-03-11 07:00', 'Europe/Copenhagen'],
    'each day, still today' => [['every' => 'day', 'at' => '08:00'], '2027-03-10 06:00', '2027-03-10 07:00', 'Europe/Copenhagen'],
    'a weekday after Friday' => [['every' => 'weekday', 'at' => '09:00'], '2027-03-12 10:00', '2027-03-15 09:00'],
    'one day of the week, saved as a single day' => [['every' => 'week', 'at' => '09:00', 'dayOfWeek' => 3], '2027-03-10 10:00', '2027-03-17 09:00'],
    'the first of two chosen days' => [['every' => 'week', 'at' => '09:00', 'daysOfWeek' => [1, 4]], '2027-03-10 10:00', '2027-03-11 09:00'],
    'the second of two chosen days' => [['every' => 'week', 'at' => '09:00', 'daysOfWeek' => [1, 4]], '2027-03-11 10:00', '2027-03-15 09:00'],
    'each month' => [['every' => 'month', 'at' => '06:30', 'dayOfMonth' => 5], '2027-03-10 10:00', '2027-04-05 06:30'],
    'a time that the clock change skips runs an hour later' => [['every' => 'day', 'at' => '02:30'], '2027-03-14 04:00', '2027-03-14 07:30', 'America/New_York'],
    'the day after the skipped time' => [['every' => 'day', 'at' => '02:30'], '2027-03-14 07:30', '2027-03-15 06:30', 'America/New_York'],
    'a time that exists twice runs at the first one' => [['every' => 'day', 'at' => '01:30'], '2027-11-07 03:00', '2027-11-07 05:30', 'America/New_York'],
    'and not again at the second one' => [['every' => 'day', 'at' => '01:30'], '2027-11-07 05:30', '2027-11-08 06:30', 'America/New_York'],
]);

it('stores one shape for a schedule', function (mixed $given, array $stored) {
    expect(AutomationSchedule::normalize($given))->toBe($stored);
})->with([
    'days in any order, twice, with days that do not exist' => [['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [4, '1', 4, 8, 0]], ['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [1, 4]]],
    'Monday and Sunday are days' => [['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [7, 1]], ['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [1, 7]]],
    'a single day' => [['every' => 'week', 'at' => '08:30', 'dayOfWeek' => 5], ['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [5]]],
    'no day is Monday' => [['every' => 'week', 'at' => '08:30'], ['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [1]]],
    'all days' => [['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [1, 2, 3, 4, 5, 6, 7]], ['every' => 'day', 'at' => '08:30']],
    'Monday to Friday' => [['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [5, 4, 3, 2, 1]], ['every' => 'weekday', 'at' => '08:30']],
    'a day that not every month has' => [['every' => 'month', 'at' => '08:30', 'dayOfMonth' => 31], ['every' => 'month', 'at' => '08:30', 'dayOfMonth' => 28]],
    'a month without a day' => [['every' => 'month', 'at' => '23:59'], ['every' => 'month', 'at' => '23:59', 'dayOfMonth' => 1]],
    'a day before the first' => [['every' => 'month', 'at' => '00:00', 'dayOfMonth' => 0], ['every' => 'month', 'at' => '00:00', 'dayOfMonth' => 1]],
    'a time that does not exist on a clock' => [['every' => 'hour', 'at' => '24:00'], ['every' => 'hour', 'at' => '09:00']],
    'nonsense' => ['soon', ['every' => 'day', 'at' => '09:00']],
]);

it('allows as many runs a day as an hourly schedule needs, and four otherwise', function (?array $schedule, int $limit) {
    expect(AutomationSchedule::dailyLimit($schedule))->toBe($limit);
})->with([
    'hourly' => [['every' => 'hour'], 24],
    'daily' => [['every' => 'day'], 4],
    'no schedule' => [null, 4],
]);
