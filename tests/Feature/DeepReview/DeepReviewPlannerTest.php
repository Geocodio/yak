<?php

use App\Ai\Agents\ConcernClassifier;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\ParsedReview;
use App\DataTransferObjects\ReviewFinding;
use App\Models\Repository;
use App\Services\DeepReview\DeepReviewPlanner;
use App\Services\DeepReview\DeepReviewSettings;
use Illuminate\Support\Collection;
use Laravel\Ai\Ai;

function plannerReview(string $severity = 'consider', string $file = 'app/Thing.php'): ParsedReview
{
    return new ParsedReview('Summary.', 'Comment', '', [new ReviewFinding($file, 3, $severity, 'Correctness', 'Body.')]);
}

function plannerPlan(?ParsedReview $review = null, string $agentOutput = '', array $files = ['app/Thing.php'], int $lines = 10, ?array $classification = null): DeepReviewPlan
{
    return app(DeepReviewPlanner::class)->plan(
        test()->repo,
        $review ?? new ParsedReview('Summary.', 'Comment', '', []),
        $agentOutput,
        $files,
        ['lines_added' => $lines, 'lines_removed' => 0, 'files_changed' => count($files)],
        array_map(fn (string $path): array => ['filename' => $path, 'status' => 'modified', 'patch' => '+x'], $files),
        $classification,
    );
}

function plannerClassification(array $touched = [], string $kind = 'behavior_change', ?string $failure = null): array
{
    return ['touched_concerns' => $touched, 'change_kind' => $kind, 'is_uncertain' => false, 'failure' => $failure];
}

beforeEach(function () {
    config(['ai.providers.anthropic.key' => 'sk-ant-test']);
    $this->repo = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'pr_review_deep_enabled' => true]);
    fakeYakFiles([]);
});

it('returns none when the repository has deep review off', function () {
    $this->repo->update(['pr_review_deep_enabled' => false]);
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    Ai::fakeAgent(ConcernClassifier::class, []);

    $plan = plannerPlan(plannerReview('must_fix'), "## Deep review\nyes\nRisky.", lines: 9999);

    expect($plan->shouldRun)->toBeFalse()->and($plan->specialists)->toBe([]);
    Ai::assertAgentNotPrompted(ConcernClassifier::class, fn () => true);
});

it('runs for a must_fix finding alone', function () {
    $plan = plannerPlan(plannerReview('must_fix'));

    expect($plan->shouldRun)->toBeTrue()->and(array_column($plan->reasons, 'code'))->toBe(['must_fix'])->and($plan->isCritical)->toBeFalse();
});

it('does not run for a should_fix finding', function () {
    expect(plannerPlan(plannerReview('should_fix'))->shouldRun)->toBeFalse();
});

it('does not trigger on a must_fix in an excluded path', function () {
    expect(plannerPlan(plannerReview('must_fix', 'storage/app.log'))->shouldRun)->toBeFalse();
});

it('runs when the fast pass asked for it', function () {
    $plan = plannerPlan(agentOutput: "## Deep review\nyes\nMoney logic with retries.");

    expect(array_column($plan->reasons, 'code'))->toBe(['fast_pass_asked'])
        ->and($plan->reasons[0]['text'])->toBe('the first review asked for a closer look')
        ->and($plan->fastPassReason)->toBe('Money logic with retries.');
});

it('runs at the large change threshold and not below it', function () {
    expect(plannerPlan(lines: 999)->shouldRun)->toBeFalse();
    expect(array_column(plannerPlan(lines: 1000)->reasons, 'code'))->toBe(['large_change']);
});

it('counts only lines of code toward a large change when the job gives them', function () {
    $plan = app(DeepReviewPlanner::class)->plan(
        Repository::where('slug', 'acme/widgets')->sole(),
        plannerReview(),
        '',
        ['app/Thing.php', 'tests/ThingTest.php'],
        ['lines_added' => 2500, 'lines_removed' => 0, 'files_changed' => 2, 'code_lines' => 600],
        [],
        plannerClassification(),
    );

    expect($plan->shouldRun)->toBeFalse()->and($plan->changedLines)->toBe(600);
});

