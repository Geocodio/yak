<?php

use App\Http\Resources\AutomationRowData;
use App\Models\Automation;
use Illuminate\Support\Collection;

function boardAreaTriggerText(array $attributes, array $connections = [7 => 'Reports']): ?string
{
    return AutomationRowData::triggerText((new Automation)->forceFill($attributes), new Collection($connections));
}

it('says in words what an event automation waits for', function (array $event, string $text): void {
    expect(boardAreaTriggerText(['trigger' => 'event', 'event_trigger' => $event]))->toBe($text);
})->with([
    'one event, each time' => [['kinds' => ['pull_request.merged'], 'batch' => 'each'], 'When a pull request was merged'],
    'one event, no batch chosen' => [['kinds' => ['pull_request.merged']], 'When a pull request was merged'],
    'one event, collected daily' => [['kinds' => ['pull_request.merged'], 'batch' => 'day'], 'When a pull request was merged, once a day'],
    'two events, collected hourly' => [['kinds' => ['release.published', 'ci.failed_default_branch'], 'batch' => 'hour'], 'When a release was published or CI failed on the default branch, once an hour'],
    'several events' => [['kinds' => ['issue.opened', 'issue.labeled', 'release.published'], 'batch' => 'each'], 'When an issue was opened or 2 other events happen'],
    'no event it knows' => [['kinds' => ['made.up'], 'batch' => 'each'], 'When something happens'],
]);

it('says how often a check reads which number and by which rule', function (int $every, array $rule, string $text): void {
    expect(boardAreaTriggerText(['trigger' => 'check', 'check' => ['connectionId' => 7, 'everyMinutes' => $every, 'rule' => $rule]]))->toBe($text);
})->with([
    [60, ['kind' => 'above', 'value' => 100], 'Every hour, checks if a number from Reports is above 100'],
    [1440, ['kind' => 'below', 'value' => 5], 'Every day, checks if a number from Reports is below 5'],
    [120, ['kind' => 'change', 'value' => 10], 'Every 2 hours, checks if a number from Reports moves by more than 10%'],
    [90, ['kind' => 'above', 'value' => 1], 'Every 90 minutes, checks if a number from Reports is above 1'],
]);

it('says that a call waits for another tool, and leaves a time to the browser', function (): void {
    expect(boardAreaTriggerText(['trigger' => 'call']))->toBe('When another tool calls')
        ->and(boardAreaTriggerText(['trigger' => 'time', 'schedule' => ['every' => 'day', 'at' => '08:00']]))->toBeNull()
        ->and(boardAreaTriggerText(['trigger' => 'time', 'built_in' => 'flaky-test']))->toBe('Every 2 hours, from the CI logs')
        ->and(boardAreaTriggerText(['trigger' => 'time', 'built_in' => 'flaky-test', 'schedule' => ['every' => 'day']]))->toBeNull();
});
