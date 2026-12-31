<?php

use App\Ai\Agents\ConcernClassifier;
use App\Channels\GitHub\AppService;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\ParsedReview;
use App\DataTransferObjects\ReviewFinding;
use App\Models\Repository;
use App\Services\DeepReview\DeepReviewPlanner;
use App\Services\DeepReview\DeepReviewSettings;
use Laravel\Ai\Ai;

const REVIEWS_G2_MONEY = 'Customer charges and Stripe writes';

/**
 * @param  list<string|array<string, mixed>>  $files  a name, or a GitHub file
 */
function reviewsG2Plan(?string $severity = null, string $agentOutput = '', array $files = ['app/Thing.php'], int $lines = 10, ?array $classification = null, string $findingFile = 'app/Thing.php'): DeepReviewPlan
{
    $files = array_map(fn (string|array $file): array => is_array($file) ? $file : ['filename' => $file, 'status' => 'modified', 'patch' => '+x'], $files);
    $findings = $severity === null ? [] : [new ReviewFinding($findingFile, 3, $severity, 'Correctness', 'Body.')];

    return app(DeepReviewPlanner::class)->plan(
        test()->repo,
        new ParsedReview('Summary.', 'Comment', '', $findings),
        $agentOutput,
        array_column($files, 'filename'),
        ['lines_added' => $lines, 'lines_removed' => 0, 'files_changed' => count($files)],
        $files,
        $classification,
    );
}

function reviewsG2Classified(array $names = [], string $kind = 'behavior_change', ?string $failure = null): array
{
    return ['touched_concerns' => array_map(fn (string $name): array => ['name' => $name, 'evidence' => 'x'], $names), 'change_kind' => $kind, 'is_uncertain' => false, 'failure' => $failure];
}

function reviewsG2Classifier(array $names, string $kind = 'behavior_change'): void
{
    $answer = [...array_diff_key(reviewsG2Classified($names, $kind), ['failure' => 0])];
    Ai::fakeAgent(ConcernClassifier::class, [$answer, $answer]);
}

beforeEach(function () {
    config(['ai.providers.anthropic.key' => 'sk-ant-test']);
    $this->repo = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'pr_review_deep_enabled' => true]);
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    Ai::fakeAgent(ConcernClassifier::class, []);
});

it('runs no deep review for a repository that has it off, and says why nothing runs', function () {
    $this->repo->update(['pr_review_deep_enabled' => false]);
    $off = reviewsG2Plan('must_fix', "## Deep review\nyes\nRisky.", lines: 9999);

    expect($off)->shouldRun->toBeFalse()->specialists->toBe([])->skipReason->toBe('repository_off');

    $this->repo->update(['pr_review_deep_enabled' => true]);
    $plan = reviewsG2Plan(lines: 7, classification: reviewsG2Classified());

    expect($plan)->shouldRun->toBeFalse()->skipReason->toBe('no_trigger')->changedLines->toBe(7)->reasons->toBe([]);
    Ai::assertAgentNotPrompted(ConcernClassifier::class, fn () => true);
});

it('runs for a finding that blocks the merge, outside excluded paths', function () {
    $plan = reviewsG2Plan('must_fix', lines: 12, classification: reviewsG2Classified());

    expect($plan)->shouldRun->toBeTrue()->isCritical->toBeFalse()->skipReason->toBe('')->changedLines->toBe(12)->fastPassReason->toBe('')
        ->and(array_column($plan->reasons, 'code'))->toBe(['must_fix'])
        ->and(reviewsG2Plan('should_fix', classification: reviewsG2Classified())->shouldRun)->toBeFalse()
        ->and(reviewsG2Plan('must_fix', classification: reviewsG2Classified(), findingFile: 'storage/app.log')->shouldRun)->toBeFalse();
});