it('runs for a touched always_human concern with a behavior change', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $plan = plannerPlan(classification: plannerClassification([['name' => 'Customer charges and Stripe writes', 'evidence' => 'x']]));

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_area'])->and($plan->isCritical)->toBeTrue();
});

it('runs but is not critical for a touched when_tested concern', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $plan = plannerPlan(classification: plannerClassification([['name' => 'Usage metering and credit accounting', 'evidence' => 'x']]));

    expect($plan->shouldRun)->toBeTrue()->and($plan->isCritical)->toBeFalse();
});

it('does not trigger for a touched concern with no runtime change', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $plan = plannerPlan(classification: plannerClassification([['name' => 'Customer charges and Stripe writes', 'evidence' => 'x']], 'no_runtime_change'));

    expect($plan->shouldRun)->toBeFalse();
});

it('triggers with risk_unclassified when the classifier fails', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $plan = plannerPlan(classification: plannerClassification([], 'behavior_change', 'Classifier returned an unexpected answer.'));

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_unclassified'])->and($plan->isCritical)->toBeFalse();
});

it('reuses the policy classification and makes no model call', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    Ai::fakeAgent(ConcernClassifier::class, []);

    plannerPlan(classification: plannerClassification());

    Ai::assertAgentNotPrompted(ConcernClassifier::class, fn () => true);
});

it('classifies itself when the policy gave no classification', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $answer = ['touched_concerns' => [['name' => 'Customer charges and Stripe writes', 'evidence' => 'x']], 'change_kind' => 'behavior_change', 'is_uncertain' => false];
    Ai::fakeAgent(ConcernClassifier::class, [$answer, $answer]);

    expect(plannerPlan()->isCritical)->toBeTrue();
});

it('runs logic and security three times on a critical change, with three different file orders', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $files = ['app/Billing/A.php', 'app/Billing/B.php', 'app/Billing/C.php', 'app/Billing/D.php', 'app/Billing/E.php'];
    $specialists = collect(plannerPlan(files: $files, classification: plannerClassification([['name' => 'Customer charges and Stripe writes', 'evidence' => 'x']]))->specialists)->keyBy('name');

    expect($specialists['logic']['runs'])->toBe(3)->and($specialists['security']['runs'])->toBe(3)->and($specialists['tests']['runs'])->toBe(1);
    $orders = $specialists['logic']['file_orders'];
    expect($orders)->toHaveCount(3)->and($orders[0])->toBe($files)->and($orders[1])->toBe(array_reverse($files))
        ->and($orders[2])->not->toBe($orders[0])->not->toBe($orders[1])->and($orders[2])->toEqualCanonicalizing($files)
        ->and($specialists['tests']['file_orders'])->toBe([$files])
        ->and(plannerPlan(files: $files, classification: plannerClassification([['name' => 'Customer charges and Stripe writes', 'evidence' => 'x']]))->specialists[0]['file_orders'])->toBe($orders);
});

it('runs logic twice and the other specialists once when the change is not critical', function () {
    $specialists = collect(plannerPlan(plannerReview('must_fix'))->specialists)->keyBy('name');

    expect($specialists['logic']['runs'])->toBe(2)->and($specialists['logic']['file_orders'])->toHaveCount(2)
        ->and($specialists['security']['runs'])->toBe(1)->and($specialists['tests']['runs'])->toBe(1)
        ->and($specialists['logic']['model'])->toBe('fable')->and($specialists['security']['model'])->toBe('opus');
});

