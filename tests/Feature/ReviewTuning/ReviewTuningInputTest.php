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
use App\Services\ReviewTuning\ReviewTuningMisses;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->freezeTime();
    $this->end = CarbonImmutable::now();
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true, 'is_active' => true]);
    $this->review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42', 'created_at' => $this->end->subDays(10), 'submitted_at' => $this->end->subDays(10)]);
});

function tuningFinding(array $attributes = []): PrReviewFinding
{
    return PrReviewFinding::factory()->create($attributes + ['pr_review_id' => test()->review->id, 'repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42', 'created_at' => test()->end->subDays(5)]);
}

function tuningThread(array $attributes = []): PrTeammateReviewThread
{
    return PrTeammateReviewThread::factory()->create($attributes + ['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42', 'review_state' => 'changes_requested', 'file_path' => 'app/Billing.php', 'line_number' => 30, 'commented_at' => test()->end->subDays(3)]);
}

function tuningInput(): array
{
    return app(ReviewTuningInput::class)->build(test()->end);
}

it('lists the findings people rated, with the votes and the reasons for a thumbs down, once per person', function () {
    $finding = tuningFinding(['pr_review_comment_id' => PrReviewComment::factory()->create(['pr_review_id' => $this->review->id])->id]);
    $quiet = tuningFinding();
    $jane = User::factory()->withGitHub(1, 'jane')->create();
    PrReviewRating::factory()->down('noise')->create(['pr_review_finding_id' => $finding->id, 'user_id' => $jane->id, 'note' => 'Too picky', 'github_reaction_id' => 77]);
    PrReviewRating::factory()->down('wrong')->create(['pr_review_finding_id' => $finding->id]);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $finding->pr_review_comment_id, 'github_reaction_id' => 77, 'github_user_login' => 'jane', 'content' => '-1']);
    PrReviewCommentReaction::factory()->create(['pr_review_comment_id' => $finding->pr_review_comment_id, 'github_user_login' => 'outsider', 'content' => '+1']);

    $ratings = tuningInput()['ratings'];

    expect($ratings)->toHaveCount(1)
        ->and($ratings[0])->toMatchArray(['id' => "finding:{$finding->id}", 'repo' => 'acme/api', 'up' => 1, 'down' => 2, 'reasons' => ['noise' => 1, 'wrong' => 1], 'notes' => ['Too picky']])
        ->and(collect($ratings)->pluck('id'))->not->toContain("finding:{$quiet->id}");
});

it('lists won\'t-fix answers and withdrawn findings, and the proof outcomes of the deep reviews', function () {
    $wontFix = tuningFinding(['resolution_status' => 'wont_fix']);
    $withdrawn = tuningFinding(['resolution_status' => 'withdrawn']);
    tuningFinding(['resolution_status' => 'fixed']);
    PrReviewCandidate::factory()->create(['pr_review_id' => $this->review->id, 'outcome' => 'refuted', 'raised_by' => ['logic', 'tests'], 'created_at' => $this->end->subDays(2)]);
    PrReviewCandidate::factory()->create(['pr_review_id' => $this->review->id, 'outcome' => 'reproduced', 'raised_by' => ['logic'], 'created_at' => $this->end->subDays(2)]);

    $input = tuningInput();

    expect(collect($input['wont_fix'])->pluck('id')->all())->toBe(["finding:{$wontFix->id}"])
        ->and(collect($input['withdrawn'])->pluck('id')->all())->toBe(["finding:{$withdrawn->id}"])
        ->and($input['proof_outcomes']['by_specialist'])->toBe(['logic' => ['refuted' => 1, 'reproduced' => 1], 'tests' => ['refuted' => 1]])
        ->and($input['proof_outcomes']['refuted'])->toHaveCount(1);
});

it('counts the review rounds of each pull request', function () {
    PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 42, 'created_at' => $this->end->subDays(4)]);
    PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 7, 'created_at' => $this->end->subDays(4)]);

    expect(tuningInput()['rounds_per_pull_request'])->toBe([['id' => 'pr:acme/api#42', 'rounds' => 2], ['id' => 'pr:acme/api#7', 'rounds' => 1]]);
});