it('joins every reason into one sentence, with the reason of the first check', function () {
    $plan = reviewsG2Plan('must_fix', "## Deep review\nyes\nMoney logic with retries.", lines: 1500, classification: reviewsG2Classified());

    expect(array_column($plan->reasons, 'code'))->toBe(['must_fix', 'fast_pass_asked', 'large_change'])
        ->and($plan->reasonSentence())->toBe('the first check found a problem that blocks the merge, the first check asked for a closer look and the change is large (1500 lines of code)')
        ->and($plan->fastPassReason)->toBe('Money logic with retries.');
});

it('runs a large change from the threshold on, counting only code lines when the job gives them', function () {
    expect(reviewsG2Plan(lines: 999, classification: reviewsG2Classified())->shouldRun)->toBeFalse()
        ->and(array_column(reviewsG2Plan(lines: 1000, classification: reviewsG2Classified())->reasons, 'code'))->toBe(['large_change']);

    $plan = app(DeepReviewPlanner::class)->plan($this->repo, new ParsedReview('s', 'Comment', '', []), '', ['app/Thing.php'],
        ['lines_added' => 2500, 'lines_removed' => 0, 'files_changed' => 2, 'code_lines' => 600], [], reviewsG2Classified());

    expect($plan)->shouldRun->toBeFalse()->changedLines->toBe(600);
});

it('uses the threshold saved for every repository, which a repository may override', function () {
    $settings = app(DeepReviewSettings::class);
    $shouldRun = fn (int $lines): bool => reviewsG2Plan(lines: $lines, classification: reviewsG2Classified())->shouldRun;
    $settings->storeGlobal(['large_change_lines' => 500]);

    expect($shouldRun(600))->toBeTrue()->and($shouldRun(499))->toBeFalse();

    $settings->storeRepository($this->repo, ['large_change_lines' => 2000]);

    expect($shouldRun(600))->toBeFalse()->and($shouldRun(2000))->toBeTrue();

    $settings->storeRepository($this->repo->refresh(), []);

    expect($shouldRun(600))->toBeTrue();
});

it('judges the touched concerns of the classification the policy made', function () {
    $cases = [
        'always human' => [reviewsG2Classified([REVIEWS_G2_MONEY]), ['risk_area'], true],
        'when tested' => [reviewsG2Classified(['Usage metering and credit accounting']), ['risk_area'], false],
        // Renamed or removed from the file since the classification, so nothing says testing is enough.
        'a concern the file no longer lists' => [reviewsG2Classified(['Gone']), ['risk_area'], true],
        'no runtime change' => [reviewsG2Classified([REVIEWS_G2_MONEY], 'no_runtime_change'), [], false],
        'failed' => [reviewsG2Classified([], failure: 'Classifier returned an unexpected answer.'), ['risk_unclassified'], false],
        'unsure' => [['is_uncertain' => true] + reviewsG2Classified([REVIEWS_G2_MONEY]), ['risk_unclassified'], false],
    ];

    foreach ($cases as [$classification, $codes, $isCritical]) {
        $plan = reviewsG2Plan(classification: $classification);

        expect(array_column($plan->reasons, 'code'))->toBe($codes)->and($plan->isCritical)->toBe($isCritical)->and($plan->shouldRun)->toBe($codes !== []);
        Ai::assertAgentNotPrompted(ConcernClassifier::class, fn () => true);
    }
});

it('words an unclassified change as a short clause', function () {
    expect(reviewsG2Plan(classification: reviewsG2Classified([], failure: 'Bad answer.'))->reasonSentence())->toBe('Yak could not tell how risky the change is');
});

it('classifies the change itself when the policy did not, and not without a concerns file', function () {
    fakeYakFiles([]);

    expect(reviewsG2Plan(files: ['app/Billing/Charge.php']))->shouldRun->toBeFalse()->reasons->toBe([]);
    Ai::assertAgentNotPrompted(ConcernClassifier::class, fn () => true);

    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);
    reviewsG2Classifier([REVIEWS_G2_MONEY]);

    expect(reviewsG2Plan()->isCritical)->toBeTrue();
});