it('requires path specialists when their paths match and offers the rest as optional', function () {
    $plan = plannerPlan(plannerReview('must_fix'), files: ['database/migrations/2026_01_01_create_widgets.php']);

    expect(array_column($plan->specialists, 'name'))->toBe(['logic', 'security', 'tests', 'conventions', 'data'])
        ->and(array_column($plan->optionalSpecialists, 'name'))->toBe(['deployment', 'compatibility', 'performance'])
        ->and($plan->optionalSpecialists[0])->toBe(['name' => 'deployment', 'model' => config('yak.pr_review.deep.specialists.deployment.model')]);
});

it('survives toArray and fromArray', function () {
    $plan = plannerPlan(plannerReview('must_fix'), files: ['database/migrations/2026_01_01_create_widgets.php']);

    expect(DeepReviewPlan::fromArray($plan->toArray()))->toEqual($plan)
        ->and(DeepReviewPlan::none()->shouldRun)->toBeFalse();
});

it('joins the reason texts into one sentence', function () {
    $plan = plannerPlan(plannerReview('must_fix'), "## Deep review\nyes\nMoney logic.", lines: 1500);

    expect($plan->reasonSentence())->toBe('the first review found a problem that blocks the merge, the first review asked for a closer look and the change is large (1500 lines of code)')
        ->and(count($plan->reasons))->toBe(3)
        ->and($plan->fastPassReason)->toBe('Money logic.');
});

it('words a classifier failure as a short clause', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);

    expect(plannerPlan(classification: plannerClassification([], 'behavior_change', 'Classifier returned an unexpected answer.'))->reasonSentence())->toBe('Yak could not tell how risky the change is');
});

it('has no risk reasons when the repository has no concerns file', function () {
    Ai::fakeAgent(ConcernClassifier::class, []);

    $plan = plannerPlan(files: ['app/Billing/Charge.php']);

    expect($plan->shouldRun)->toBeFalse()->and($plan->reasons)->toBe([]);
    Ai::assertAgentNotPrompted(ConcernClassifier::class, fn () => true);
});

it('loads an old stored plan that has no fast pass reason', function () {
    $plan = DeepReviewPlan::fromArray(['should_run' => true, 'reasons' => [['code' => 'large_change', 'text' => 'the change is large (500 lines)']]]);

    expect($plan->fastPassReason)->toBe('')->and(DeepReviewPlan::fromArray($plan->toArray()))->toEqual($plan);
});

/**
 * @param  list<array<string, mixed>>  $files
 */
function plannerPlanForFiles(array $files, ?array $classification): DeepReviewPlan
{
    return app(DeepReviewPlanner::class)->plan(
        test()->repo,
        new ParsedReview('Summary.', 'Comment', '', []),
        '',
        array_column($files, 'filename'),
        ['lines_added' => 10, 'lines_removed' => 0, 'files_changed' => count($files)],
        $files,
        $classification,
    );
}

it('leaves a pull request with only binary files out of the risk check', function (array $file) {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    Ai::fakeAgent(ConcernClassifier::class, []);

    $plan = plannerPlanForFiles([$file], plannerClassification([], 'behavior_change', 'Diff for logo.png is not available.'));

    expect($plan->shouldRun)->toBeFalse();
    Ai::assertAgentNotPrompted(ConcernClassifier::class, fn () => true);
})->with([
    'a file with no changed lines' => [['filename' => 'public/logo.png', 'status' => 'modified', 'additions' => 0, 'deletions' => 0]],
    'a font by its extension' => [['filename' => 'public/a.woff2', 'status' => 'added', 'additions' => 4, 'deletions' => 0]],
    'a pdf by its extension' => [['filename' => 'docs/Spec.PDF', 'status' => 'added', 'additions' => 4, 'deletions' => 1]],
]);

