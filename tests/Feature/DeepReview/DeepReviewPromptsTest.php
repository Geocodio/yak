<?php

use App\DataTransferObjects\DeepReviewPlan;
use App\Enums\TaskMode;
use App\Models\Prompt;
use App\Models\YakTask;
use App\Prompts\PromptDefinitions;
use App\Prompts\PromptFixtures;
use App\Services\DeepReview\DeepReviewPrompts;
use App\Services\PromptResolver;
use App\YakPromptBuilder;

function deepPromptContext(): array
{
    return [
        'prNumber' => 7, 'prTitle' => 'Refund once', 'prBody' => 'Locks the refund payout.', 'prAuthor' => 'octocat',
        'baseBranch' => 'main', 'reviewBase' => 'abc123', 'headBranch' => 'refund-lock', 'diffSummary' => ' 2 files changed',
        'reviewScope' => 'full', 'changedFiles' => ['app/Billing/Refunds.php', 'tests/Feature/RefundsTest.php'],
        'repoAgentInstructions' => 'Use Pest for tests.', 'pathExcludes' => ['vendor/**'], 'linearTicket' => null, 'priorFindings' => [],
    ];
}

function deepPlan(): DeepReviewPlan
{
    return new DeepReviewPlan(
        true,
        [['code' => 'large_change', 'text' => 'the change is large']],
        true,
        [
            ['name' => 'logic', 'model' => 'fable', 'runs' => 2, 'file_orders' => [
                ['app/Billing/Refunds.php', 'tests/Feature/RefundsTest.php'],
                ['tests/Feature/RefundsTest.php', 'app/Billing/Refunds.php'],
            ]],
            ['name' => 'tests', 'model' => 'sonnet', 'runs' => 1, 'file_orders' => [['app/Billing/Refunds.php', 'tests/Feature/RefundsTest.php']]],
        ],
        [['name' => 'performance', 'model' => 'opus']],
    );
}

function deepFastFindings(): array
{
    return [
        ['number' => 1, 'file' => 'app/Billing/Refunds.php', 'line' => 88, 'severity' => 'must_fix', 'category' => 'Correctness', 'body' => 'Reads the balance before the lock.'],
        ['number' => 2, 'file' => 'app/Billing/Refunds.php', 'line' => 91, 'severity' => 'consider', 'category' => 'Tests', 'body' => 'nit: assert the payout row.'],
    ];
}

it('leaves the fast prompt unchanged when deep review is not available', function () {
    $task = YakTask::factory()->create(['mode' => TaskMode::Review]);

    $absent = YakPromptBuilder::taskPrompt($task, deepPromptContext());
    $off = YakPromptBuilder::taskPrompt($task, deepPromptContext() + ['deepReviewAvailable' => false]);

    expect($off)->toBe($absent)->and($absent)->not->toContain('## Deep review');
});

it('asks for the deep review section when it is available', function () {
    $rendered = app(PromptResolver::class)->render('tasks-review', array_merge(PromptFixtures::firstData('tasks-review'), ['deepReviewAvailable' => true]));

    expect($rendered)->toContain("## Deep review\nyes / no\nOne sentence.");
});

it('lists every required specialist with its run count and file orders in the lead prompt', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), deepFastFindings(), 'Summary.', 25, 300);

    expect($prompt)
        ->toContain('Required calls (3 in total)')
        ->toContain('`review-logic`, run 1 of 2')
        ->toContain('`review-logic`, run 2 of 2')
        ->toContain('`review-tests`, run 1 of 1.')
        ->not->toContain('`review-tests`, run 1 of 1. Read the changed files')
        ->toContain("    - tests/Feature/RefundsTest.php\n    - app/Billing/Refunds.php")
        ->toContain('`review-performance`: dispatch when the diff touches database queries')
        ->toContain('Dispatch an optional specialist only when its rule clearly applies to this change. When unsure, leave it out.')
        ->not->toContain('When you are unsure, dispatch it')
        ->toContain('Dispatch every required specialist in one message')
        ->toContain('the change is large');
});

