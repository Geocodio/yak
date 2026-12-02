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
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), deepFastFindings(), 'Summary.');

    expect($prompt)
        ->toContain('Required calls (3 in total)')
        ->toContain('`review-logic`, run 1 of 2')
        ->toContain('`review-logic`, run 2 of 2')
        ->toContain('`review-tests`, run 1 of 1')
        ->toContain("    - tests/Feature/RefundsTest.php\n    - app/Billing/Refunds.php")
        ->toContain('`review-performance`, one run')
        ->toContain('Dispatch every required specialist in one message')
        ->toContain('the change is large');
});

it('numbers the fast findings in the lead prompt', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), deepFastFindings(), 'Summary.');

    expect($prompt)
        ->toContain('1. [must_fix] [Correctness] `app/Billing/Refunds.php:88`')
        ->toContain('2. [consider] [Tests] `app/Billing/Refunds.php:91`')
        ->toContain('Reads the balance before the lock.');
});

it('names the diff path, the reply rule and the schema keys in the lead prompt', function () {
    $prompt = DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), [], 'Summary.');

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

    expect(DeepReviewPrompts::leadPrompt(deepPlan(), deepPromptContext(), [], 'Summary.'))
        ->toBe('Custom lead: ' . DeepReviewPrompts::DIFF_PATH);
});

it('returns read-only agent definitions with the configured models', function () {
    $agents = DeepReviewPrompts::agents(deepPlan(), deepPromptContext());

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

it('renders every specialist view with the shared rules', function (string $name) {
    $plan = new DeepReviewPlan(true, [], false, [['name' => $name, 'model' => 'sonnet', 'runs' => 1, 'file_orders' => [[]]]], []);

    $prompt = DeepReviewPrompts::agents($plan, deepPromptContext())["review-{$name}"]['prompt'];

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