it('classifies the text files again when a binary file made the classification fail', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $answer = ['touched_concerns' => [['name' => 'Customer charges and Stripe writes', 'evidence' => 'x']], 'change_kind' => 'behavior_change', 'is_uncertain' => false];
    Ai::fakeAgent(ConcernClassifier::class, [$answer, $answer]);

    $plan = plannerPlanForFiles([
        ['filename' => 'public/logo.png', 'status' => 'modified', 'additions' => 0, 'deletions' => 0],
        ['filename' => 'app/Charge.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'patch' => '+x'],
    ], plannerClassification([], 'behavior_change', 'Diff for public/logo.png is not available.'));

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_area'])->and($plan->isCritical)->toBeTrue();
});

it('still reports a text file without a patch as unclassified', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    Ai::fakeAgent(ConcernClassifier::class, []);

    $plan = plannerPlanForFiles(
        [['filename' => 'app/Huge.php', 'status' => 'modified', 'additions' => 9000, 'deletions' => 10]],
        plannerClassification([], 'behavior_change', 'Diff for app/Huge.php is not available.'),
    );

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_unclassified']);
});

it('keeps a svg file in the risk check because it is text', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    Ai::fakeAgent(ConcernClassifier::class, []);

    $plan = plannerPlanForFiles(
        [['filename' => 'public/logo.svg', 'status' => 'modified', 'additions' => 900, 'deletions' => 0]],
        plannerClassification([], 'behavior_change', 'Diff for public/logo.svg is not available.'),
    );

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_unclassified']);
});

it('gives a pure rename a patch text so the classifier can judge it', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $answer = ['touched_concerns' => [['name' => 'Customer charges and Stripe writes', 'evidence' => 'moved']], 'change_kind' => 'behavior_change', 'is_uncertain' => false];
    Ai::fakeAgent(ConcernClassifier::class, [$answer, $answer]);

    $plan = plannerPlanForFiles(
        [['filename' => 'app/Billing/Charge.php', 'previous_filename' => 'app/Old/Charge.php', 'status' => 'renamed', 'additions' => 0, 'deletions' => 0]],
        plannerClassification([], 'behavior_change', 'Diff for app/Billing/Charge.php is not available.'),
    );

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_area']);
    Ai::assertAgentWasPrompted(ConcernClassifier::class, fn ($prompt) => str_contains((string) $prompt->prompt, 'renamed from app/Old/Charge.php with no content change'));
});

it('keeps the real patch of a rename that changed content, and still leaves out a renamed binary file', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $answer = ['touched_concerns' => [], 'change_kind' => 'no_runtime_change', 'is_uncertain' => false];
    Ai::fakeAgent(ConcernClassifier::class, [$answer, $answer]);

    $plan = plannerPlanForFiles([
        ['filename' => 'app/B.php', 'previous_filename' => 'app/A.php', 'status' => 'renamed', 'additions' => 1, 'deletions' => 1, 'patch' => '+real change'],
        ['filename' => 'public/b.png', 'previous_filename' => 'public/a.png', 'status' => 'renamed', 'additions' => 0, 'deletions' => 0],
    ], plannerClassification([], 'behavior_change', 'Diff for public/b.png is not available.'));

    expect($plan->shouldRun)->toBeFalse();
    Ai::assertAgentWasPrompted(ConcernClassifier::class, fn ($prompt) => str_contains((string) $prompt->prompt, '+real change')
        && ! str_contains((string) $prompt->prompt, 'renamed from')
        && ! str_contains((string) $prompt->prompt, 'b.png'));
});

it('names every touched concern in one reason clause', function (array $names, string $expected) {
    $yaml = "version: 2\nconcerns:\n" . implode('', array_map(fn (string $name): string => "  - name: {$name}\n    approval: always_human\n    description: Something.\n", $names));
    fakeYakFiles(['risk-profile.yml' => $yaml]);

    $plan = plannerPlan(classification: plannerClassification(array_map(fn (string $name): array => ['name' => $name, 'evidence' => 'x'], $names)));

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_area'])
        ->and($plan->reasons[0]['text'])->toBe($expected)
        ->and($plan->reasonSentence())->toBe($expected);
})->with([
    'one' => [['Alpha'], 'the change touches "Alpha"'],
    'two' => [['Alpha', 'Beta'], 'the change touches "Alpha" and "Beta"'],
    'three' => [['Alpha', 'Beta', 'Gamma'], 'the change touches "Alpha", "Beta" and "Gamma"'],
    'seven' => [['A1', 'B2', 'C3', 'D4', 'E5', 'F6', 'G7'], 'the change touches "A1", "B2", "C3", "D4", "E5" and 2 more'],
]);

