<?php

use App\Events\PullRequestsChanged;
use App\Http\Resources\ReviewListData;
use App\Jobs\Reviews\SyncRepositoryPullRequestsJob;
use App\Models\GitHubInstallationToken;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\User;
use App\Providers\ChannelServiceProvider;
use App\Services\Reviews\PullRequestSync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config([
        'yak.channels.github.installation_id' => 1,
        'yak.channels.github.app_id' => '1',
        'yak.channels.github.private_key' => 'key',
        'yak.channels.github.webhook_secret' => 'secret',
        'yak.channels.github.app_bot_login_override' => 'yak[bot]',
    ]);
    GitHubInstallationToken::create(['installation_id' => 1, 'token' => 'token', 'expires_at' => now()->addHour()]);
    $this->repository = Repository::factory()->create(['slug' => 'api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => false]);
    $this->me = User::factory()->withGitHub(1, 'robin')->create();
    (new ChannelServiceProvider(app()))->boot();
    Event::fake([PullRequestsChanged::class]);
    $this->duringRead = fn () => null;
    $this->errors = [];
    // The other handlers of these deliveries read from GitHub too.
    Http::fake(['api.github.com/repos/*' => Http::response([]), 'api.github.com/graphql' => function () {
        (test()->duringRead)();

        return Http::response(['data' => ['repository' => [
            'pullRequest' => test()->node,
            'pullRequests' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => array_filter([test()->node])],
        ]], ...test()->errors]);
    }]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function githubPullRequestNode(array $overrides = []): array
{
    return [
        'number' => 7, 'title' => 'ENG-12: Remind people', 'url' => 'https://github.com/acme/api/pull/7', 'state' => 'OPEN', 'isDraft' => false,
        'isCrossRepository' => false, 'headRefName' => 'robin/eng-13-remind', 'headRefOid' => 'head', 'baseRefName' => 'main',
        'additions' => 8, 'deletions' => 1, 'changedFiles' => 2, 'body' => 'Fixes ENG-14', 'createdAt' => '2026-01-01T00:00:00Z', 'updatedAt' => '2026-01-02T00:00:00Z',
        'author' => ['login' => 'noor'],
        'commits' => ['totalCount' => 3, 'nodes' => [['commit' => ['statusCheckRollup' => ['state' => 'SUCCESS']]]]],
        'reviewRequests' => ['nodes' => [['requestedReviewer' => ['login' => 'Robin']]]],
        'assignees' => ['nodes' => []],
        'reviews' => ['nodes' => []],
        ...$overrides,
    ];
}

/** @param array<string, mixed> $node */
function answerWithPullRequestNode(array $node): void
{
    test()->node = $node;
}

/** @param array<string, mixed> $payload */
function deliverPullRequestEvent(string $event, array $payload): void
{
    $body = (string) json_encode(['repository' => ['full_name' => 'acme/api'], 'installation' => ['id' => 1], ...$payload]);

    test()->call('POST', '/webhooks/github', content: $body, server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GITHUB_EVENT' => $event,
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, 'secret'),
    ])->assertSuccessful();
}

it('fills the list with the open pull requests and closes the ones that are gone', function (): void {
    $gone = PullRequest::factory()->create(['repo' => 'api', 'number' => 3]);
    answerWithPullRequestNode(githubPullRequestNode());

    $this->artisan('yak:sync-pull-requests')->assertSuccessful();

    expect(PullRequest::query()->where('number', 7)->sole())->toMatchArray([
        'repo' => 'api', 'author_login' => 'noor', 'checks' => 'passing', 'requested_reviewers' => ['robin'], 'linear_issues' => ['ENG-12', 'ENG-13', 'ENG-14'],
    ])
        ->and($gone->refresh()->state)->toBe('closed')
        ->and($this->repository->refresh()->pull_requests_synced_at)->not->toBeNull();
});

it('leaves a fork out', function (): void {
    answerWithPullRequestNode(githubPullRequestNode(['isCrossRepository' => true]));

    app(PullRequestSync::class)->syncRepository($this->repository);

    expect(PullRequest::query()->count())->toBe(0);
});