it('numbers the fast findings in the lead prompt', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), deepFastFindings(), 'Summary.', 25, 300);

    expect($prompt)
        ->toContain('1. [must_fix] [Correctness] `app/Billing/Refunds.php:88`')
        ->toContain('2. [consider] [Tests] `app/Billing/Refunds.php:91`')
        ->toContain('Reads the balance before the lock.');
});

it('names the diff path, the reply rule and the schema keys in the lead prompt', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), [], 'Summary.', 25, 300);

    expect($prompt)
        ->toContain(DeepReviewPrompts::DIFF_PATH)
        ->toContain('Yak reads the result from your reply, never from a file')
        ->not->toContain('result.json')
        ->toContain('"raised_by"')
        ->toContain('"proof_command"')
        ->toContain('"outcome"')
        ->toContain('Refuted needs evidence')
        ->toContain('Unproven needs a question')
        ->toContain('union, not a vote')
        ->toContain('leave `git status --porcelain` empty')
        ->toContain('There are none.');
});

it('renders the lead prompt through a database override', function () {
    Prompt::updateOrCreate(['slug' => 'tasks-review-deep'], [
        'content' => 'Custom lead: {{ $diffPath }}', 'is_customized' => true,
    ]);

    expect(DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), [], 'Summary.', 25, 300))
        ->toBe('Custom lead: ' . DeepReviewPrompts::DIFF_PATH);
});

it('returns read-only agent definitions with the configured models', function () {
    $agents = DeepReviewPrompts::agents(deepPlan(), deepPromptContext(), deepFastFindings());

    expect(array_keys($agents))->toBe(['review-logic', 'review-tests', 'review-performance'])
        ->and($agents['review-logic']['model'])->toBe('fable')
        ->and($agents['review-tests']['model'])->toBe('sonnet')
        ->and($agents['review-logic']['tools'])->toBe(['Read', 'Grep', 'Glob'])
        ->and($agents['review-logic']['maxTurns'])->toBe(config('yak.pr_review.deep.specialist_max_turns'))
        ->and($agents['review-logic']['description'])->not->toBeEmpty()
        ->and($agents['review-logic']['prompt'])
        ->toContain('Use Pest for tests.')
        ->toContain('["vendor\/**"]')
        ->toContain(DeepReviewPrompts::DIFF_PATH)
        ->toContain('NO CANDIDATES');
});

it('tells each specialist its step cap', function () {
    config()->set('yak.pr_review.deep.specialist_max_turns', 77);

    expect(DeepReviewPrompts::agents(deepPlan(), deepPromptContext(), [])['review-logic']['prompt'])
        ->toContain('You have at most 77 steps. Aim to report within about 46 steps.')
        ->toContain('read it in parts with the Read tool\'s offset and limit')
        ->toContain('use Grep on it to find a file\'s section');
});

it('does not claim another specialist covers what a specialist leaves out', function () {
    foreach (glob(resource_path('views/prompts/review-deep/*/*.blade.php')) as $file) {
        expect(file_get_contents($file))->not->toMatch('/another specialist|other specialists|Other specialists/i', $file);
    }
});

it('puts the whole pull request brief into each specialist definition', function () {
    $prompt = DeepReviewPrompts::agents(deepPlan(), deepPromptContext(), deepFastFindings())['review-logic']['prompt'];

    expect($prompt)
        ->toContain('**Title:** Refund once')
        ->toContain('Locks the refund payout.')
        ->toContain('`' . DeepReviewPrompts::DIFF_PATH . '`')
        ->toContain("- app/Billing/Refunds.php\n- tests/Feature/RefundsTest.php")
        ->toContain('1. [must_fix] [Correctness] `app/Billing/Refunds.php:88`')
        ->toContain('Reads the balance before the lock.')
        ->toContain('["vendor\/**"]')
        ->toContain('Use Pest for tests.')
        ->toContain('`OUT OF LANE`')
        ->not->toContain('Other specialists are looking at it');
});

