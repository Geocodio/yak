<?php

use App\Models\AutomationVersion;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\Guardrails;

/**
 * @return array{prompt: list<array{type: string, text: string}>, changes: list<string>}
 */
function versionsAreaDiff(array $from, array $to): array
{
    $version = function (array $card): AutomationVersion {
        $version = new AutomationVersion;
        $version->setRawAttributes(['card' => json_encode($card)]);

        return $version;
    };

    return (new AutomationVersions(new Guardrails))->diff($version($from), $version($to));
}

it('diffs the prompt by line', function (string $from, string $to, array $lines): void {
    expect(versionsAreaDiff(['prompt' => $from], ['prompt' => $to]))->toBe(['prompt' => $lines, 'changes' => []]);
})->with([
    'one line changed' => ["Line one\nLine two", "Line one\nLine three", [['type' => 'same', 'text' => 'Line one'], ['type' => 'add', 'text' => 'Line three'], ['type' => 'remove', 'text' => 'Line two']]],
    'a line kept at the end' => ["old\nkept", "kept\nnew", [['type' => 'remove', 'text' => 'old'], ['type' => 'same', 'text' => 'kept'], ['type' => 'add', 'text' => 'new']]],
    'from nothing' => ['', 'a', [['type' => 'add', 'text' => 'a']]],
    'to nothing' => ['a', '', [['type' => 'remove', 'text' => 'a']]],
]);

it('says each changed setting in words', function (array $from, array $to, array $changes): void {
    expect(versionsAreaDiff($from, $to)['changes'])->toBe($changes);
})->with([
    'a number' => [['daily_limit' => 4], ['daily_limit' => 6], ['Daily limit: 4 to 6']],
    'a value that was empty' => [['model' => null], ['model' => 'opus'], ['Model: nothing to opus']],
    'a switch' => [['is_private' => true], ['is_private' => false], ['Is private: yes to no']],
    'steps added and removed' => [['steps' => [['step' => 'ci_timing']]], ['steps' => [['step' => 'flaky_tests']]], ['Steps added: flaky_tests', 'Steps removed: ci_timing']],
    'step settings' => [['steps' => [['step' => 'ci_timing']]], ['steps' => [['step' => 'ci_timing', 'settings' => ['limit' => 2]]]], ['Step settings changed']],
    'steps reordered' => [['steps' => [['step' => 'a'], ['step' => 'b']]], ['steps' => [['step' => 'b'], ['step' => 'a']]], ['Steps reordered']],
    'repositories where there were none' => [['repositories' => null], ['repositories' => ['a/one']], ['Repositories added: a/one']],
    'repositories' => [['repositories' => ['a/one']], ['repositories' => ['a/two']], ['Repositories added: a/two', 'Repositories removed: a/one']],
    'an outcome' => [['outcomes' => null], ['outcomes' => ['threads' => 'draft']], ['Threads outcome: team default to draft']],
    'a limit back to the team default' => [['guardrails' => ['runs_per_day' => 6]], ['guardrails' => null], ['Runs per day: 6 to team default']],
    'no change' => [['name' => 'A', 'guardrails' => ['runs_per_day' => 6]], ['name' => 'A', 'guardrails' => ['runs_per_day' => 6]], []],
]);