it('says why no plan runs', function () {
    $this->repo->update(['pr_review_deep_enabled' => false]);
    expect(plannerPlan(lines: 7)->skipReason)->toBe('repository_off');

    $this->repo->update(['pr_review_deep_enabled' => true]);
    $plan = plannerPlan(lines: 7);
    expect($plan->shouldRun)->toBeFalse()->and($plan->skipReason)->toBe('no_trigger')->and($plan->changedLines)->toBe(7);
});

it('carries an empty skip reason and the line count on a plan that runs', function () {
    $plan = plannerPlan(plannerReview('must_fix'), lines: 12);

    expect($plan->skipReason)->toBe('')->and($plan->changedLines)->toBe(12);
    $copy = DeepReviewPlan::fromArray($plan->toArray());
    expect($copy->skipReason)->toBe('')->and($copy->changedLines)->toBe(12);

    $none = DeepReviewPlan::fromArray(DeepReviewPlan::none('no_trigger', 5)->toArray());
    expect($none->skipReason)->toBe('no_trigger')->and($none->changedLines)->toBe(5);
    expect(DeepReviewPlan::fromArray(['should_run' => false])->skipReason)->toBe('');
});

it('uses the large change threshold an admin saved for every repository', function () {
    app(DeepReviewSettings::class)->storeGlobal(['large_change_lines' => 500]);

    expect(array_column(plannerPlan(lines: 600)->reasons, 'code'))->toBe(['large_change'])
        ->and(plannerPlan(lines: 499)->shouldRun)->toBeFalse();
});

it('lets a repository override beat the saved value, and a reset fall back to it', function () {
    $settings = app(DeepReviewSettings::class);
    $settings->storeGlobal(['large_change_lines' => 500]);
    $settings->storeRepository($this->repo, ['large_change_lines' => 2000]);

    expect(plannerPlan(lines: 600)->shouldRun)->toBeFalse()->and(plannerPlan(lines: 2000)->shouldRun)->toBeTrue();

    $settings->storeRepository($this->repo->refresh(), []);

    expect(plannerPlan(lines: 600)->shouldRun)->toBeTrue();
});

it('leaves out a specialist that is switched off, and brings it back for a repository that switches it on', function () {
    $settings = app(DeepReviewSettings::class);
    $settings->storeGlobal(['specialists' => ['tests' => ['enabled' => false]]]);

    expect(array_column(plannerPlan(plannerReview('must_fix'))->specialists, 'name'))->toBe(['logic', 'security', 'conventions']);

    $settings->storeRepository($this->repo, ['specialists' => ['tests' => ['enabled' => true]]]);

    expect(array_column(plannerPlan(plannerReview('must_fix'))->specialists, 'name'))->toBe(['logic', 'security', 'tests', 'conventions']);
});

it('does not offer a switched off optional specialist either', function () {
    app(DeepReviewSettings::class)->storeGlobal(['specialists' => ['performance' => ['enabled' => false]]]);

    expect(array_column(plannerPlan(plannerReview('must_fix'))->optionalSpecialists, 'name'))->toBe(['data', 'deployment', 'compatibility']);
});

