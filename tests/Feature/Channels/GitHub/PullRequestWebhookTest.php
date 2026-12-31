<?php

use App\Actions\EnqueuePrReview;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\RunYakReviewJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Jobs\WithdrawApprovalsOnPushJob;
use App\Models\PrReview;
use App\Models\PrReviewSkip;
use App\Models\Repository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    linkGitHubPerson();
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]']);
    (new ChannelServiceProvider(app()))->boot();
    Bus::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
});

function reviewableRepository(array $attributes = []): Repository
{
    return Repository::factory()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true, ...$attributes]);
}

/** @return array<string, mixed> */
function reviewablePullRequest(int $number = 1, array $overrides = []): array
{
    return array_replace_recursive([
        'html_url' => "https://github.com/acme/api/pull/{$number}",
        'number' => $number, 'title' => '', 'body' => '', 'draft' => false,
        'user' => ['login' => 'alex', 'id' => TEST_GITHUB_PERSON_ID],
        'head' => ['ref' => 'x', 'sha' => 'head-sha', 'repo' => ['full_name' => 'acme/api']],
        'base' => ['ref' => 'main', 'sha' => 'b'],
    ], $overrides);
}

/** @param array<string, mixed> $extra */
function deliverPullRequest(string $action, array $pullRequest, array $extra = [], string $url = '/webhooks/github', ?string $signature = null): TestResponse
{
    $payload = ['action' => $action, 'pull_request' => $pullRequest, 'repository' => ['full_name' => 'acme/api'], ...$extra];

    return test()->postJson($url, $payload, array_filter([
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => $signature ?? 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret'),
    ]));
}

function priorReview(int $number, string $sha): void
{
    $url = "https://github.com/acme/api/pull/{$number}";
    $task = YakTask::factory()->success()->create(['mode' => TaskMode::Review, 'repo' => 'acme/api', 'external_id' => $url, 'pr_url' => $url]);
    PrReview::factory()->create(['yak_task_id' => $task->id, 'pr_url' => $url, 'commit_sha_reviewed' => $sha]);
}

it('refuses a delivery without a valid signature and does nothing with it', function (string $url, string $signature): void {
    reviewableRepository();

    deliverPullRequest('opened', reviewablePullRequest(), url: $url, signature: $signature)->assertForbidden();

    expect(YakTask::count())->toBe(0)
        ->and(Cache::get('webhook-signature-failures:github'))->toBe(1);
    Bus::assertNotDispatched(ProcessWebhookJob::class);
})->with(['/webhooks/github', '/webhooks/ci/github'])->with([
    'no header' => [''],
    'another secret' => ['sha256=' . hash_hmac('sha256', '{}', 'other')],
    'the signature of another body' => ['sha256=' . hash_hmac('sha256', '{}', 'secret')],
]);

it('queues a full review of a pull request that opens or becomes ready', function (string $action, string $url): void {
    reviewableRepository();

    deliverPullRequest($action, reviewablePullRequest(), url: $url)->assertOk();

    $context = json_decode((string) YakTask::where('mode', TaskMode::Review)->sole()->context, true);
    expect($context['review_scope'])->toBe('full')->and($context['incremental_base_sha'])->toBeNull();
})->with([
    ['opened', '/webhooks/github'],
    ['opened', '/webhooks/ci/github'],
    ['ready_for_review', '/webhooks/github'],
    ['reopened', '/webhooks/github'],
]);

it('queues one review when GitHub delivers the same event twice', function (string $action, array $extra): void {
    reviewableRepository();

    deliverPullRequest($action, reviewablePullRequest(), $extra)->assertOk();
    deliverPullRequest($action, reviewablePullRequest(), $extra)->assertOk();

    expect(YakTask::where('mode', TaskMode::Review)->count())->toBe(1);
    Bus::assertDispatchedTimes(RunYakReviewJob::class, 1);
})->with([
    'opened' => ['opened', []],
    'review requested' => ['review_requested', ['requested_reviewer' => ['login' => 'yak-bot[bot]']]],
]);

it('queues no review', function (array $repository, array $pullRequest, string $action, array $extra): void {
    reviewableRepository($repository);

    deliverPullRequest($action, reviewablePullRequest(overrides: $pullRequest), $extra)->assertOk();

    expect(YakTask::count())->toBe(0);
})->with([
    'reviews off' => [['pr_review_enabled' => false], [], 'opened', []],
    'another reviewer requested' => [[], [], 'review_requested', ['requested_reviewer' => ['login' => 'some-human']]],
]);

