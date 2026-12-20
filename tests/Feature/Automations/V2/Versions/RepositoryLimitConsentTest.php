<?php

use App\Services\Automations\AutomationVersions;

it('compares a repository\'s own runs a day with the card\'s daily limit it replaces', function (array $from, array $to, bool $loosened) {
    expect(app(AutomationVersions::class)->isLoosened($from, $to))->toBe($loosened);
})->with([
    'a repository allowed more runs than the card' => [['daily_limit' => 2], ['daily_limit' => 2, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 4]]]], true],
    'a repository held at the card\'s runs' => [['daily_limit' => 2], ['daily_limit' => 2, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 2]]]], false],
    'a repository below a raised card' => [['daily_limit' => 2, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 3]]]], ['daily_limit' => 4, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 3]]]], true],
]);