it('tells the specialist there are no fast findings when there are none', function () {
    expect(DeepReviewPrompts::agents(deepPlan(), deepPromptContext(), [])['review-logic']['prompt'])->toContain("(already posted, do not repeat them):**\nThere are none.");
});

it('does not tell the lead to pass the brief in each call', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), deepFastFindings(), 'Summary.', 25, 300);

    expect($prompt)
        ->toContain('Do not retype any of it.')
        ->toContain('The prompt of each call is only:')
        ->toContain('Agent(subagent_type: "review-logic", prompt: "Run 3 of 3.')
        ->not->toContain('The prompt you pass in each call carries the pull request itself')
        ->not->toContain('The PR title and the PR description, as written above')
        ->not->toContain('Pass the same text in every call');
});

it('tells the lead its time and step limits', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), [], 'Summary.', 41, 275);

    expect($prompt)
        ->toContain('about 41 minutes and 275 steps of your own')
        ->toContain('do not count against yours')
        ->toContain('two thirds')
        ->toContain('`unproven` with a question');
});

it('tells the lead to write the progress markers and keeps the final reply unchanged', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), [], 'Summary.', 25, 300);

    expect($prompt)
        ->toContain('[[yak:candidates 7]]')
        ->toContain('[[yak:candidate 1 | should_fix | app/Billing/RefundService.php:58 | A webhook retry refunds the order twice.]]')
        ->toContain('[[yak:proving 1]]')
        ->toContain('[[yak:proved 1 reproduced]]')
        ->toContain('Never send a message that holds only markers: a message without a tool call ends your run.')
        ->toContain('Write no `proved` marker for the last candidate, and no marker of any kind in or around the final reply.')
        ->toContain('If there are no candidates at all, write no markers.')
        ->toContain('At most 60 candidates are shown, and a file path in a marker must not contain `|`.')
        ->not->toContain('or before the final reply')
        ->toContain('never go into it')
        ->toContain('one fenced JSON block and nothing else');
});

it('gives one rule for a candidate that is unsettled when the limits run out', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), [], 'Summary.', 25, 300);

    expect($prompt)
        ->toContain('give every `must_fix` or `should_fix` candidate you have not settled the outcome `unproven` with a question that says what was not checked, leave out every `consider` candidate you have not settled')
        ->toContain('The one exception to these rules is the limit rule under "Your limits"')
        ->toContain('an unsettled `consider` candidate is left out')
        ->toContain('or when the limit rule under "Your limits" or the question rules in step 3 say to leave it out or merge it');
});

it('words the result as the final reply and the proof script as at most 80 lines', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), [], 'Summary.', 25, 300);

    expect($prompt)
        ->toContain('prove, reply.')
        ->not->toContain('prove, write')
        ->not->toContain('into the file')
        ->not->toContain('full content')
        ->toContain('at most 80 lines')
        ->toContain('`reproduced` needs both the command and its output')
        ->toContain('`traced` needs that text in `evidence`');
});

it('renders every specialist view with the shared rules', function (string $name) {
    $plan = new DeepReviewPlan(true, [], false, [['name' => $name, 'model' => 'sonnet', 'runs' => 1, 'file_orders' => [[]]]], []);

    $prompt = DeepReviewPrompts::agents($plan, deepPromptContext(), deepFastFindings())["review-{$name}"]['prompt'];

    expect($prompt)->toContain('## Rules every specialist follows')->toContain('## What you return')->toContain('You are the');
})->with(['logic', 'security', 'performance', 'deployment', 'data', 'compatibility', 'tests', 'conventions']);

