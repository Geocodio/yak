<?php

use App\Enums\TaskMode;
use App\Jobs\DismissYakApprovalJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Jobs\WithdrawApprovalsOnPushJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    linkGitHubPerson();
    configureFakeGitHubApp();
    config()->set('yak.channels.github.webhook_secret', 'secret');
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class]);
    $this->repository = Repository::factory()->create([
        'slug' => 'app',
        'github_full_name' => 'acme/app',
        'github_repo_id' => 555,
        'pr_review_enabled' => true,
    ]);
});

/** @param array<string, mixed> $attributes */
function yakVerdict(string $event, array $attributes = []): PrReview
{
    return PrReview::factory()->create($attributes + [
        'yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review]),
        'repo' => 'acme/app',
        'pr_number' => 7,
        'github_review_id' => 4242,
        'risk_assessment' => ['event' => $event],
    ]);
}

/** The answers of GitHub to each dismissal of review 4242, in order. */
function fakeDismissalGitHub(int ...$statuses): void
{
    $dismissals = Http::sequence();
    foreach ($statuses ?: [200] as $status) {
        $dismissals->push([], $status);
    }

    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/pulls/7/reviews/4242/dismissals' => $dismissals->whenEmpty(Http::response([])),
        'api.github.com/repos/acme/app/pulls/7' => Http::response([]),
        'api.github.com/repos/acme/app/pulls/7/*' => Http::response([]),
        'api.github.com/repos/acme/app/issues/*' => Http::response([]),
        'api.github.com/repos/acme/app/compare/*' => Http::response([]),
    ]);
}

/**
 * @param  array<string, mixed>  $pullRequest  fields that differ from the usual pull request
 * @param  array<string, mixed>  $payload  fields that differ from a push
 */
function deliverPush(string $headSha = 'sha-new', array $pullRequest = [], array $payload = []): void
{
    $payload += [
        'action' => 'synchronize',
        'repository' => ['id' => 555, 'full_name' => 'acme/app'],
        'pull_request' => $pullRequest + [
            'number' => 7,
            'html_url' => 'https://github.com/acme/app/pull/7',
            'title' => 'Change',
            'user' => ['login' => 'dev', 'id' => TEST_GITHUB_PERSON_ID],
            'head' => ['sha' => $headSha, 'ref' => 'feature', 'repo' => ['full_name' => 'acme/app']],
            'base' => ['sha' => 'base-sha', 'ref' => 'main'],
        ],
    ];

    test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk();
}

/** @return list<string> the message of each dismissal of review 4242 */
function dismissalMessages(): array
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/reviews/4242/dismissals'))
        ->map(fn (array $pair): string => (string) $pair[0]['message'])->values()->all();
}

/** @return list<string> the scope of each queued review */
function reviewsQueuedByPush(): array
{
    return YakTask::where('mode', TaskMode::Review)->where('external_id', 'https://github.com/acme/app/pull/7')->where('status', 'pending')->get()
        ->map(fn (YakTask $task): string => json_decode((string) $task->context, true)['review_scope'])->all();
}

it('dismisses the standing approval on a push and queues one review for the head', function () {
    fakeDismissalGitHub();
    $approval = yakVerdict('APPROVE', ['commit_sha_reviewed' => 'sha-old']);

    deliverPush();
    deliverPush();

    expect(dismissalMessages())->toBe(['New commits since Yak approved. Reviewing again.'])
        ->and($approval->fresh()->dismissed_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and(reviewsQueuedByPush())->toBe(['incremental']);
    Queue::assertNotPushed(DismissYakApprovalJob::class);
});

it('does nothing without a standing approval', function (string $event, array $attributes) {
    yakVerdict($event, $attributes);

    deliverPush();

    expect(reviewsQueuedByPush())->toBe([]);
    Http::assertNothingSent();
})->with([
    'the review was a comment' => ['COMMENT', []],
    'the approval is already dismissed' => fn () => ['APPROVE', ['dismissed_at' => now()]],
]);

it('dismisses an older approval behind a newer comment, and tries again when GitHub refuses', function () {
    fakeDismissalGitHub(422, 200);
    $approval = yakVerdict('APPROVE');
    yakVerdict('COMMENT', ['github_review_id' => 5151]);

    deliverPush('sha-one');

    expect($approval->fresh()->dismissed_at)->toBeNull()
        ->and(reviewsQueuedByPush())->toHaveCount(1);
    Queue::assertPushed(DismissYakApprovalJob::class, fn (DismissYakApprovalJob $job): bool => $job->prReviewId === $approval->id && $job->delay !== null);

    deliverPush('sha-two');

    expect($approval->fresh()->dismissed_at)->not->toBeNull();
});

it('dismisses the approval but queues no review when the pull request is not reviewed', function (bool $isActive, bool $isDraft) {
    fakeDismissalGitHub();
    $this->repository->update(['is_active' => $isActive]);
    $approval = yakVerdict('APPROVE');

    deliverPush(pullRequest: ['draft' => $isDraft]);

    expect($approval->fresh()->dismissed_at)->not->toBeNull()
        ->and(dismissalMessages())->toHaveCount(1)
        ->and(reviewsQueuedByPush())->toBe([]);
})->with([
    'inactive repository' => [false, false],
    'draft' => [true, true],
]);

it('withdraws the approval on an edit only when the base branch changed', function (array $changes, bool $isWithdrawn) {
    fakeDismissalGitHub();
    $approval = yakVerdict('APPROVE');

    deliverPush('sha-old', payload: ['action' => 'edited', 'changes' => $changes]);

    expect($approval->fresh()->dismissed_at !== null)->toBe($isWithdrawn)
        ->and(reviewsQueuedByPush())->toHaveCount($isWithdrawn ? 1 : 0);
})->with([
    'base changed' => [['base' => ['ref' => ['from' => 'side']]], true],
    'title changed' => [['title' => ['from' => 'Old']], false],
]);
