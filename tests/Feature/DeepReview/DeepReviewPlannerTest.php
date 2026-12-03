<?php

use App\Ai\Agents\ConcernClassifier;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\ParsedReview;
use App\DataTransferObjects\ReviewFinding;
use App\Models\Repository;
use App\Services\DeepReview\DeepReviewPlanner;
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

function plannerAreasYaml(string $risk): string
{
    return "version: 1\nareas:\n  - name: Billing\n    risk: {$risk}\n    paths: [\"app/Billing/**\"]\n    symbols: []\n    rationale: Charges cards.\n    evidence: [\"x\"]\n";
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
    expect(plannerPlan(lines: 399)->shouldRun)->toBeFalse();
    expect(array_column(plannerPlan(lines: 400)->reasons, 'code'))->toBe(['large_change']);
});

it('runs and is critical for a critical area', function () {
    fakeYakFiles(['risk-profile.yml' => plannerAreasYaml('critical')]);
    $plan = plannerPlan(files: ['app/Billing/Charge.php']);

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_area'])->and($plan->isCritical)->toBeTrue();
});

it('runs but is not critical for a high area', function () {
    fakeYakFiles(['risk-profile.yml' => plannerAreasYaml('high')]);
    $plan = plannerPlan(files: ['app/Billing/Charge.php']);

    expect($plan->shouldRun)->toBeTrue()->and($plan->isCritical)->toBeFalse();
});

it('does not run for a low area', function () {
    fakeYakFiles(['risk-profile.yml' => plannerAreasYaml('low')]);

    expect(plannerPlan(files: ['app/Billing/Charge.php'])->shouldRun)->toBeFalse();
});

it('runs with risk_unclassified for an unknown area', function () {
    fakeYakFiles(['risk-profile.yml' => plannerAreasYaml('unknown')]);
    $plan = plannerPlan(files: ['app/Billing/Charge.php']);

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_unclassified'])->and($plan->isCritical)->toBeFalse();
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
    fakeYakFiles(['risk-profile.yml' => plannerAreasYaml('critical')]);
    $files = ['app/Billing/A.php', 'app/Billing/B.php', 'app/Billing/C.php', 'app/Billing/D.php', 'app/Billing/E.php'];
    $specialists = collect(plannerPlan(files: $files)->specialists)->keyBy('name');

    expect($specialists['logic']['runs'])->toBe(3)->and($specialists['security']['runs'])->toBe(3)->and($specialists['tests']['runs'])->toBe(1);
    $orders = $specialists['logic']['file_orders'];
    expect($orders)->toHaveCount(3)->and($orders[0])->toBe($files)->and($orders[1])->toBe(array_reverse($files))
        ->and($orders[2])->not->toBe($orders[0])->not->toBe($orders[1])->and($orders[2])->toEqualCanonicalizing($files)
        ->and($specialists['tests']['file_orders'])->toBe([$files])
        ->and(plannerPlan(files: $files)->specialists[0]['file_orders'])->toBe($orders);
});

it('runs logic three times and the other specialists once when the change is not critical', function () {
    $specialists = collect(plannerPlan(plannerReview('must_fix'))->specialists)->keyBy('name');

    expect($specialists['logic']['runs'])->toBe(3)->and($specialists['logic']['file_orders'])->toHaveCount(3)
        ->and($specialists['security']['runs'])->toBe(1)->and($specialists['tests']['runs'])->toBe(1);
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
    $plan = plannerPlan(plannerReview('must_fix'), "## Deep review\nyes\nMoney logic.", lines: 500);

    expect($plan->reasonSentence())->toBe('the first review found a problem that blocks the merge, the first review asked for a closer look and the change is large (500 lines)')
        ->and(count($plan->reasons))->toBe(3)
        ->and($plan->fastPassReason)->toBe('Money logic.');
});

it('words the other reasons as short clauses', function () {
    fakeYakFiles(['risk-profile.yml' => plannerAreasYaml('critical')]);

    expect(plannerPlan(files: ['app/Billing/Charge.php'])->reasonSentence())->toBe('the change touches "Billing"');

    fakeYakFiles(['risk-profile.yml' => plannerAreasYaml('unknown')]);

    expect(plannerPlan(files: ['app/Billing/Charge.php'])->reasonSentence())->toBe('Yak could not tell how risky the change is');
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

it('names the touched areas of a risk profile in one reason clause', function () {
    $yaml = "version: 1\nareas:\n"
        . "  - name: Billing\n    risk: high\n    paths: [\"app/Billing/**\"]\n    symbols: []\n    rationale: x\n    evidence: [\"x\"]\n"
        . "  - name: Auth\n    risk: critical\n    paths: [\"app/Auth/**\"]\n    symbols: []\n    rationale: x\n    evidence: [\"x\"]\n";
    fakeYakFiles(['risk-profile.yml' => $yaml]);

    $plan = plannerPlan(files: ['app/Billing/A.php', 'app/Auth/B.php']);

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_area'])
        ->and($plan->reasons[0]['text'])->toBe('the change touches "Billing" and "Auth"');
});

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
