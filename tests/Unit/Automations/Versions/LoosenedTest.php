<?php

use App\Services\Automations\AutomationVersions;
use App\Services\Automations\Guardrails;

/** The comparison of two cards, with the limits that Yak ships and no saved team settings. */
function versionsAreaComparer(): AutomationVersions
{
    return new AutomationVersions(new class extends Guardrails
    {
        public function defaults(): array
        {
            return Guardrails::DEFAULTS;
        }

        public function ceilings(): array
        {
            return Guardrails::CEILINGS;
        }
    });
}

/**
 * @return array<string, mixed>
 */
function versionsAreaCard(array $changes = []): array
{
    return [
        'name' => 'Card', 'prompt' => "Line one\nLine two", 'daily_limit' => 4, 'start_mode' => 'draft', 'repository_mode' => 'list', 'repositories' => ['a/one'],
        'steps' => [['step' => 'flaky_tests']], 'outcomes' => ['threads' => 'draft'], 'allowed_writes' => ['x.y'], 'guardrails' => ['runs_per_day' => 4],
        ...$changes,
    ];
}

it('needs consent for a change that does more, and not for one that does the same or less', function (array $changes, bool $needsConsent): void {
    expect(versionsAreaComparer()->needsConsent(versionsAreaCard(), versionsAreaCard($changes)))->toBe($needsConsent);
})->with([
    'nothing' => [[], false],
    'only the name' => [['name' => 'New name'], false],
    'a new prompt' => [['prompt' => 'Something else'], true],
    'repository notes' => [['repository_notes' => ['a/one' => 'x']], true],
    'another repository' => [['repository' => 'a/two'], true],
    'another account' => [['claude_account_id' => 7], true],
    'a check' => [['check' => ['tool' => 'x']], true],
    'another trigger' => [['trigger' => 'call'], true],
    'lower limit' => [['daily_limit' => 2], false],
    'raised limit' => [['daily_limit' => 5], true],
    'start never' => [['start_mode' => 'never'], false],
    'start by itself' => [['start_mode' => 'by_itself'], true],
    'fewer repositories' => [['repositories' => []], false],
    'more repositories' => [['repositories' => ['a/one', 'a/two']], true],
    'all repositories' => [['repository_mode' => 'all'], true],
    'another step' => [['steps' => [['step' => 'flaky_tests'], ['step' => 'ci_timing']]], true],
    'no step, so no gate' => [['steps' => []], true],
    'other step settings' => [['steps' => [['step' => 'flaky_tests', 'settings' => ['days' => 30]]]], true],
    'higher outcome' => [['outcomes' => ['threads' => 'by_itself']], true],
    'lower outcome' => [['outcomes' => ['threads' => 'never']], false],
    'a new outcome kind at the default' => [['outcomes' => ['threads' => 'draft', 'plans' => 'draft']], false],
    'a new outcome kind by itself' => [['outcomes' => ['threads' => 'draft', 'plans' => 'by_itself']], true],
    'a level removed that equals the default' => [['outcomes' => []], false],
    'another write' => [['allowed_writes' => ['x.y', 'x.z']], true],
    'fewer writes' => [['allowed_writes' => []], false],
    'a repository allowed more runs' => [['guardrails' => ['runs_per_day' => 4, 'repositories' => ['a/one' => ['runs_per_day' => 5]]]], true],
    'a repository allowed fewer runs' => [['guardrails' => ['runs_per_day' => 4, 'repositories' => ['a/one' => ['runs_per_day' => 2]]]], false],
    'a repository allowed more open threads' => [['guardrails' => ['runs_per_day' => 4, 'repositories' => ['a/one' => ['open_at_once' => 6]]]], true],
    'a repository allowed fewer open threads' => [['guardrails' => ['runs_per_day' => 4, 'repositories' => ['a/one' => ['open_at_once' => 2]]]], false],
    'more runs a day' => [['guardrails' => ['runs_per_day' => 6]], true],
    'fewer runs a day' => [['guardrails' => ['runs_per_day' => 2]], false],
    'more threads per run' => [['guardrails' => ['runs_per_day' => 4, 'threads_per_run' => 4]], true],
    'fewer threads per run' => [['guardrails' => ['runs_per_day' => 4, 'threads_per_run' => 2]], false],
    'more open at once' => [['guardrails' => ['runs_per_day' => 4, 'open_at_once' => 6]], true],
    'more closed pull requests before a pause' => [['guardrails' => ['runs_per_day' => 4, 'merge_rate_closed' => 4]], true],
    'fewer closed pull requests before a pause' => [['guardrails' => ['runs_per_day' => 4, 'merge_rate_closed' => 2]], false],
    'more failures before a pause' => [['guardrails' => ['runs_per_day' => 4, 'failure_pause' => 3]], true],
    'fewer failures before a pause' => [['guardrails' => ['runs_per_day' => 4, 'failure_pause' => 1]], false],
    'more days without attention' => [['guardrails' => ['runs_per_day' => 4, 'attention_days' => 15]], true],
    'fewer days without attention' => [['guardrails' => ['runs_per_day' => 4, 'attention_days' => 13]], false],
    'a shorter merge-rate window' => [['guardrails' => ['runs_per_day' => 4, 'merge_rate_window' => 4]], true],
    'a longer merge-rate window' => [['guardrails' => ['runs_per_day' => 4, 'merge_rate_window' => 6]], false],
    'longer same work wait' => [['guardrails' => ['runs_per_day' => 4, 'same_work_days' => 31]], false],
    'shorter same work wait' => [['guardrails' => ['runs_per_day' => 4, 'same_work_days' => 29]], true],
    'more frequent event batches' => [['guardrails' => ['runs_per_day' => 4, 'event_batch' => 'hour']], true],
    'new event filters' => [['event_trigger' => ['filters' => ['labels' => ['bug']]]], true],
    'a new event kind' => [['event_trigger' => ['kinds' => ['pull_request.merged']]], true],
]);

