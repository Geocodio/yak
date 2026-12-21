<?php

use App\Services\Automations\AutomationVersions;

it('compares a repository\'s own runs a day with the card\'s daily limit it replaces', function (array $from, array $to, bool $loosened) {
    expect(app(AutomationVersions::class)->isLoosened($from, $to))->toBe($loosened);
})->with([
    'a repository allowed more runs than the card' => [['daily_limit' => 2], ['daily_limit' => 2, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 4]]]], true],
    'a repository held at the card\'s runs' => [['daily_limit' => 2], ['daily_limit' => 2, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 2]]]], false],
    'a repository below a raised card' => [['daily_limit' => 2, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 3]]]], ['daily_limit' => 4, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 3]]]], true],
]);

it('reads a missing level for threads as the start mode, as a run does', function (array $from, array $to, bool $loosened) {
    expect(app(AutomationVersions::class)->isLoosened($from, $to))->toBe($loosened);
})->with([
    'dropping a draft level under by itself' => [['start_mode' => 'by_itself', 'outcomes' => ['threads' => 'draft']], ['start_mode' => 'by_itself', 'outcomes' => []], true],
    'dropping a by itself level under draft' => [['start_mode' => 'draft', 'outcomes' => ['threads' => 'by_itself']], ['start_mode' => 'draft', 'outcomes' => []], false],
    'dropping a never level of another kind' => [['start_mode' => 'draft', 'outcomes' => ['labels' => 'never']], ['start_mode' => 'draft', 'outcomes' => []], true],
]);

it('treats narrowing all repositories to a list as tightening, and widening a list as loosening', function (array $from, array $to, bool $loosened) {
    expect(app(AutomationVersions::class)->isLoosened($from, $to))->toBe($loosened);
})->with([
    'all to a list' => [['repository_mode' => 'all', 'repositories' => null], ['repository_mode' => 'list', 'repositories' => ['a/one', 'a/two']], false],
    'a list that grows' => [['repository_mode' => 'list', 'repositories' => ['a/one']], ['repository_mode' => 'list', 'repositories' => ['a/one', 'a/two']], true],
]);
