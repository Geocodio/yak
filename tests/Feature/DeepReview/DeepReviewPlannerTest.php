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

    expect(array_column($plan->reasons, 'code'))->toBe(['fast_pass_asked'])->and($plan->reasons[0]['text'])->toContain('Money logic with retries.');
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

it('runs each specialist once when the change is not critical', function () {
    expect(array_column(plannerPlan(plannerReview('must_fix'))->specialists, 'runs'))->each->toBe(1);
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

    expect($plan->reasonSentence())->toContain('Money logic.')->and(count($plan->reasons))->toBe(3);
});
