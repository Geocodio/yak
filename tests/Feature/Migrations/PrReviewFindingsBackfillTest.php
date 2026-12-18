<?php

use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;

it('turns the inline comments of reviews without finding rows into inline findings, once', function () {
    $first = PrReview::factory()->create(['pr_url' => 'https://github.com/acme/api/pull/42', 'repo' => 'acme/api', 'pr_number' => 42]);
    $second = PrReview::factory()->create(['pr_url' => 'https://github.com/acme/api/pull/42', 'repo' => 'acme/api', 'pr_number' => 42]);
    $open = PrReviewComment::factory()->create(['pr_review_id' => $first->id, 'severity' => 'must_fix']);
    $fixed = PrReviewComment::factory()->create(['pr_review_id' => $second->id, 'severity' => 'should_fix', 'resolution_status' => 'fixed']);

    $already = PrReview::factory()->create(['pr_url' => 'https://github.com/acme/api/pull/43', 'repo' => 'acme/api', 'pr_number' => 43]);
    PrReviewComment::factory()->create(['pr_review_id' => $already->id]);
    PrReviewFinding::factory()->create(['pr_review_id' => $already->id, 'pr_url' => $already->pr_url]);

    $migration = require database_path('migrations/2027_01_02_000006_backfill_pr_review_findings_from_comments.php');
    $migration->up();
    $migration->up();

    $backfilled = PrReviewFinding::query()->where('pr_url', 'https://github.com/acme/api/pull/42')->orderBy('id')->get();

    expect($backfilled)->toHaveCount(2)
        ->and($backfilled->pluck('pr_review_comment_id')->all())->toBe([$open->id, $fixed->id])
        ->and($backfilled->pluck('round')->all())->toBe([1, 2])
        ->and($backfilled->pluck('severity')->all())->toBe(['must_fix', 'should_fix'])
        ->and($backfilled->pluck('resolution_status')->all())->toBe([null, 'fixed'])
        ->and($backfilled->pluck('placement')->unique()->all())->toBe(['inline'])
        ->and(PrReviewFinding::query()->where('pr_review_id', $already->id)->count())->toBe(1);
});

it('rolls the resolution status back to the old enum with won\'t-fix rows present', function () {
    $wontFix = PrReviewComment::factory()->create(['resolution_status' => 'wont_fix']);
    $fixed = PrReviewComment::factory()->create(['resolution_status' => 'fixed']);
    $migration = require database_path('migrations/2027_01_02_000001_widen_resolution_status_on_pr_review_comments.php');

    $migration->down();

    expect($wontFix->refresh()->resolution_status)->toBe('still_outstanding')
        ->and($fixed->refresh()->resolution_status)->toBe('fixed');

    $migration->up();
});