it('compares what a repository ends up with to the daily limit of the card', function (array $from, array $to, bool $loosened): void {
    expect(versionsAreaComparer()->isLoosened($from, $to))->toBe($loosened);
})->with([
    'a repository allowed more runs than the card' => [['daily_limit' => 2], ['daily_limit' => 2, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 4]]]], true],
    'a repository held at the runs of the card' => [['daily_limit' => 2], ['daily_limit' => 2, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 2]]]], false],
    'a repository limit removed under a higher card' => [['daily_limit' => 4, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 2]]]], ['daily_limit' => 4], true],
    'a repository limit removed under a lower card' => [['daily_limit' => 4, 'guardrails' => ['repositories' => ['a/one' => ['runs_per_day' => 6]]]], ['daily_limit' => 4], false],
    'dropping a draft level under by itself' => [['start_mode' => 'by_itself', 'outcomes' => ['threads' => 'draft']], ['start_mode' => 'by_itself', 'outcomes' => []], true],
    'dropping a by itself level under draft' => [['start_mode' => 'draft', 'outcomes' => ['threads' => 'by_itself']], ['start_mode' => 'draft', 'outcomes' => []], false],
    'dropping a never level of another kind' => [['start_mode' => 'draft', 'outcomes' => ['labels' => 'never']], ['start_mode' => 'draft', 'outcomes' => []], true],
    'all repositories narrowed to a list' => [['repository_mode' => 'all', 'repositories' => null], ['repository_mode' => 'list', 'repositories' => ['a/one', 'a/two']], false],
    'a list that grows' => [['repository_mode' => 'list', 'repositories' => ['a/one']], ['repository_mode' => 'list', 'repositories' => ['a/one', 'a/two']], true],
    'clearing the batch of the When box under a daily default' => [['event_trigger' => ['batch' => 'day']], ['event_trigger' => []], false],
    'a batch from day to each' => [['event_trigger' => ['batch' => 'day']], ['event_trigger' => ['batch' => 'each']], true],
    'a batch from each to day' => [['event_trigger' => ['batch' => 'each']], ['event_trigger' => ['batch' => 'day']], false],
]);
