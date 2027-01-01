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

function reviewsG2Context(array $with = []): array
{
    return $with + [
        'prNumber' => 7, 'prTitle' => 'Refund once', 'prBody' => 'Locks the refund payout.', 'prAuthor' => 'octocat',
        'baseBranch' => 'main', 'reviewBase' => 'abc123', 'headBranch' => 'refund-lock', 'diffSummary' => ' 2 files changed',
        'reviewScope' => 'full', 'changedFiles' => ['app/Billing/Refunds.php', 'tests/Feature/RefundsTest.php'],
        'repoAgentInstructions' => 'Use Pest for tests.', 'pathExcludes' => ['vendor/**'], 'linearTicket' => null, 'priorFindings' => [],
    ];
}

function reviewsG2PromptPlan(): DeepReviewPlan
{
    $files = ['app/Billing/Refunds.php', 'tests/Feature/RefundsTest.php'];

    return new DeepReviewPlan(true, [['code' => 'large_change', 'text' => 'the change is large']], true, [
        ['name' => 'logic', 'model' => 'fable', 'runs' => 2, 'file_orders' => [$files, array_reverse($files)]],
        ['name' => 'tests', 'model' => 'sonnet', 'runs' => 1, 'file_orders' => [$files]],
    ], [['name' => 'performance', 'model' => 'opus']]);
}

function reviewsG2Fast(): array
{
    return [
        ['number' => 1, 'file' => 'app/Billing/Refunds.php', 'line' => 88, 'severity' => 'must_fix', 'category' => 'Correctness', 'body' => 'Reads the balance before the lock.'],
        ['number' => 2, 'file' => 'app/Billing/Refunds.php', 'line' => 91, 'severity' => 'consider', 'category' => 'Tests', 'body' => 'nit: assert the payout row.'],
    ];
}

function reviewsG2LeadPrompt(?DeepReviewPlan $plan = null, ?array $context = null, ?array $fast = null): string
{
    return DeepReviewPrompts::leadPrompt($plan ?? reviewsG2PromptPlan(), $context ?? reviewsG2Context(), $fast ?? reviewsG2Fast(), 'Summary.', 41, 275);
}

it('offers the deep review section to the first check only when deep review is available', function () {
    $task = YakTask::factory()->create(['mode' => TaskMode::Review]);
    $absent = YakPromptBuilder::taskPrompt($task, reviewsG2Context());

    expect(YakPromptBuilder::taskPrompt($task, reviewsG2Context() + ['deepReviewAvailable' => false]))->toBe($absent)
        ->and($absent)->not->toContain('## Deep review')
        ->and(app(PromptResolver::class)->render('tasks-review', array_merge(PromptFixtures::firstData('tasks-review'), ['deepReviewAvailable' => true])))
        ->toContain("## Deep review\nyes / no\nOne sentence.");
});

it('tells the lead which calls to make, what to read and within which limits', function () {
    $prompt = reviewsG2LeadPrompt();

    foreach ([
        'Required calls (3 in total)', '`review-logic`, run 1 of 2', '`review-logic`, run 2 of 2', '`review-tests`, run 1 of 1.',
        "    - tests/Feature/RefundsTest.php\n    - app/Billing/Refunds.php",
        '`review-performance`: dispatch when the diff touches database queries',
        'Dispatch an optional specialist only when its rule clearly applies to this change. When unsure, leave it out.',
        'Dispatch every required specialist in one message', '**Why the deep pass runs:** the change is large',
        '1. [must_fix] [Correctness] `app/Billing/Refunds.php:88`', '2. [consider] [Tests] `app/Billing/Refunds.php:91`', 'Reads the balance before the lock.',
        DeepReviewPrompts::DIFF_PATH, 'Yak reads the result from your reply, never from a file', 'Do not retype any of it.', 'The prompt of each call is only:',
        'Agent(subagent_type: "review-logic", prompt: "Run 3 of 3.',
        'about 41 minutes and 275 steps of your own', 'do not count against yours', 'two thirds', '`unproven` with a question',
        '"first-check finding 1", never with a `#`', 'leave `git status --porcelain` empty', 'prove, reply.',
        'one fenced JSON block and nothing else', 'never go into it',
    ] as $text) {
        expect($prompt)->toContain($text);
    }

    foreach ([
        '`review-tests`, run 1 of 1. Read the changed files', 'When you are unsure, dispatch it', 'result.json', 'or before the final reply',
        'prove, write', 'into the file', 'full content', 'The prompt you pass in each call carries the pull request itself',
        'The PR title and the PR description, as written above', 'Pass the same text in every call',
    ] as $text) {
        expect($prompt)->not->toContain($text);
    }

    expect($prompt)->not->toMatch('/(?<![A-Za-z0-9`])#\d/')
        ->and(reviewsG2LeadPrompt(fast: []))->toContain('There are none.');
});