it('registers tasks-review-deep and previews it', function () {
    expect(PromptDefinitions::has('tasks-review-deep'))->toBeTrue()
        ->and(PromptDefinitions::for('tasks-review-deep')['view'])->toBe('prompts.tasks.review-deep');

    $rendered = app(PromptResolver::class)->render('tasks-review-deep', PromptFixtures::firstData('tasks-review-deep'));

    expect($rendered)->toContain('`review-logic`, run 2 of 2')->toContain('Refund a charge once');
});

it('has no em dash in any deep review view', function () {
    $files = array_merge(
        [resource_path('views/prompts/tasks/review-deep.blade.php'), resource_path('views/prompts/review-deep/partials/specialist-rules.blade.php')],
        glob(resource_path('views/prompts/review-deep/specialists/*.blade.php')),
    );

    expect($files)->toHaveCount(10);

    foreach ($files as $file) {
        expect(file_get_contents($file))->not->toContain('—', $file);
    }
});

it('renders the diff summary and file names without html escaping', function () {
    $context = ['diffSummary' => ' logo.png | Bin 190533 -> 176275 bytes', 'changedFiles' => ['a&b.php', "it's.php"]] + deepPromptContext();

    $lead = DeepReviewPrompts::leadPrompt(deepPlan(), $context, [], 'Summary.', 25, 300);
    $fast = YakPromptBuilder::taskPrompt(YakTask::factory()->create(['mode' => TaskMode::Review]), $context);

    expect($lead)->toContain('Bin 190533 -> 176275 bytes')->toContain('- a&b.php')->toContain("- it's.php")->not->toContain('&gt;')
        ->and($fast)->toContain('Bin 190533 -> 176275 bytes')->toContain('- a&b.php')->not->toContain('&gt;');
});

it('tells the lead to name first-review findings without a hash', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), deepFastFindings(), 'Summary.', 25, 300);

    expect($prompt)->toContain('"first-review finding 1", never with a `#`')->not->toMatch('/(?<![A-Za-z0-9`])#\d/');
});

it('has a specialist step cap of 50', function () {
    expect(config('yak.pr_review.deep.specialist_max_turns'))->toBe(100);
});

it('names the reasons for the deep review as clauses in the lead prompt', function () {
    $plan = new DeepReviewPlan(true, [['code' => 'a', 'text' => 'the change is large (500 lines)'], ['code' => 'b', 'text' => 'the change touches "Billing"']], false, [], []);

    expect(DeepReviewPrompts::leadPrompt($plan, deepPromptContext(), [], 'Summary.', 25, 300))
        ->toContain('**Why the deep pass runs:** the change is large (500 lines) and the change touches "Billing"');
});

it('defines the outcomes strictly in the lead prompt', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), [], 'Summary.', 25, 300);

    expect($prompt)
        ->toContain('`reproduced`: the command that was run shows the failure scenario itself (the stated input or state, and the wrong result) in this codebase.')
        ->toContain('`traced`: every step of the failure scenario is in this repository, the code path was followed and cited, and it may include a run that shows only part of the mechanism; say in the evidence what was and was not run.')
        ->toContain('the failure depends on a fact outside this repository')
        ->toContain('"Does X happen? If yes, Y breaks."')
        ->toContain('Never use a question to skip a run or a trace you could do.')
        ->toContain('How often something happens is not an outside fact.')
        ->toContain('A question is only for a fact that decides whether the failure can happen at all.')
        ->toContain('A candidate that would be `consider` is never worth a question:')
        ->toContain('Ask once per outside fact.')
        ->toContain('It holds no fix proposal.')
        ->toContain('use `traced` when every step of the failure is in the repository')
        ->toContain('Never call a finding `reproduced` because some command ran.');
});

it('asks each specialist to name the outside fact a candidate depends on', function () {
    $agents = DeepReviewPrompts::agents(deepPlan(), deepPromptContext(), []);

    expect($agents['review-logic']['prompt'])
        ->toContain('outside fact: The fact outside the repository this depends on, or none.');
});