it('does not review again on new commits', function (): void {
    reviewableRepository();
    priorReview(20, 'old-sha');

    deliverPullRequest('synchronize', reviewablePullRequest(20))->assertOk();

    expect(YakTask::count())->toBe(1);
});

it('reviews the new commits when Yak is requested again', function (): void {
    reviewableRepository();
    priorReview(22, 'old-sha');

    deliverPullRequest('review_requested', reviewablePullRequest(22), ['requested_reviewer' => ['login' => 'yak-bot[bot]']])->assertOk();

    $context = json_decode((string) YakTask::query()->latest('id')->first()->context, true);
    expect($context['review_scope'])->toBe('incremental')->and($context['incremental_base_sha'])->toBe('old-sha');
});

it('reviews the whole pull request when Yak is requested and has read none of it', function (): void {
    reviewableRepository();

    deliverPullRequest('review_requested', reviewablePullRequest(23), ['requested_reviewer' => ['login' => 'yak-bot[bot]']])->assertOk();

    $context = json_decode((string) YakTask::sole()->context, true);
    expect($context['review_scope'])->toBe('full')->and($context['incremental_base_sha'])->toBeNull();
});

it('reviews a pull request of Yak itself unless self review is off, and records why not', function (): void {
    reviewableRepository();
    $byYak = ['user' => ['login' => 'yak-bot[bot]']];

    deliverPullRequest('opened', reviewablePullRequest(2, $byYak))->assertOk();
    expect(YakTask::sole()->pr_url)->toBe('https://github.com/acme/api/pull/2');

    config()->set('yak.pr_review.self_review_enabled', false);
    deliverPullRequest('opened', reviewablePullRequest(3, $byYak))->assertOk();

    $skip = PrReviewSkip::sole();
    expect($skip->pr_url)->toBe('https://github.com/acme/api/pull/3')
        ->and($skip->repo)->toBe('acme/api')
        ->and($skip->pr_number)->toBe(3)
        ->and($skip->head_sha)->toBe('head-sha')
        ->and($skip->code)->toBe('yak_authored_self_review_off')
        ->and($skip->reason)->toBe('Yak-authored, checking its own is off')
        ->and(YakTask::count())->toBe(1);
});

it('keeps one skip record per pull request with the latest reason, and clears it on review', function (): void {
    reviewableRepository();

    deliverPullRequest('opened', reviewablePullRequest(8, ['draft' => true]))->assertOk();
    expect(PrReviewSkip::sole()->code)->toBe('draft')->and(YakTask::count())->toBe(0);

    deliverPullRequest('opened', reviewablePullRequest(8, ['head' => ['repo' => ['full_name' => 'someone/api']]]))->assertOk();
    expect(PrReviewSkip::sole()->code)->toBe('fork')->and(YakTask::count())->toBe(0);

    deliverPullRequest('ready_for_review', reviewablePullRequest(8))->assertOk();
    expect(PrReviewSkip::count())->toBe(0)->and(YakTask::count())->toBe(1);
});

it('holds a review while the repository is being set up and runs it afterwards', function (): void {
    $repository = Repository::factory()->pendingSetup()->create(['slug' => 'acme/api', 'is_active' => true, 'pr_review_enabled' => true]);

    deliverPullRequest('opened', reviewablePullRequest())->assertOk();

    expect(YakTask::sole()->status)->toBe(TaskStatus::Pending);
    Bus::assertNotDispatched(RunYakReviewJob::class);

    $repository->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl-acme-api/ready']);
    app(EnqueuePrReview::class)->releaseHeld($repository);

    Bus::assertDispatchedTimes(RunYakReviewJob::class, 1);
});

it('records the commit range and a long multibyte description on the review task', function (): void {
    $repository = reviewableRepository();
    $repository->setApproval(2, 'shadow', null);
    $body = str_repeat('🚀 更新 ünïcödé ', 3000);

    $task = app(EnqueuePrReview::class)($repository, reviewablePullRequest(23, ['body' => $body]), 'incremental', 'old-sha');

    $context = json_decode((string) $task?->fresh()?->context, true);
    expect(strlen((string) $task?->fresh()?->context))->toBeGreaterThan(65535)
        ->and($context['body'])->toBe($body)
        ->and($context['review_scope'])->toBe('incremental')
        ->and($context['incremental_base_sha'])->toBe('old-sha')
        ->and($context['author'])->toBe('alex')
        ->and($context['base_ref'])->toBe('main');
});