it('follows the webhooks in the list and the number', function (): void {
    $steps = [
        ['pull_request', ['action' => 'opened'], ['reviewRequests' => ['nodes' => []]], 0, 'open'],
        ['pull_request', ['action' => 'review_requested'], [], 1, 'open'],
        ['pull_request_review', ['action' => 'submitted'], ['reviewRequests' => ['nodes' => []], 'reviews' => ['nodes' => [['state' => 'COMMENTED', 'author' => ['login' => 'robin'], 'commit' => ['oid' => 'head'], 'submittedAt' => null]]]], 0, 'open'],
        ['pull_request', ['action' => 'synchronize'], ['reviewRequests' => ['nodes' => []], 'headRefOid' => 'next', 'commits' => ['totalCount' => 4, 'nodes' => []], 'reviews' => ['nodes' => [['state' => 'COMMENTED', 'author' => ['login' => 'robin'], 'commit' => ['oid' => 'head'], 'submittedAt' => null]]]], 1, 'open'],
        ['pull_request', ['action' => 'closed'], ['state' => 'CLOSED'], 0, 'closed'],
        ['pull_request', ['action' => 'closed'], ['state' => 'MERGED'], 0, 'merged'],
    ];

    foreach ($steps as [$event, $payload, $node, $count, $state]) {
        answerWithPullRequestNode(githubPullRequestNode($node));
        deliverPullRequestEvent($event, [...$payload, 'pull_request' => ['number' => 7, 'html_url' => 'https://github.com/acme/api/pull/7', 'head' => ['sha' => 'head', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main']]]);

        expect([PullRequest::query()->sole()->state, ReviewListData::countFor($this->me)])->toBe([$state, $count]);

        if ($payload['action'] === 'synchronize') {
            expect(ReviewListData::for($this->me)['rows'][0]['since'])->toBe('1 new commit since your review');
        }
    }

    Event::assertDispatched(fn (PullRequestsChanged $event): bool => in_array('reviewCount', $event->props, true));
});

it('keeps an approval that GitHub dismissed, so new commits do not bring the pull request back', function (): void {
    $review = fn (string $state): array => ['reviews' => ['nodes' => [['state' => $state, 'author' => ['login' => 'robin'], 'commit' => ['oid' => 'head'], 'submittedAt' => null]]], 'reviewRequests' => ['nodes' => []]];
    answerWithPullRequestNode(githubPullRequestNode($review('APPROVED')));
    app(PullRequestSync::class)->sync($this->repository, 7);
    answerWithPullRequestNode(githubPullRequestNode([...$review('DISMISSED'), 'headRefOid' => 'next']));
    app(PullRequestSync::class)->sync($this->repository, 7);

    expect(PullRequest::query()->sole()->isWaitingFor('robin', 'yak'))->toBeFalse();
});

it('keeps an approval when a comment on a later commit follows it, and counts new commits from that comment', function (string $approval): void {
    $review = fn (string $state, string $sha): array => ['state' => $state, 'author' => ['login' => 'robin'], 'commit' => ['oid' => $sha], 'submittedAt' => null];
    answerWithPullRequestNode(githubPullRequestNode(['headRefOid' => 'first', 'reviewRequests' => ['nodes' => []], 'reviews' => ['nodes' => [$review('APPROVED', 'first')]]]));
    app(PullRequestSync::class)->sync($this->repository, 7);

    foreach ([$approval, 'DISMISSED'] as $state) {
        answerWithPullRequestNode(githubPullRequestNode(['headRefOid' => 'next', 'reviewRequests' => ['nodes' => []], 'reviews' => ['nodes' => [$review($state, 'first'), $review('COMMENTED', 'next')]]]));
        app(PullRequestSync::class)->sync($this->repository, 7);

        expect(PullRequest::query()->sole()->reviewOf('robin'))->toMatchArray(['state' => 'approved', 'commitSha' => 'next', 'dismissed' => $state === 'DISMISSED'])
            ->and(PullRequest::query()->sole()->hasNewCommitsSince('robin'))->toBeFalse();
    }
})->with(['APPROVED', 'DISMISSED']);

it('keeps the commit count of an approval when a comment on the approved commit arrives after a push', function (): void {
    $review = fn (string $state): array => ['state' => $state, 'author' => ['login' => 'robin'], 'commit' => ['oid' => 'first'], 'submittedAt' => null];
    answerWithPullRequestNode(githubPullRequestNode(['headRefOid' => 'first', 'reviewRequests' => ['nodes' => []], 'reviews' => ['nodes' => [$review('APPROVED')]]]));
    app(PullRequestSync::class)->sync($this->repository, 7);
    $approved = PullRequest::query()->sole()->reviewOf('robin')['commits'];
    answerWithPullRequestNode(githubPullRequestNode(['headRefOid' => 'next', 'reviewRequests' => ['nodes' => []], 'reviews' => ['nodes' => [$review('APPROVED'), $review('COMMENTED')]]]));
    app(PullRequestSync::class)->sync($this->repository, 7);

    expect($approved)->not->toBeNull()
        ->and(PullRequest::query()->sole()->reviewOf('robin'))->toMatchArray(['commitSha' => 'first', 'commits' => $approved]);
});

it('keeps the pull requests of a deactivated repository fresh', function (): void {
    $this->repository->update(['is_active' => false]);
    PullRequest::factory()->create(['repo' => 'api', 'number' => 7, 'github_updated_at' => '2026-01-01T00:00:00Z']);
    answerWithPullRequestNode(githubPullRequestNode(['state' => 'MERGED']));

    deliverPullRequestEvent('pull_request', ['action' => 'closed', 'pull_request' => ['number' => 7, 'html_url' => 'https://github.com/acme/api/pull/7', 'head' => ['sha' => 'head', 'repo' => ['full_name' => 'acme/api']], 'base' => ['ref' => 'main']]]);

    expect(PullRequest::query()->sole()->state)->toBe('merged');
});

it('keeps a pull request open that was stored while the list was read', function (): void {
    answerWithPullRequestNode([]);
    $this->duringRead = fn () => PullRequest::factory()->create(['repo' => 'api', 'number' => 9]);

    app(PullRequestSync::class)->syncRepository($this->repository);

    expect(PullRequest::query()->sole()->state)->toBe('open');
});

it('keeps what a newer read stored when a slower one answers late', function (): void {
    answerWithPullRequestNode(githubPullRequestNode(['state' => 'MERGED', 'updatedAt' => '2026-01-03T00:00:00Z']));
    app(PullRequestSync::class)->sync($this->repository, 7);
    answerWithPullRequestNode(githubPullRequestNode());
    app(PullRequestSync::class)->sync($this->repository, 7);

    expect(PullRequest::query()->sole()->state)->toBe('merged');
});

it('keeps the list and says that GitHub did not answer when a read fails', function (): void {
    PullRequest::factory()->create(['repo' => 'api', 'number' => 3]);
    answerWithPullRequestNode([]);
    $this->errors = ['errors' => [['message' => 'Something went wrong']]];

    expect(fn () => SyncRepositoryPullRequestsJob::dispatchSync($this->repository->id))->toThrow(RuntimeException::class, 'Something went wrong');

    expect(PullRequest::query()->sole()->state)->toBe('open')
        ->and(Cache::has(PullRequestSync::failedKey($this->repository)))->toBeTrue()
        ->and($this->repository->refresh()->pull_requests_synced_at)->toBeNull();

    // The command runs every ten minutes, and waits before it asks again.
    Queue::fake();
    $this->artisan('yak:sync-pull-requests')->assertSuccessful();
    Queue::assertNotPushed(SyncRepositoryPullRequestsJob::class);

    $this->travel(61)->minutes();
    $this->artisan('yak:sync-pull-requests')->assertSuccessful();
    Queue::assertPushed(SyncRepositoryPullRequestsJob::class, 1);
});

it('reports a failed read, but not that a repository is gone from GitHub', function (array $error, bool $isReported): void {
    Exceptions::fake();
    PullRequest::factory()->create(['repo' => 'api', 'number' => 3]);
    answerWithPullRequestNode([]);
    $this->errors = ['errors' => [$error]];

    // As the queue worker does: it reports what a job throws.
    try {
        SyncRepositoryPullRequestsJob::dispatchSync($this->repository->id);
    } catch (RuntimeException $exception) {
        report($exception);
    }

    $isReported ? Exceptions::assertReportedCount(1) : Exceptions::assertNothingReported();
    expect(PullRequest::query()->sole()->state)->toBe('open')
        ->and(Cache::has(PullRequestSync::failedKey($this->repository)))->toBeTrue();
})->with([
    'gone repository' => [['type' => 'NOT_FOUND', 'path' => ['repository'], 'message' => "Could not resolve to a Repository with the name 'acme/api'."], false],
    'something else not found' => [['type' => 'NOT_FOUND', 'path' => ['repository', 'pullRequests'], 'message' => 'Could not resolve to a node.'], true],
    'another error' => [['message' => 'Something went wrong'], true],
]);

it('stores a pull request when GitHub does not show one of its reviewers', function (): void {
    answerWithPullRequestNode(githubPullRequestNode(['reviewRequests' => ['nodes' => [['requestedReviewer' => null], ['requestedReviewer' => ['login' => 'Robin']]]]]));
    $this->errors = ['errors' => [['message' => 'Resource not accessible by integration', 'path' => ['repository', 'pullRequests', 'nodes', 0, 'reviewRequests', 'nodes', 0, 'requestedReviewer']]]];

    app(PullRequestSync::class)->syncRepository($this->repository);

    expect(PullRequest::query()->sole()->requested_reviewers)->toBe(['robin']);
});

it('reads a pull request again when its checks change', function (string $event, array $payload): void {
    PullRequest::factory()->create(['repo' => 'api', 'number' => 7, 'head_sha' => 'head', 'checks' => 'passing', 'github_updated_at' => '2026-01-01T00:00:00Z']);
    answerWithPullRequestNode(githubPullRequestNode(['commits' => ['totalCount' => 3, 'nodes' => [['commit' => ['statusCheckRollup' => ['state' => 'FAILURE']]]]]]));

    deliverPullRequestEvent($event, $payload);

    expect(PullRequest::query()->sole()->checks)->toBe('failing');
})->with([
    'status' => ['status', ['sha' => 'head', 'state' => 'failure']],
    'check suite' => ['check_suite', ['action' => 'completed', 'check_suite' => ['head_sha' => 'head', 'conclusion' => 'failure', 'pull_requests' => []]]],
    'check run' => ['check_run', ['action' => 'completed', 'check_run' => ['head_sha' => 'head', 'conclusion' => 'failure', 'pull_requests' => []]]],
]);
