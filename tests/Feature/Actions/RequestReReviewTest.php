<?php

use App\Actions\RequestReReview;
use App\Enums\TaskMode;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    linkGitHubPerson();

    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);

    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 12345);
});

function makeReviewTask(array $overrides = []): YakTask
{
    Repository::factory()->create([
        'slug' => 'acme/api',
        'is_active' => true,
        'pr_review_enabled' => true,
        'git_url' => 'https://github.com/acme/api.git',
        ...($overrides['repo'] ?? []),
    ]);

    return YakTask::factory()->create([
        'mode' => TaskMode::Review,
        'repo' => 'acme/api',
        'pr_url' => 'https://github.com/acme/api/pull/77',
        'external_id' => 'https://github.com/acme/api/pull/77',
        'context' => json_encode([
            'pr_number' => 77,
            'head_sha' => 'old-sha',
            'base_sha' => 'base-sha',
            'review_scope' => 'full',
            'incremental_base_sha' => null,
        ]),
        ...($overrides['task'] ?? []),
    ]);
}

function fakeOpenPr(array $overrides = []): void
{
    $pr = array_replace_recursive([
        'html_url' => 'https://github.com/acme/api/pull/77',
        'number' => 77,
        'title' => 'Some PR',
        'body' => '',
        'state' => 'open',
        'draft' => false,
        'user' => ['login' => 'alex', 'id' => TEST_GITHUB_PERSON_ID],
        'head' => ['ref' => 'feat/x', 'sha' => 'new-head-sha', 'repo' => ['full_name' => 'acme/api']],
        'base' => ['ref' => 'main', 'sha' => 'base-sha'],
    ], $overrides);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        'api.github.com/repos/acme/api/pulls/77' => Http::response($pr),
    ]);
}

it('dispatches an incremental review when a prior review exists, then redirects to the new task', function () {
    $task = makeReviewTask();

    PrReview::create([
        'yak_task_id' => $task->id,
        'repo' => 'acme/api',
        'pr_number' => 77,
        'pr_url' => 'https://github.com/acme/api/pull/77',
        'commit_sha_reviewed' => 'previously-reviewed-sha',
        'review_scope' => 'full',
        'summary' => 's', 'verdict' => 'Approve',
        'submitted_at' => now(),
    ]);

    fakeOpenPr();

    $outcome = app(RequestReReview::class)($task);

    expect($outcome->isError)->toBeFalse()->and($outcome->sentence)->toBe('Re-review requested. A fresh review is now running for this PR -- this page updates live as it progresses.');

    $new = YakTask::query()
        ->where('mode', TaskMode::Review)
        ->where('id', '!=', $task->id)
        ->latest('id')
        ->first();

    expect($new)->not->toBeNull();
    $ctx = json_decode((string) $new->context, true);
    expect($ctx['head_sha'])->toBe('new-head-sha')
        ->and($ctx['review_scope'])->toBe('incremental')
        ->and($ctx['incremental_base_sha'])->toBe('previously-reviewed-sha');
});

it('falls back to a full review when no prior review is on file', function () {
    $task = makeReviewTask();
    fakeOpenPr();

    app(RequestReReview::class)($task);

    $new = YakTask::query()
        ->where('mode', TaskMode::Review)
        ->where('id', '!=', $task->id)
        ->latest('id')
        ->first();

    expect($new)->not->toBeNull();
    $ctx = json_decode((string) $new->context, true);
    expect($ctx['review_scope'])->toBe('full')
        ->and($ctx['incremental_base_sha'])->toBeNull();
});

it('redirects to the existing in-flight task when a review for the same head SHA is already queued', function () {
    $task = makeReviewTask();
    fakeOpenPr();

    $existing = YakTask::factory()->create([
        'mode' => TaskMode::Review,
        'repo' => 'acme/api',
        'pr_url' => 'https://github.com/acme/api/pull/77',
        'external_id' => 'https://github.com/acme/api/pull/77',
        'status' => 'pending',
        'context' => json_encode(['pr_number' => 77, 'head_sha' => 'new-head-sha']),
    ]);

    $outcome = app(RequestReReview::class)($task);

    expect($outcome->isError)->toBeTrue()->and($outcome->task->is($existing))->toBeTrue()->and($outcome->sentence)->toBe("A re-review for this PR is already in progress. Showing the run that's already underway.");

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(2);
});

it('bails to the original task page for closed PRs', function () {
    $task = makeReviewTask();
    fakeOpenPr(['state' => 'closed']);

    $outcome = app(RequestReReview::class)($task);

    expect($outcome->isError)->toBeTrue()->and($outcome->task->is($task))->toBeTrue()->and($outcome->sentence)->toBe("This pull request isn't open for review (it may be closed, merged, or in draft), so there's nothing to re-review.");

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
});

it('bails to the original task page for draft PRs', function () {
    $task = makeReviewTask();
    fakeOpenPr(['draft' => true]);

    $outcome = app(RequestReReview::class)($task);

    expect($outcome->isError)->toBeTrue()->and($outcome->task->is($task))->toBeTrue()->and($outcome->sentence)->toBe("This pull request isn't open for review (it may be closed, merged, or in draft), so there's nothing to re-review.");

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
});

it('requests a review from a task that opened the PR', function () {
    Repository::factory()->create([
        'slug' => 'acme/api',
        'is_active' => true,
        'pr_review_enabled' => true,
        'git_url' => 'https://github.com/acme/api.git',
    ]);

    $task = YakTask::factory()->create([
        'mode' => TaskMode::Fix,
        'repo' => 'acme/api',
        'pr_url' => 'https://github.com/acme/api/pull/77',
        'pr_number' => 77,
    ]);

    fakeOpenPr(['user' => ['login' => 'yak-bot[bot]']]);

    $outcome = app(RequestReReview::class)($task);

    expect($outcome->isError)->toBeFalse()->and($outcome->sentence)->toBe('Review requested. Yak is now reviewing this PR -- this page updates live as it progresses.');

    $review = YakTask::where('mode', TaskMode::Review)->sole();
    $ctx = json_decode((string) $review->context, true);

    expect($review->pr_url)->toBe('https://github.com/acme/api/pull/77')
        ->and($ctx['review_scope'])->toBe('full');
});

it('404s on tasks without a PR', function () {
    $task = YakTask::factory()->create([
        'mode' => TaskMode::Fix,
        'pr_url' => null,
    ]);

    expect(fn () => app(RequestReReview::class)($task))->toThrow(HttpException::class);
});

it('404s when the repo has pr review disabled', function () {
    $task = makeReviewTask(['repo' => ['pr_review_enabled' => false]]);

    expect(fn () => app(RequestReReview::class)($task))->toThrow(HttpException::class);
});