it('tells the lead how to judge, mark progress and write the result', function () {
    $prompt = reviewsG2LeadPrompt();

    foreach ([
        '"raised_by"', '"proof_command"', '"outcome"', 'Refuted needs evidence', 'Unproven needs a question', 'union, not a vote',
        '[[yak:candidates 7]]', '[[yak:candidate 1 | should_fix | app/Billing/RefundService.php:58 | A webhook retry refunds the order twice.]]',
        '[[yak:proving 1]]', '[[yak:proved 1 reproduced]]',
        'Never send a message that holds only markers: a message without a tool call ends your run.',
        'Write no `proved` marker for the last candidate, and no marker of any kind in or around the final reply.',
        'If there are no candidates at all, write no markers.', 'At most 60 candidates are shown, and a file path in a marker must not contain `|`.',
        'give every `must_fix` or `should_fix` candidate you have not settled the outcome `unproven` with a question that says what was not checked, leave out every `consider` candidate you have not settled',
        'The one exception to these rules is the limit rule under "Your limits"', 'an unsettled `consider` candidate is left out',
        'or when the limit rule under "Your limits" or the question rules in step 3 say to leave it out or merge it',
        'at most 80 lines', '`reproduced` needs both the command and its output', '`traced` needs that text in `evidence`',
        '`reproduced`: the command that was run shows the failure scenario itself (the stated input or state, and the wrong result) in this codebase.',
        '`traced`: every step of the failure scenario is in this repository, the code path was followed and cited, and it may include a run that shows only part of the mechanism; say in the evidence what was and was not run.',
        'the failure depends on a fact outside this repository', '"Does X happen? If yes, Y breaks."', 'Never use a question to skip a run or a trace you could do.',
        'How often something happens is not an outside fact.', 'A question is only for a fact that decides whether the failure can happen at all.',
        'A candidate that would be `consider` is never worth a question:', 'Ask once per outside fact.', 'It holds no fix proposal.',
        'use `traced` when every step of the failure is in the repository', 'Never call a finding `reproduced` because some command ran.',
        "- **must_fix**: blocks merge: real bug, failing test, security issue, data loss risk, migration that isn't safe on a live table.",
        '- **should_fix**: should change before merge but a human may reasonably overrule: a correctness risk with a narrow trigger, a missing test for the failure path, ticket drift, a compatibility break with a known consumer.',
        '- **consider**: a nit with a concrete, nameable benefit. NOT a place for style preferences or "while you\'re here" suggestions. If you can\'t name the benefit in one short sentence, don\'t post it.',
        'A missing test for a failure path the change introduces is `should_fix`; other missing tests are `consider`.',
        'Report at most 3 `consider` candidates in total, the most useful ones.',
    ] as $text) {
        expect($prompt)->toContain($text);
    }

    $two = new DeepReviewPlan(true, [['code' => 'a', 'text' => 'the change is large (500 lines)'], ['code' => 'b', 'text' => 'the change touches "Billing"']], false, [], []);

    expect(reviewsG2LeadPrompt($two))->toContain('**Why the deep pass runs:** the change is large (500 lines) and the change touches "Billing"');
});

it('renders the lead prompt through a database override, and previews it as tasks-review-deep', function () {
    expect(PromptDefinitions::has('tasks-review-deep'))->toBeTrue()
        ->and(PromptDefinitions::for('tasks-review-deep')['view'])->toBe('prompts.tasks.review-deep')
        ->and(app(PromptResolver::class)->render('tasks-review-deep', PromptFixtures::firstData('tasks-review-deep')))
        ->toContain('`review-logic`, run 2 of 2')->toContain('Refund a charge once');

    Prompt::updateOrCreate(['slug' => 'tasks-review-deep'], ['content' => 'Custom lead: {{ $diffPath }}', 'is_customized' => true]);

    expect(reviewsG2LeadPrompt())->toBe('Custom lead: ' . DeepReviewPrompts::DIFF_PATH);
});

