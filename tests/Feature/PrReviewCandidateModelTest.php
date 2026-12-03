<?php

use App\Models\PrReview;
use App\Models\PrReviewCandidate;

it('a candidate belongs to a review and casts raised_by', function () {
    $review = PrReview::factory()->create();

    $candidate = PrReviewCandidate::factory()->for($review, 'review')->create(['raised_by' => ['logic', 'security']]);

    expect($candidate->fresh()->review->id)->toBe($review->id)
        ->and($candidate->fresh()->raised_by)->toBe(['logic', 'security'])
        ->and($review->candidates)->toHaveCount(1);
});

it('has outcome states on the factory', function () {
    expect(PrReviewCandidate::factory()->reproduced()->make()->outcome)->toBe('reproduced')
        ->and(PrReviewCandidate::factory()->refuted()->make()->outcome)->toBe('refuted')
        ->and(PrReviewCandidate::factory()->unproven()->make()->outcome)->toBe('unproven');
});