it('reports only what should change before merge, and leaves nits to the conventions specialist', function () {
    $agents = DeepReviewPrompts::agents(
        new DeepReviewPlan(true, [], false, [
            ['name' => 'logic', 'model' => 'fable', 'runs' => 1, 'file_orders' => [[]]],
            ['name' => 'conventions', 'model' => 'sonnet', 'runs' => 1, 'file_orders' => [[]]],
        ], []),
        deepPromptContext(),
        [],
    );

    expect($agents['review-logic']['prompt'])
        ->toContain('Report only what should change before merge; leave nits to the conventions specialist.')
        ->toContain('Do not report `consider` candidates.')
        ->not->toContain('or `consider` (a nit')
        ->and($agents['review-conventions']['prompt'])
        ->toContain('Report at most 3 candidates, the most useful ones.')
        ->toContain('`consider` (a nit with a nameable benefit');
    expect(DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), [], 'Summary.', 25, 300))
        ->toContain('Report at most 3 `consider` candidates in total, the most useful ones.');
});

it('calibrates severity in the lead prompt with the fast prompt definitions', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), [], 'Summary.', 25, 300);

    expect($prompt)
        ->toContain("- **must_fix**: blocks merge: real bug, failing test, security issue, data loss risk, migration that isn't safe on a live table.")
        ->toContain('- **should_fix**: should change before merge but a human may reasonably overrule: a correctness risk with a narrow trigger, a missing test for the failure path, ticket drift, a compatibility break with a known consumer.')
        ->toContain('- **consider**: a nit with a concrete, nameable benefit. NOT a place for style preferences or "while you\'re here" suggestions. If you can\'t name the benefit in one short sentence, don\'t post it.')
        ->toContain('A missing test for a failure path the change introduces is `should_fix`; other missing tests are `consider`.');
});

it('gives each run its part of a very large change and asks again for what nobody read', function () {
    $plan = new DeepReviewPlan(true, [], false, [
        ['name' => 'logic', 'model' => 'fable', 'runs' => 3, 'is_split' => true, 'file_orders' => [['app/A.php'], ['app/B.php'], []]],
    ], []);
    $prompt = DeepReviewPrompts::leadPrompt($plan, deepPromptContext(), [], 'Summary.', 25, 300);

    expect($prompt)
        ->toContain("`review-logic`, run 1 of 3. Your part of this change is these files. Read the diff of every one of them in full:\n    - app/A.php\n- `review-logic`, run 2 of 3.")
        ->toContain('`review-logic`, run 3 of 3. The other runs each read one part of this change. Follow what the parts pass to each other')
        ->toContain('Every file has to be read')
        ->toContain('dispatch that specialist once more')
        ->and(DeepReviewPrompts::agents($plan, deepPromptContext(), [])['review-logic']['prompt'])->toContain('`NOT READ:`');
});

it('keeps a review of new commits to those commits, with the rest as context', function () {
    $context = [...deepPromptContext(), 'reviewScope' => 'incremental', 'otherFiles' => ['app/Billing/Ledger.php'],
        'priorFindings' => [['comment_id' => 1, 'file' => 'app/Billing/Refunds.php', 'line' => 12, 'severity' => 'should_fix', 'category' => 'Tests', 'body' => 'The lock has no test.', 'file_changed_in_this_push' => true]]];
    $lead = DeepReviewPrompts::leadPrompt(deepPlan(), $context, [], 'Summary.', 25, 300);
    $specialist = DeepReviewPrompts::agents(deepPlan(), $context, [])['review-logic']['prompt'];

    expect($lead)->toContain('do not review it again')->toContain('- app/Billing/Ledger.php')->toContain('do not raise them again')->toContain('The lock has no test.')
        ->and($specialist)->toContain('Only the new commits are in scope')->toContain('The lock has no test.')
        ->and(DeepReviewPrompts::agents(deepPlan(), deepPromptContext(), [])['review-logic']['prompt'])->not->toContain('Only the new commits are in scope');
});
