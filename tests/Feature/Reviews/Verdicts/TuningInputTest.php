<?php

use App\Enums\BuiltInAutomation;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\PrReviewComment;
use App\Models\PrReviewCommentReaction;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewTuningSuggestion;
use App\Models\User;
use App\Services\Automations\BuiltInAutomations;
use App\Services\ReviewTuning\ReviewTuningInput;
use App\Services\ReviewTuning\ReviewTuningMetrics;
use App\Services\ReviewTuning\ReviewTuningMisses;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->end = CarbonImmutable::now();
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true, 'is_active' => true]);
    $this->review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42', 'created_at' => $this->end->subDays(10), 'submitted_at' => $this->end->subDays(10)]);
});

function reviewsG3TuningFinding(array $attributes = []): PrReviewFinding
{
    return PrReviewFinding::factory()->create($attributes + ['pr_review_id' => test()->review->id, 'repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42', 'created_at' => test()->end->subDays(5)]);
}

function reviewsG3Thread(array $attributes = []): PrTeammateReviewThread
{
    return PrTeammateReviewThread::factory()->create($attributes + ['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42', 'review_state' => 'changes_requested', 'file_path' => 'app/Billing.php', 'line_number' => 30, 'commented_at' => test()->end->subDays(3)]);
}

function reviewsG3Input(): array
{
    return app(ReviewTuningInput::class)->build(test()->end);
}

it('lists the findings people rated, with the votes and the reasons for a thumbs down, once per person', function () {
    $finding = reviewsG3TuningFinding(['pr_review_comment_id' => PrReviewComment::factory()->create(['pr_review_id' => $this->review->id])->id]);
    $quiet = reviewsG3TuningFinding();
    $jane = User::factory()->withGitHub(1, 'jane')->create();
    PrReviewRating::factory()->down('noise')->create(['pr_review_finding_id' => $finding->id, 'user_id' => $jane->id, 'note' => 'Too picky', 'github_reaction_id' => 77]);
    PrReviewRating::factory()->down('wrong')->create(['pr_review_finding_id' => $finding->id]);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $finding->pr_review_comment_id, 'github_reaction_id' => 77, 'github_user_login' => 'jane', 'content' => '-1']);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $finding->pr_review_comment_id, 'github_user_login' => 'outsider', 'content' => '+1']);

    $ratings = reviewsG3Input()['ratings'];

    expect($ratings)->toHaveCount(1)
        ->and($ratings[0])->toMatchArray(['id' => "finding:{$finding->id}", 'repo' => 'acme/api', 'up' => 1, 'down' => 2, 'reasons' => ['noise' => 1, 'wrong' => 1], 'notes' => ['Too picky']])
        ->and(collect($ratings)->pluck('id'))->not->toContain("finding:{$quiet->id}");
});

it('counts a range of lines and a gap of five lines as raised, and a gap of six as a miss', function (array $finding, int $misses) {
    reviewsG3TuningFinding(['file_path' => 'app/Billing.php', ...$finding]);
    reviewsG3Thread();

    expect(reviewsG3Input()['misses'])->toHaveCount($misses);
})->with([
    'five lines above' => [['line_number' => 25], 0],
    'six lines above' => [['line_number' => 24], 1],
    'a range that starts five lines below' => [['start_line' => 35, 'line_number' => 60], 0],
    'a range that starts six lines below' => [['start_line' => 36, 'line_number' => 60], 1],
]);

it('lists won\'t-fix answers and withdrawn findings, and the proof outcomes of the deep reviews', function () {
    $wontFix = reviewsG3TuningFinding(['resolution_status' => 'wont_fix']);
    $withdrawn = reviewsG3TuningFinding(['resolution_status' => 'withdrawn']);
    reviewsG3TuningFinding(['resolution_status' => 'fixed']);
    PrReviewCandidate::factory()->create(['pr_review_id' => $this->review->id, 'outcome' => 'refuted', 'raised_by' => ['logic', 'tests'], 'created_at' => $this->end->subDays(2)]);
    PrReviewCandidate::factory()->create(['pr_review_id' => $this->review->id, 'outcome' => 'reproduced', 'raised_by' => ['logic'], 'created_at' => $this->end->subDays(2)]);

    $input = reviewsG3Input();

    expect(collect($input['wont_fix'])->pluck('id')->all())->toBe(["finding:{$wontFix->id}"])
        ->and(collect($input['withdrawn'])->pluck('id')->all())->toBe(["finding:{$withdrawn->id}"])
        ->and($input['proof_outcomes']['by_specialist'])->toBe(['logic' => ['refuted' => 1, 'reproduced' => 1], 'tests' => ['refuted' => 1]])
        ->and($input['proof_outcomes']['refuted'])->toHaveCount(1);
});

