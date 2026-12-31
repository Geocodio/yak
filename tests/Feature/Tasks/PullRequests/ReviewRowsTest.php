<?php

use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\PrReviewComment;
use App\Models\PrReviewCommentReaction;

it('keeps the relations and casts of a review, its candidates, comments and reactions', function () {
    $review = PrReview::factory()->create(['review_scope' => 'full']);
    $candidate = PrReviewCandidate::factory()->for($review, 'review')->create(['raised_by' => ['logic', 'security']]);
    $comment = PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'is_suggestion' => true, 'resolution_status' => 'fixed', 'resolved_in_review_id' => $review->id, 'resolution_reply_github_id' => 9876543]);
    $reaction = PrReviewCommentReaction::create(['pr_review_comment_id' => $comment->id, 'github_reaction_id' => 123, 'github_user_login' => 'maria', 'github_user_id' => 5, 'content' => '+1', 'reacted_at' => now()]);

    expect($review->task)->not->toBeNull()
        ->and($review->candidates)->toHaveCount(1)
        ->and($candidate->fresh())->raised_by->toBe(['logic', 'security'])
        ->and($candidate->review->id)->toBe($review->id)
        ->and($comment->fresh())->is_suggestion->toBeTrue()->resolution_status->toBe('fixed')->resolved_in_review_id->toBe($review->id)->resolution_reply_github_id->toBe(9876543)
        ->and($comment->review->id)->toBe($review->id)
        ->and($reaction->comment->id)->toBe($comment->id);
});