it('classifies only the reviewed files, with the patches GitHub left out filled in', function () {
    reviewsG2Classifier([REVIEWS_G2_MONEY]);
    $this->mock(AppService::class)->shouldReceive('getCompareDiff')->andReturn("diff --git a/app/Charge.php b/app/Charge.php\n@@ -1 +1 @@\n+filled in\n");

    $plan = app(DeepReviewPlanner::class)->plan($this->repo, new ParsedReview('s', 'Comment', '', []), '', ['app/Charge.php'],
        ['lines_added' => 1, 'lines_removed' => 0, 'files_changed' => 2],
        [['filename' => 'app/Charge.php', 'status' => 'modified', 'additions' => 1], ['filename' => 'storage/app.log', 'status' => 'modified', 'patch' => '+excluded']],
        null, ['base' => ['sha' => 'base'], 'head' => ['sha' => 'head']]);

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_area']);
    Ai::assertAgentWasPrompted(ConcernClassifier::class, fn ($prompt) => str_contains((string) $prompt->prompt, '+filled in')
        && ! str_contains((string) $prompt->prompt, '+excluded'));
});

it('ignores the concerns when the risk trigger is off, unless the repository turns it on again', function () {
    $settings = app(DeepReviewSettings::class);
    $settings->storeGlobal(['risk_trigger' => false]);
    $touched = reviewsG2Classified([REVIEWS_G2_MONEY]);

    expect(reviewsG2Plan(classification: $touched))->shouldRun->toBeFalse()->isCritical->toBeFalse();

    $settings->storeRepository($this->repo, ['risk_trigger' => true]);

    expect(reviewsG2Plan(classification: $touched)->isCritical)->toBeTrue();
});

it('names every touched concern in one clause', function () {
    $all = ['A1', 'B2', 'C3', 'D4', 'E5', 'F6', 'G7'];
    fakeYakFiles(['risk-profile.yml' => "version: 2\nconcerns:\n" . implode('', array_map(fn (string $name): string => "  - name: {$name}\n    approval: always_human\n    description: Something.\n", $all))]);
    $expected = [
        1 => 'the change touches "A1"',
        2 => 'the change touches "A1" and "B2"',
        3 => 'the change touches "A1", "B2" and "C3"',
        5 => 'the change touches "A1", "B2", "C3", "D4" and "E5"',
        7 => 'the change touches "A1", "B2", "C3", "D4", "E5" and 2 more',
    ];

    foreach ($expected as $count => $text) {
        expect(reviewsG2Plan(classification: reviewsG2Classified(array_slice($all, 0, $count)))->reasonSentence())->toBe($text);
    }
});

it('leaves binary files and files without changed lines out of the risk check', function () {
    $cases = [
        'no changed lines' => [['filename' => 'public/logo.png', 'status' => 'modified', 'additions' => 0, 'deletions' => 0]],
        'a font' => [['filename' => 'public/a.woff2', 'status' => 'added', 'additions' => 4, 'deletions' => 0]],
        'a pdf' => [['filename' => 'docs/Spec.PDF', 'status' => 'added', 'additions' => 4, 'deletions' => 1]],
        'an empty text file' => [['filename' => 'app/Empty.php', 'status' => 'added', 'additions' => 0, 'deletions' => 0]],
    ];

    foreach ($cases as [$file]) {
        $plan = reviewsG2Plan(files: [$file], classification: reviewsG2Classified([], failure: 'Diff is not available.'));

        expect($plan->shouldRun)->toBeFalse();
        Ai::assertAgentNotPrompted(ConcernClassifier::class, fn () => true);
    }
});

it('reports a text file without a patch as unclassified', function () {
    $cases = [
        'a huge file' => ['app/Huge.php', 9000, 10],
        'a svg' => ['public/logo.svg', 900, 0],
        'only removed lines' => ['app/Gone.php', 0, 1],
    ];

    foreach ($cases as [$file, $additions, $deletions]) {
        $plan = reviewsG2Plan(
            files: [['filename' => $file, 'status' => 'modified', 'additions' => $additions, 'deletions' => $deletions]],
            classification: reviewsG2Classified([], failure: 'Diff is not available.'),
        );

        expect(array_column($plan->reasons, 'code'))->toBe(['risk_unclassified']);
    }
});