it('counts the review rounds of each pull request', function () {
    PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'created_at' => $this->end->subDays(4)]);
    PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 7, 'created_at' => $this->end->subDays(4)]);

    expect(reviewsG3Input()['rounds_per_pull_request'])->toBe([['id' => 'pr:acme/api#42', 'rounds' => 2], ['id' => 'pr:acme/api#7', 'rounds' => 1]]);
});

it('finds a miss where a teammate asked for a change on a covered file that no finding raised', function () {
    $thread = reviewsG3Thread();

    expect(collect(reviewsG3Input()['misses'])->pluck('id')->all())->toBe(["miss:{$thread->id}"])
        ->and(reviewsG3Input()['misses'][0])->toMatchArray(['file' => 'app/Billing.php', 'line' => 30, 'pull_request' => 'acme/api#42', 'asked_for_changes' => true]);
});

it('does not count as a miss what a Yak finding raised within a few lines, or a comment that asks for nothing', function () {
    reviewsG3TuningFinding(['file_path' => 'app/Billing.php', 'line_number' => 33]);
    reviewsG3Thread();
    reviewsG3Thread(['review_state' => 'commented', 'body' => 'Nice.', 'file_path' => 'app/Other.php']);

    expect(reviewsG3Input()['misses'])->toBe([]);
});

it('counts a code suggestion as a request for a change', function () {
    $thread = reviewsG3Thread(['review_state' => 'commented', 'body' => "Use this:\n```suggestion\n\$x = 1;\n```", 'file_path' => 'app/Other.php']);

    expect(collect(reviewsG3Input()['misses'])->pluck('id')->all())->toBe(["miss:{$thread->id}"]);
});

it('does not count a comment made before Yak reviewed, a file the filters leave out, or a pull request Yak never reviewed', function () {
    reviewsG3Thread(['commented_at' => $this->end->subDays(20)]);
    reviewsG3Thread(['file_path' => 'vendor/lib/Thing.php']);
    reviewsG3Thread(['pr_number' => 99, 'pr_url' => 'https://github.com/acme/api/pull/99']);

    expect(app(ReviewTuningMisses::class)->between(['acme/api'], $this->end->subWeeks(4), $this->end))->toHaveCount(0);
});

it('only reads the repositories the check works in', function () {
    $other = Repository::factory()->create(['slug' => 'acme/web', 'pr_review_enabled' => true, 'is_active' => true]);
    reviewsG3TuningFinding(['repo' => 'acme/web', 'resolution_status' => 'wont_fix']);
    $kept = reviewsG3TuningFinding(['resolution_status' => 'wont_fix']);

    expect(collect(reviewsG3Input()['wont_fix'])->pluck('id')->all())->toContain("finding:{$kept->id}")->toHaveCount(2);

    app(BuiltInAutomations::class)->exclude(BuiltInAutomation::TunePrReviews, ['acme/web']);

    $input = reviewsG3Input();
    expect($input['repositories'])->toBe(['acme/api'])->and(collect($input['wont_fix'])->pluck('id')->all())->toBe(["finding:{$kept->id}"]);
});

it('leaves out feedback older than four weeks', function () {
    reviewsG3TuningFinding(['resolution_status' => 'wont_fix', 'created_at' => $this->end->subWeeks(5)]);

    expect(reviewsG3Input()['wont_fix'])->toBe([]);
});

it('hands the run the suggestions applied before, with how they did', function () {
    $applied = ReviewTuningSuggestion::factory()->applied(null, $this->end->subWeeks(2))->create(['baseline' => ['downRate' => 40.0, 'votes' => 5, 'misses' => 1]]);

    $row = reviewsG3Input()['applied'][0];

    expect($row)->toMatchArray(['id' => "suggestion:{$applied->id}", 'scope' => 'global', 'verdict' => 'measuring', 'before' => ['downRate' => 40.0, 'votes' => 5, 'misses' => 1]]);
});