it('finds a miss where a teammate asked for a change on a covered file that no finding raised', function () {
    $thread = tuningThread();

    expect(collect(tuningInput()['misses'])->pluck('id')->all())->toBe(["miss:{$thread->id}"])
        ->and(tuningInput()['misses'][0])->toMatchArray(['file' => 'app/Billing.php', 'line' => 30, 'pull_request' => 'acme/api#42', 'asked_for_changes' => true]);
});

it('does not count as a miss what a Yak finding raised within a few lines, or a comment that asks for nothing', function () {
    tuningFinding(['file_path' => 'app/Billing.php', 'line_number' => 33]);
    tuningThread();
    tuningThread(['review_state' => 'commented', 'body' => 'Nice.', 'file_path' => 'app/Other.php']);

    expect(tuningInput()['misses'])->toBe([]);
});

it('counts a code suggestion as a request for a change', function () {
    $thread = tuningThread(['review_state' => 'commented', 'body' => "Use this:\n```suggestion\n\$x = 1;\n```", 'file_path' => 'app/Other.php']);

    expect(collect(tuningInput()['misses'])->pluck('id')->all())->toBe(["miss:{$thread->id}"]);
});

it('does not count a comment made before Yak reviewed, a file the filters leave out, or a pull request Yak never reviewed', function () {
    tuningThread(['commented_at' => $this->end->subDays(20)]);
    tuningThread(['file_path' => 'vendor/lib/Thing.php']);
    tuningThread(['pr_number' => 99, 'pr_url' => 'https://github.com/acme/api/pull/99']);

    expect(app(ReviewTuningMisses::class)->between(['acme/api'], $this->end->subWeeks(4), $this->end))->toHaveCount(0);
});

it('only reads the repositories the check works in', function () {
    $other = Repository::factory()->create(['slug' => 'acme/web', 'pr_review_enabled' => true, 'is_active' => true]);
    tuningFinding(['repo' => 'acme/web', 'resolution_status' => 'wont_fix']);
    $kept = tuningFinding(['resolution_status' => 'wont_fix']);

    expect(collect(tuningInput()['wont_fix'])->pluck('id')->all())->toContain("finding:{$kept->id}")->toHaveCount(2);

    app(BuiltInAutomations::class)->exclude(BuiltInAutomation::TunePrReviews, ['acme/web']);

    $input = tuningInput();
    expect($input['repositories'])->toBe(['acme/api'])->and(collect($input['wont_fix'])->pluck('id')->all())->toBe(["finding:{$kept->id}"]);
});

it('leaves out feedback older than four weeks', function () {
    tuningFinding(['resolution_status' => 'wont_fix', 'created_at' => $this->end->subWeeks(5)]);

    expect(tuningInput()['wont_fix'])->toBe([]);
});

it('hands the run the suggestions applied before, with how they did', function () {
    $applied = ReviewTuningSuggestion::factory()->applied(null, $this->end->subWeeks(2))->create(['baseline' => ['downRate' => 40.0, 'votes' => 5, 'misses' => 1]]);

    $row = tuningInput()['applied'][0];

    expect($row)->toMatchArray(['id' => "suggestion:{$applied->id}", 'scope' => 'global', 'verdict' => 'measuring', 'before' => ['downRate' => 40.0, 'votes' => 5, 'misses' => 1]]);
});

it('carries the current deep review settings and the text of the prompts a suggestion may edit', function () {
    $current = tuningInput()['current'];

    expect($current['deep_review']['specialists'])->toHaveKey('logic')
        ->and(array_keys($current['prompts']))->toBe(ReviewTuningInput::PROMPTS)
        ->and($current['prompts']['tasks-review'])->toContain('review');
});

it('says whether a week had any feedback at all', function () {
    $input = app(ReviewTuningInput::class);

    expect($input->hasFeedback($input->build($this->end)))->toBeFalse();

    tuningThread();

    expect($input->hasFeedback($input->build($this->end)))->toBeTrue();
});
