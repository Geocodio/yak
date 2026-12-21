<?php

use App\Actions\EnqueuePrReview;
use App\Enums\TaskMode;
use App\Models\PrReview;
use App\Models\YakTask;

function coverageReview(string $commit, array $attributes = [], string $baseRef = 'main'): PrReview
{
    return PrReview::factory()->create([
        'yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review, 'context' => json_encode(['base_ref' => $baseRef])]),
        'pr_url' => 'https://github.com/acme/api/pull/9', 'commit_sha_reviewed' => $commit, 'review_scope' => 'full', ...$attributes,
    ]);
}

function nextRange(string $head = 'head'): array
{
    return app(EnqueuePrReview::class)->unreadRange(['html_url' => 'https://github.com/acme/api/pull/9', 'head' => ['sha' => $head], 'base' => ['ref' => 'main']]);
}

it('reads the whole pull request the first time and the new commits after that', function (): void {
    expect(nextRange())->toBe(['full', null]);
    coverageReview('one');
    expect(nextRange())->toBe(['incremental', 'one']);
    coverageReview('two', ['review_scope' => 'incremental', 'incremental_base_sha' => 'one', 'dismissed_at' => now()]);
    expect(nextRange())->toBe(['incremental', 'two']);
});

it('reads the commits of a deep review that was cut short again', function (string $status, array $range): void {
    coverageReview('one');
    coverageReview('two', ['review_scope' => 'incremental', 'incremental_base_sha' => 'one', 'deep_review' => ['status' => $status]]);

    expect(nextRange())->toBe($range);
})->with([
    ['done', ['incremental', 'two']], ['running', ['incremental', 'two']],
    ['pending', ['incremental', 'one']], ['cancelled', ['incremental', 'one']], ['failed', ['incremental', 'one']],
]);

it('reads the whole pull request again after its base branch changed', function (): void {
    coverageReview('one', baseRef: 'develop');

    expect(nextRange())->toBe(['full', null]);
});

it('reads the same range again when a person asks for a second review of the same commit', function (): void {
    coverageReview('one');
    expect(nextRange('one'))->toBe(['full', null]);
    coverageReview('two', ['review_scope' => 'incremental', 'incremental_base_sha' => 'one']);
    expect(nextRange('two'))->toBe(['incremental', 'one']);
});