it('plans a specialist with the model and runs that were saved', function () {
    $settings = app(DeepReviewSettings::class);
    $settings->storeGlobal(['specialists' => ['tests' => ['model' => 'opus', 'runs' => 2], 'logic' => ['runs' => 1]]]);
    $settings->storeRepository($this->repo, ['specialists' => ['security' => ['runs' => 4, 'model' => 'haiku']]]);

    $specialists = collect(plannerPlan(plannerReview('must_fix'))->specialists)->keyBy('name');

    expect($specialists['tests'])->toMatchArray(['model' => 'opus', 'runs' => 2])
        ->and($specialists['tests']['file_orders'])->toHaveCount(2)
        ->and($specialists['logic']['runs'])->toBe(1)
        ->and($specialists['security'])->toMatchArray(['model' => 'haiku', 'runs' => 4]);
});

it('stops repeating a specialist on a critical change when that was switched off', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    app(DeepReviewSettings::class)->storeGlobal(['specialists' => ['security' => ['repeat_on_critical' => false]]]);

    $specialists = collect(plannerPlan(classification: plannerClassification([['name' => 'Customer charges and Stripe writes', 'evidence' => 'x']]))->specialists)->keyBy('name');

    expect($specialists['security']['runs'])->toBe(1)->and($specialists['logic']['runs'])->toBe(3);
});

it('ignores the concerns of the repository when the risk trigger is off', function () {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    $touched = plannerClassification([['name' => 'Customer charges and Stripe writes', 'evidence' => 'x']]);

    expect(plannerPlan(classification: $touched)->isCritical)->toBeTrue();

    app(DeepReviewSettings::class)->storeGlobal(['risk_trigger' => false]);
    $plan = plannerPlan(classification: $touched);

    expect($plan->shouldRun)->toBeFalse()->and($plan->isCritical)->toBeFalse();

    app(DeepReviewSettings::class)->storeRepository($this->repo, ['risk_trigger' => true]);

    expect(plannerPlan(classification: $touched)->isCritical)->toBeTrue();
});

/** @param array<string, int> $files changed lines by path */
function splitPlan(array $files): Collection
{
    $plan = app(DeepReviewPlanner::class)->plan(
        test()->repo, plannerReview('must_fix'), '', array_keys($files),
        ['lines_added' => array_sum($files), 'lines_removed' => 0, 'files_changed' => count($files)],
        array_map(fn (string $path): array => ['filename' => $path, 'status' => 'modified', 'patch' => '+x', 'additions' => $files[$path], 'deletions' => 0], array_keys($files)),
        null,
    );

    return collect($plan->specialists)->keyBy('name');
}

it('gives each run of a very large change one part, so every file is read once', function () {
    $files = [];
    foreach (['Actions', 'Jobs', 'Models', 'Services'] as $folder) {
        foreach (range(10, 39) as $number) {
            $files["app/{$folder}/File{$number}.php"] = 100;
        }
    }
    $specialists = splitPlan($files);

    foreach (['logic', 'security', 'tests'] as $name) {
        $parts = array_values(array_filter($specialists[$name]['file_orders']));
        expect($specialists[$name]['is_split'])->toBeTrue()
            ->and($specialists[$name]['runs'])->toBe(count($specialists[$name]['file_orders']))
            ->and(count($parts))->toBe(5)
            ->and(array_merge(...$parts))->toBe(array_keys($files))
            ->and(max(array_map('count', $parts)))->toBeLessThanOrEqual(25);
    }

    expect(last($specialists['logic']['file_orders']))->toBe([])->and(last($specialists['security']['file_orders']))->not->toBe([]);
});

it('never starts more runs than max_parts, and does not split a change one run can read', function () {
    $many = array_combine(array_map(fn (int $number): string => "app/File{$number}.php", range(1000, 1499)), array_fill(0, 500, 200));

    expect(array_filter(splitPlan($many)['logic']['file_orders']))->toHaveCount(6)
        ->and(splitPlan(['app/A.php' => 900, 'app/B.php' => 900])['logic'])->toMatchArray(['is_split' => false, 'runs' => 2]);
});