it('defines each specialist read-only, with its model, step cap and the whole pull request brief', function () {
    $agents = DeepReviewPrompts::agents(reviewsG2PromptPlan(), reviewsG2Context(), reviewsG2Fast());

    expect(config('yak.pr_review.deep.specialist_max_turns'))->toBe(100)
        ->and(array_keys($agents))->toBe(['review-logic', 'review-tests', 'review-performance'])
        ->and(array_column($agents, 'model'))->toBe(['fable', 'sonnet', 'opus'])
        ->and($agents['review-logic'])->toMatchArray(['tools' => ['Read', 'Grep', 'Glob'], 'maxTurns' => 100])
        ->and($agents['review-logic']['description'])->toStartWith('Hunts for wrong results')
        ->and($agents['review-logic']['prompt'])
        ->toContain('**Title:** Refund once')->toContain('Locks the refund payout.')->toContain('`' . DeepReviewPrompts::DIFF_PATH . '`')
        ->toContain("- app/Billing/Refunds.php\n- tests/Feature/RefundsTest.php")
        ->toContain('1. [must_fix] [Correctness] `app/Billing/Refunds.php:88`')->toContain('Reads the balance before the lock.')
        ->toContain('["vendor\/**"]')->toContain('Use Pest for tests.')->toContain('NO CANDIDATES')->toContain('`OUT OF LANE`')
        ->toContain('outside fact: The fact outside the repository this depends on, or none.')
        ->toContain('Report only what should change before merge; leave nits to the conventions specialist.')
        ->toContain('Do not report `consider` candidates.')->not->toContain('or `consider` (a nit')
        ->not->toContain('Other specialists are looking at it')->not->toContain('Only the new commits are in scope');

    config()->set('yak.pr_review.deep.specialist_max_turns', 77);

    expect(DeepReviewPrompts::agents(reviewsG2PromptPlan(), reviewsG2Context(), [])['review-logic']['prompt'])
        ->toContain('You have at most 77 steps. Aim to report within about 46 steps.')
        ->toContain('read it in parts with the Read tool\'s offset and limit')->toContain('use Grep on it to find a file\'s section')
        ->toContain("(already posted, do not repeat them):**\nThere are none.");
});

it('renders every specialist view with the shared rules, and leaves nits to conventions', function () {
    $names = ['logic', 'security', 'performance', 'deployment', 'data', 'compatibility', 'tests', 'conventions'];
    $plan = new DeepReviewPlan(true, [], false, array_map(fn (string $name): array => ['name' => $name, 'model' => 'sonnet', 'runs' => 1, 'file_orders' => [[]]], $names), []);
    $agents = DeepReviewPrompts::agents($plan, reviewsG2Context(), reviewsG2Fast());

    foreach ($names as $name) {
        expect($agents["review-{$name}"]['prompt'])->toContain('## Rules every specialist follows')->toContain('## What you return')->toContain('You are the');
    }

    expect($agents['review-conventions']['prompt'])
        ->toContain('Report at most 3 candidates, the most useful ones.')->toContain('`consider` (a nit with a nameable benefit');
});

it('gives each run its part of a very large change and asks again for what nobody read', function () {
    $plan = new DeepReviewPlan(true, [], false, [['name' => 'logic', 'model' => 'fable', 'runs' => 3, 'is_split' => true, 'file_orders' => [['app/A.php'], ['app/B.php'], []]]], []);

    expect(reviewsG2LeadPrompt($plan))
        ->toContain("`review-logic`, run 1 of 3. Your part of this change is these files. Read the diff of every one of them in full:\n    - app/A.php\n- `review-logic`, run 2 of 3.")
        ->toContain('`review-logic`, run 3 of 3. The other runs each read one part of this change. Follow what the parts pass to each other')
        ->toContain('Every file has to be read')->toContain('dispatch that specialist once more')
        ->and(DeepReviewPrompts::agents($plan, reviewsG2Context(), [])['review-logic']['prompt'])->toContain('`NOT READ:`');
});

it('keeps a review of new commits to those commits, with the rest as context', function () {
    $context = reviewsG2Context(['reviewScope' => 'incremental', 'otherFiles' => ['app/Billing/Ledger.php'],
        'priorFindings' => [['comment_id' => 1, 'file' => 'app/Billing/Refunds.php', 'line' => 12, 'severity' => 'should_fix', 'category' => 'Tests', 'body' => 'The lock has no test.', 'file_changed_in_this_push' => true]]]);

    expect(reviewsG2LeadPrompt(context: $context, fast: []))->toContain('do not review it again')->toContain('- app/Billing/Ledger.php')->toContain('do not raise them again')->toContain('The lock has no test.')
        ->and(DeepReviewPrompts::agents(reviewsG2PromptPlan(), $context, [])['review-logic']['prompt'])->toContain('Only the new commits are in scope')->toContain('The lock has no test.');
});

it('renders the diff summary and file names without html escaping', function () {
    $context = reviewsG2Context(['diffSummary' => ' logo.png | Bin 190533 -> 176275 bytes', 'changedFiles' => ['a&b.php', "it's.php"]]);

    expect(reviewsG2LeadPrompt(context: $context, fast: []))->toContain('Bin 190533 -> 176275 bytes')->toContain('- a&b.php')->toContain("- it's.php")->not->toContain('&gt;')
        ->and(YakPromptBuilder::taskPrompt(YakTask::factory()->create(['mode' => TaskMode::Review]), $context))->toContain('Bin 190533 -> 176275 bytes')->toContain('- a&b.php')->not->toContain('&gt;');
});
