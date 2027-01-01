<?php

use App\Actions\EnqueuePrReview;
use App\Enums\TaskMode;
use App\Models\PrReview;
use App\Models\YakTask;

function reviewsG2Covered(string $commit, array $attributes = [], string $baseRef = 'main'): PrReview
{
    return PrReview::factory()->create([
        'yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review, 'context' => json_encode(['base_ref' => $baseRef])]),
        'pr_url' => 'https://github.com/acme/api/pull/9', 'commit_sha_reviewed' => $commit, 'review_scope' => 'full', ...$attributes,
    ]);
}

function reviewsG2NextRange(string $head = 'head'): array
{
    return app(EnqueuePrReview::class)->unreadRange(['html_url' => 'https://github.com/acme/api/pull/9', 'head' => ['sha' => $head], 'base' => ['ref' => 'main']]);
}

it('reads the whole pull request first, then the new commits, and the same range for a second review', function (): void {
    expect(reviewsG2NextRange())->toBe(['full', null]);

    reviewsG2Covered('one');
    expect(reviewsG2NextRange())->toBe(['incremental', 'one'])
        ->and(reviewsG2NextRange('one'))->toBe(['full', null]);

    reviewsG2Covered('two', ['review_scope' => 'incremental', 'incremental_base_sha' => 'one', 'dismissed_at' => now()]);
    expect(reviewsG2NextRange())->toBe(['incremental', 'two'])
        ->and(reviewsG2NextRange('two'))->toBe(['incremental', 'one']);
});

it('reads the commits of a deep review that is not done again', function (): void {
    reviewsG2Covered('one');
    $second = reviewsG2Covered('two', ['review_scope' => 'incremental', 'incremental_base_sha' => 'one']);

    foreach (['done' => 'two', 'running' => 'one', 'pending' => 'one', 'cancelled' => 'one', 'failed' => 'one'] as $status => $from) {
        $second->update(['deep_review' => ['status' => $status]]);

        expect(reviewsG2NextRange())->toBe(['incremental', $from]);
    }
});

it('reads the whole pull request again after its base branch changed', function (): void {
    reviewsG2Covered('one', baseRef: 'develop');

    expect(reviewsG2NextRange())->toBe(['full', null]);
});
