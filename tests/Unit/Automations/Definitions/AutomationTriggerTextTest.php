<?php

use App\Http\Resources\AutomationRowData;
use App\Models\Automation;

it('says in words when an automation starts', function (array $attributes, ?string $text) {
    expect(AutomationRowData::triggerText(new Automation($attributes), collect([7 => 'Analytics'])))->toBe($text);
})->with([
    'a time, which the browser writes in the clock of the viewer' => [['trigger' => 'time', 'schedule' => ['every' => 'day', 'at' => '08:00']], null],
    'a call' => [['trigger' => 'call'], 'When another tool calls'],
    'a check each hour' => [['trigger' => 'check', 'check' => ['connectionId' => 7, 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100]]], 'Every hour, checks if a number from Analytics is above 100'],
    'a check each half hour' => [['trigger' => 'check', 'check' => ['connectionId' => 7, 'everyMinutes' => 30, 'rule' => ['kind' => 'below', 'value' => 5]]], 'Every 30 minutes, checks if a number from Analytics is below 5'],
    'a check twice a day' => [['trigger' => 'check', 'check' => ['connectionId' => 7, 'everyMinutes' => 720, 'rule' => ['kind' => 'change', 'value' => 20]]], 'Every 12 hours, checks if a number from Analytics moves by more than 20%'],
    'a check once a day' => [['trigger' => 'check', 'check' => ['connectionId' => 7, 'everyMinutes' => 1440, 'rule' => ['kind' => 'above', 'value' => 1]]], 'Every day, checks if a number from Analytics is above 1'],
    'a check every hour and a half' => [['trigger' => 'check', 'check' => ['connectionId' => 7, 'everyMinutes' => 90, 'rule' => ['kind' => 'above', 'value' => 1]]], 'Every 90 minutes, checks if a number from Analytics is above 1'],
    'an event, at once' => [['trigger' => 'event', 'event_trigger' => ['kinds' => ['pull_request.merged']]], 'When a pull request was merged'],
    'two events, once an hour' => [['trigger' => 'event', 'event_trigger' => ['kinds' => ['pull_request.merged', 'issue.labeled'], 'batch' => 'hour']], 'When a pull request was merged or an issue was labeled, once an hour'],
    'three events, once a day' => [['trigger' => 'event', 'event_trigger' => ['kinds' => ['pull_request.merged', 'issue.labeled', 'issue.opened'], 'batch' => 'day']], 'When a pull request was merged or 2 other events happen, once a day'],
    'no event picked' => [['trigger' => 'event', 'event_trigger' => ['kinds' => []]], 'When something happens'],
]);