it('classifies the text files again when a binary file made the classification fail', function () {
    reviewsG2Classifier([REVIEWS_G2_MONEY]);

    $plan = reviewsG2Plan(files: [
        ['filename' => 'public/logo.png', 'status' => 'modified', 'additions' => 0, 'deletions' => 0],
        ['filename' => 'app/Charge.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'patch' => '+x'],
    ], classification: reviewsG2Classified([], failure: 'Diff for public/logo.png is not available.'));

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_area'])->and($plan->isCritical)->toBeTrue();
});

it('gives a pure rename a patch text so the classifier can judge it', function () {
    reviewsG2Classifier([REVIEWS_G2_MONEY]);

    $plan = reviewsG2Plan(
        files: [['filename' => 'app/Billing/Charge.php', 'previous_filename' => 'app/Old/Charge.php', 'status' => 'renamed', 'additions' => 0, 'deletions' => 0]],
        classification: reviewsG2Classified([], failure: 'Diff is not available.'),
    );

    expect(array_column($plan->reasons, 'code'))->toBe(['risk_area']);
    Ai::assertAgentWasPrompted(ConcernClassifier::class, fn ($prompt) => str_contains((string) $prompt->prompt, 'renamed from app/Old/Charge.php with no content change'));
});

it('keeps the real patch of a rename that changed content, and leaves out a renamed binary file', function () {
    reviewsG2Classifier([], 'no_runtime_change');

    $plan = reviewsG2Plan(files: [
        ['filename' => 'app/B.php', 'previous_filename' => 'app/A.php', 'status' => 'renamed', 'additions' => 1, 'deletions' => 1, 'patch' => '+real change'],
        ['filename' => 'public/b.png', 'previous_filename' => 'public/a.png', 'status' => 'renamed', 'additions' => 0, 'deletions' => 0],
    ], classification: reviewsG2Classified([], failure: 'Diff for public/b.png is not available.'));

    expect($plan->shouldRun)->toBeFalse();
    Ai::assertAgentWasPrompted(ConcernClassifier::class, fn ($prompt) => str_contains((string) $prompt->prompt, '+real change')
        && ! str_contains((string) $prompt->prompt, 'renamed from') && ! str_contains((string) $prompt->prompt, 'b.png'));
});

it('runs logic and security three times on a critical change, each with another file order', function () {
    $files = ['app/Billing/A.php', 'app/Billing/B.php', 'app/Billing/C.php', 'app/Billing/D.php', 'app/Billing/E.php'];
    $plan = fn () => collect(reviewsG2Plan(files: $files, classification: reviewsG2Classified([REVIEWS_G2_MONEY]))->specialists)->keyBy('name');
    $specialists = $plan();
    $orders = $specialists['logic']['file_orders'];

    expect($specialists['logic']['runs'])->toBe(3)->and($specialists['security']['runs'])->toBe(3)->and($specialists['tests']['runs'])->toBe(1)
        ->and($orders)->toHaveCount(3)->and($orders[0])->toBe($files)->and($orders[1])->toBe(array_reverse($files))
        ->and($orders[2])->not->toBe($orders[0])->not->toBe($orders[1])->toEqualCanonicalizing($files)
        ->and(array_is_list($orders[2]))->toBeTrue()
        ->and($specialists['tests']['file_orders'])->toBe([$files])
        ->and($plan()['logic']['file_orders'])->toBe($orders);

    app(DeepReviewSettings::class)->storeGlobal(['specialists' => ['security' => ['repeat_on_critical' => false]]]);

    expect($plan()['security']['runs'])->toBe(1)->and($plan()['logic']['runs'])->toBe(3);
});

it('runs logic twice on a plain change, requires path specialists and offers the rest', function () {
    $plan = reviewsG2Plan('must_fix', files: ['database/migrations/2026_01_01_create_widgets.php'], classification: reviewsG2Classified());
    $specialists = collect($plan->specialists)->keyBy('name');

    expect($specialists->keys()->all())->toBe(['logic', 'security', 'tests', 'conventions', 'data'])
        ->and($specialists['logic'])->toMatchArray(['runs' => 2, 'model' => 'fable', 'is_split' => false])
        ->and($specialists['logic']['file_orders'])->toHaveCount(2)
        ->and($specialists['security'])->toMatchArray(['runs' => 1, 'model' => 'opus'])
        ->and($specialists['tests']['runs'])->toBe(1)
        ->and(array_column($plan->optionalSpecialists, 'name'))->toBe(['deployment', 'compatibility', 'performance'])
        ->and($plan->optionalSpecialists[0])->toBe(['name' => 'deployment', 'model' => config('yak.pr_review.deep.specialists.deployment.model')]);
});

it('plans specialists as they were saved: switched off, another model, more runs', function () {
    $settings = app(DeepReviewSettings::class);
    $plan = fn (): DeepReviewPlan => reviewsG2Plan('must_fix', classification: reviewsG2Classified());
    $settings->storeGlobal(['specialists' => ['tests' => ['enabled' => false], 'performance' => ['enabled' => false]]]);

    expect(array_column($plan()->specialists, 'name'))->toBe(['logic', 'security', 'conventions'])
        ->and(array_column($plan()->optionalSpecialists, 'name'))->toBe(['data', 'deployment', 'compatibility']);

    $settings->storeGlobal(['specialists' => ['tests' => ['model' => 'opus', 'runs' => 2], 'logic' => ['runs' => 1]]]);
    $settings->storeRepository($this->repo, ['specialists' => ['tests' => ['enabled' => true], 'security' => ['runs' => 4, 'model' => 'haiku']]]);
    $specialists = collect($plan()->specialists)->keyBy('name');

    expect($specialists['tests'])->toMatchArray(['model' => 'opus', 'runs' => 2])
        ->and($specialists['tests']['file_orders'])->toHaveCount(2)
        ->and($specialists['logic']['runs'])->toBe(1)
        ->and($specialists['security'])->toMatchArray(['model' => 'haiku', 'runs' => 4]);
});

/** @param array<string, int> $files changed lines by path */
function reviewsG2Split(array $files): array
{
    $plan = reviewsG2Plan('must_fix', files: array_map(fn (string $path): array => ['filename' => $path, 'status' => 'modified', 'patch' => '+x', 'additions' => $files[$path], 'deletions' => 0], array_keys($files)), classification: reviewsG2Classified());

    return array_column($plan->specialists, null, 'name');
}

it('gives each run of a very large change one part, so every file is read once', function () {
    $files = [];
    foreach (['Actions', 'Jobs', 'Models', 'Services'] as $folder) {
        foreach (range(10, 39) as $number) {
            $files["app/{$folder}/File{$number}.php"] = 100;
        }
    }
    $specialists = reviewsG2Split($files);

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

it('splits only the code for a specialist without paths, and everything for tests', function () {
    $specialists = reviewsG2Split(['app/A.php' => 1500, 'app/B.php' => 1500, 'tests/ATest.php' => 1500]);

    expect(array_merge(...$specialists['security']['file_orders']))->toBe(['app/A.php', 'app/B.php'])
        ->and(array_merge(...$specialists['tests']['file_orders']))->toBe(['app/A.php', 'app/B.php', 'tests/ATest.php']);
});

it('never starts more runs than max_parts, and does not split a change one run can read', function () {
    $many = array_combine(array_map(fn (int $number): string => "app/File{$number}.php", range(1000, 1499)), array_fill(0, 500, 200));

    expect(array_filter(reviewsG2Split($many)['logic']['file_orders']))->toHaveCount(6)
        ->and(reviewsG2Split(['app/A.php' => 900, 'app/B.php' => 900])['logic'])->toMatchArray(['is_split' => false, 'runs' => 2]);
});