it('carries the current deep review settings and the text of the prompts a suggestion may edit', function () {
    $current = reviewsG3Input()['current'];

    expect($current['deep_review']['specialists'])->toHaveKey('logic')
        ->and(array_keys($current['prompts']))->toBe(ReviewTuningInput::PROMPTS)
        ->and($current['prompts']['tasks-review'])->toContain('review');
});

it('says whether a week had any feedback at all', function () {
    $input = app(ReviewTuningInput::class);

    expect($input->hasFeedback($input->build($this->end)))->toBeFalse();

    reviewsG3Thread();

    expect($input->hasFeedback($input->build($this->end)))->toBeTrue();
});

it('measures an applied suggestion four weeks before and after, and waits for the four weeks', function () {
    $now = CarbonImmutable::now();
    $suggestion = ReviewTuningSuggestion::factory()->applied(null, $now->subWeeks(5))->create(['scope' => 'acme/api']);
    $review = PrReview::factory()->create(['repo' => 'acme/api']);
    $make = fn (CarbonImmutable $at) => PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'repo' => 'acme/api', 'created_at' => $at]);
    // Before: three thumbs down and one up, one miss. After: one down and three up, no miss.
    foreach (['down', 'down', 'down', 'up'] as $value) {
        PrReviewRating::factory()->create(['pr_review_finding_id' => $make($now->subWeeks(7))->id, 'value' => $value]);
    }
    foreach (['down', 'up', 'up', 'up'] as $value) {
        PrReviewRating::factory()->create(['pr_review_finding_id' => $make($now->subWeeks(2))->id, 'value' => $value]);
    }
    PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 5, 'pr_url' => 'https://github.com/acme/api/pull/5', 'submitted_at' => $now->subWeeks(8)->subDay()]);
    PrTeammateReviewThread::factory()->create(['repo' => 'acme/api', 'pr_number' => 5, 'pr_url' => 'https://github.com/acme/api/pull/5', 'review_state' => 'changes_requested', 'file_path' => 'app/A.php', 'line_number' => 3, 'commented_at' => $now->subWeeks(8)]);
    $metrics = app(ReviewTuningMetrics::class);

    $outcome = $metrics->outcomeOf($suggestion, ['acme/api'], $now);

    expect($outcome['before'])->toBe(['downRate' => 75.0, 'votes' => 4, 'misses' => 1])
        ->and($outcome['after'])->toBe(['downRate' => 25.0, 'votes' => 4, 'misses' => 0])
        ->and($outcome['verdict'])->toBe('helping')
        ->and($metrics->outcomeOf($suggestion, ['acme/api'], $now->subWeeks(2))['verdict'])->toBe('measuring');
});

it('marks an applied suggestion worse when the thumbs down rate rose and nothing got better', function () {
    $now = CarbonImmutable::now();
    $suggestion = ReviewTuningSuggestion::factory()->applied(null, $now->subWeeks(5))->create(['scope' => 'acme/api', 'baseline' => ['downRate' => 10.0, 'votes' => 10, 'misses' => 0]]);
    $review = PrReview::factory()->create(['repo' => 'acme/api']);
    foreach (['down', 'down', 'up'] as $value) {
        PrReviewRating::factory()->create(['pr_review_finding_id' => PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'repo' => 'acme/api', 'created_at' => $now->subWeeks(2)])->id, 'value' => $value]);
    }

    expect(app(ReviewTuningMetrics::class)->outcomeOf($suggestion, ['acme/api'], $now)['verdict'])->toBe('worse');
});

it('does not measure a suggestion that was not applied', function () {
    expect(app(ReviewTuningMetrics::class)->outcomeOf(ReviewTuningSuggestion::factory()->create(), ['acme/api']))->toBeNull();
});

it('keeps measuring when four weeks changed nothing', function () {
    $suggestion = ReviewTuningSuggestion::factory()->applied(null, now()->toImmutable()->subWeeks(5))->create(['scope' => 'acme/api', 'baseline' => ['downRate' => null, 'votes' => 0, 'misses' => 0]]);

    expect(app(ReviewTuningMetrics::class)->outcomeOf($suggestion, ['acme/api'])['verdict'])->toBe('measuring');
});
