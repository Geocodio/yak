<?php

use App\Models\User;
use App\Services\Automations\AutomationInventory;
use App\Services\Automations\AutomationProposal;
use App\Services\Automations\Guardrails;

/** A proposal checker for a person who may use two repositories and one write tool. */
function runsAreaProposals(bool $isAdmin = false): AutomationProposal
{
    $inventory = Mockery::mock(AutomationInventory::class);
    $inventory->shouldReceive('for')->andReturn(['repositories' => [['slug' => 'acme/api'], ['slug' => 'acme/app']], 'is_admin' => $isAdmin]);
    $inventory->shouldReceive('writeToolNames')->andReturn(['tracker.create_issue']);
    $guardrails = Mockery::mock(Guardrails::class)->makePartial();
    $guardrails->shouldReceive('ceilings')->andReturn(Guardrails::CEILINGS);

    return new AutomationProposal($inventory, $guardrails);
}

it('refuses with a sentence what the agent may not propose', function (array $input, string $sentence): void {
    expect(runsAreaProposals()->validate(new User, $input))->toBeString()->toContain($sentence);
})->with([
    'no mode' => [['repos' => ['slugs' => ['acme/app']]], 'repos needs a mode of one, list or all.'],
    'unknown repository' => [['repos' => ['mode' => 'one', 'slugs' => ['acme/nope']]], 'acme/nope is not an active repository you may use. The ones you may name are: acme/api, acme/app.'],
    'no repository' => [['repos' => ['mode' => 'list', 'slugs' => []]], 'Name at least one repository.'],
    'two for a mode of one' => [['repos' => ['mode' => 'one', 'slugs' => ['acme/app', 'acme/api']]], 'A mode of one names one repository. Use list for several.'],
    'all for a person who is no admin' => [['repos' => ['mode' => 'all']], 'Only an admin may propose every repository.'],
    'step without a name' => [['steps' => [['step' => ' ']]], 'Every step needs a name of up to 60 characters.'],
    'step with a long name' => [['steps' => [['step' => str_repeat('a', 61)]]], 'Every step needs a name of up to 60 characters.'],
    'script step' => [['steps' => [['step' => 'script', 'settings' => ['script' => 'exit 0']]]], 'A script step is written by a person on the board.'],
    'unknown level' => [['outcomes' => [['level' => 'everywhere', 'kind' => 'threads', 'mode' => 'draft']]], 'Every outcome needs a level of always, inside_yak, team_tools, outside'],
    'unknown outcome mode' => [['outcomes' => [['level' => 'always', 'kind' => 'threads', 'mode' => 'now']]], 'a mode of by_itself, draft or never.'],
    'unknown write tool' => [['write_tools_wanted' => [['name' => 'tracker.delete_all', 'reason' => 'x']]], 'They are: tracker.create_issue.'],
    'write tool without a reason' => [['write_tools_wanted' => [['name' => 'tracker.create_issue', 'reason' => ' ']]], 'Say in a reason why tracker.create_issue is needed.'],
    'unknown start mode' => [['guardrails' => ['start_mode' => 'soon']], 'start_mode is by_itself, draft or never.'],
    'memory over the limit' => [['repo' => 'acme/app', 'memory' => ['text' => str_repeat('é', 8001)]], 'The starting memory is 8001 characters. The limit is 8000.'],
    'memory without a repository' => [['memory' => ['text' => 'Facts.']], 'Memory is kept for each repository.'],
]);

it('keeps only what it can show, cut to its limits', function (): void {
    $checked = runsAreaProposals()->validate(new User, [
        'repo' => 'acme/app',
        'trigger_reason' => '  ' . str_repeat('é', 301),
        'schedule_reason' => '   ',
        'steps' => array_fill(0, 13, ['step' => 'ci_timing']),
        'memory' => ['text' => str_repeat('é', 8000), 'reason' => 'Measured.'],
        'evidence' => [['ref' => ''], ['ref' => ' ' . str_repeat('r', 301), 'line' => str_repeat('l', 301)], ...array_fill(0, 20, ['ref' => 'a'])],
        'guardrails' => ['runs_per_day' => 99, 'threads_per_run' => 1, 'start_mode' => 'draft', 'nonsense' => 3],
    ]);
    $proposal = $checked['proposal'];

    expect($proposal['trigger'])->toBe(['value' => null, 'reason' => str_repeat('é', 300)])
        ->and($proposal['schedule']['reason'])->toBeNull()
        ->and($proposal['steps']['value'])->toHaveCount(12)
        ->and($proposal['steps']['value'][0])->toBe(['step' => 'ci_timing', 'settings' => [], 'reason' => null])
        ->and(mb_strlen($proposal['memory']['value']))->toBe(8000)
        ->and($proposal['evidence']['value'])->toHaveCount(19)
        ->and($proposal['evidence']['value'][0])->toBe(['ref' => str_repeat('r', 300), 'line' => str_repeat('l', 300)])
        ->and($proposal['guardrails']['value'])->toBe(['runs_per_day' => 48, 'threads_per_run' => 1, 'start_mode' => 'draft'])
        ->and($checked['notes'])->toBe(['runs_per_day was cut from 99 to 48, the limit of the team.']);
});

it('drops an empty memory and lets an admin propose every repository', function (): void {
    expect(runsAreaProposals()->validate(new User, ['memory' => ['text' => '  ']])['proposal'])->toBe([])
        ->and(runsAreaProposals(isAdmin: true)->validate(new User, ['repos' => ['mode' => 'all'], 'memory' => ['text' => 'Facts.']])['proposal']['repos']['value'])->toBe(['mode' => 'all', 'slugs' => []]);
});

it('writes the reasons as a note and turns a stored proposal back into the same input', function (): void {
    $proposals = runsAreaProposals();
    $stored = $proposals->validate(new User, [
        'trigger_reason' => 'Weekly is enough.',
        'repos' => ['mode' => 'list', 'slugs' => ['acme/app', 'acme/api'], 'reason' => 'Both.'],
        'steps' => [['step' => 'ci_timing', 'settings' => ['runs' => 30], 'reason' => 'Code.']],
        'write_tools_wanted' => [['name' => 'tracker.create_issue', 'reason' => 'To file it.']],
        'guardrails' => ['runs_per_day' => 2, 'reason' => 'Careful.'],
        'memory' => ['text' => 'Known.', 'reason' => 'Measured.'],
        'evidence' => [['ref' => 'ci.yml', 'line' => 'pest']],
    ])['proposal'];

    expect($proposals->note($stored))->toBe(implode("\n", [
        'Trigger: Weekly is enough.',
        'Repos: Both.',
        'Steps ci_timing: Code.',
        'Write tools wanted tracker.create_issue: To file it.',
        'Guardrails: Careful.',
        'Memory: Measured.',
    ]))
        ->and($proposals->validate(new User, $proposals->inputFrom($stored))['proposal'])->toBe($stored)
        ->and($proposals->inputFrom([], 'acme/app'))->toBe(['repo' => 'acme/app'])
        ->and($proposals->note([]))->toBeNull()
        ->and(mb_strlen((string) $proposals->note(array_fill_keys(range('a', 'o'), ['value' => null, 'reason' => str_repeat('é', 300)]))))->toBe(4000);
});
