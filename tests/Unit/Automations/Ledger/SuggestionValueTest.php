<?php

use App\Services\Automations\AutomationSuggestions;

/**
 * @return array{value: mixed, refusal: string|null}
 */
function ledgerAreaNormalize(string $setting, mixed $value): array
{
    return (new ReflectionClass(AutomationSuggestions::class))->newInstanceWithoutConstructor()->normalize($setting, $value);
}

it('keeps a value that the card can hold', function (string $setting, mixed $value, mixed $kept): void {
    expect(ledgerAreaNormalize($setting, $value))->toBe(['value' => $kept, 'refusal' => null]);
})->with([
    'the lowest number' => ['threads_per_run', 1, 1],
    'the most Yak allows' => ['runs_per_day', 48, 48],
    'a number without a ceiling' => ['attention_days', 500, 500],
    'a batch' => ['event_batch', 'hour', 'hour'],
    'a start mode' => ['start_mode', 'never', 'never'],
    'a schedule with the days the agent named' => ['schedule', ['every' => 'week', 'at' => '07:30', 'days_of_week' => [2, 4]], ['every' => 'week', 'at' => '07:30', 'daysOfWeek' => [2, 4]]],
    'a monthly schedule' => ['schedule', ['every' => 'month', 'at' => '07:30', 'day_of_month' => 12], ['every' => 'month', 'at' => '07:30', 'dayOfMonth' => 12]],
    'an event trigger' => ['event_trigger', ['kinds' => ['pull_request.merged'], 'batch' => 'each'], ['kinds' => ['pull_request.merged'], 'batch' => 'each']],
]);

it('refuses a value that the card cannot hold', function (string $setting, mixed $value, string $sentence): void {
    $result = ledgerAreaNormalize($setting, $value);

    expect($result['value'])->toBeNull()->and($result['refusal'])->toContain($sentence);
})->with([
    'zero' => ['runs_per_day', 0, 'whole number of 1 or more'],
    'a text for a number' => ['runs_per_day', '6', 'whole number'],
    'one above the ceiling' => ['runs_per_day', 49, 'cannot go above 48'],
    'an unknown batch' => ['event_batch', 'week', 'event_batch is one of: each, hour, day.'],
    'an unknown start mode' => ['start_mode', 'always', 'start_mode is one of'],
    'no repositories' => ['repositories', [], 'at least one'],
    'too many repositories' => ['repositories', array_fill(0, 51, 'acme/widgets'), 'at least one'],
    'an empty repository name' => ['repositories', [''], 'at least one'],
    'a write without a connection' => ['allowed_writes', ['save_issue'], 'connection.tool'],
    'a schedule without a known pace' => ['schedule', ['every' => 'year'], 'schedule is an object'],
    'no event kinds' => ['event_trigger', ['kinds' => []], 'list of event kinds'],
    'an unknown event kind' => ['event_trigger', ['kinds' => ['nope']], 'list of event kinds'],
    'an unknown event batch' => ['event_trigger', ['kinds' => ['pull_request.merged'], 'batch' => 'week'], 'batch of an event trigger'],
    'a setting nobody may suggest' => ['prompt', 'x', 'not a setting you may suggest'],
]);
