<?php

use App\Jobs\ReadPullRequestFeedbackJob;
use App\Jobs\SyncPullRequestReviewThreadsJob;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Models\GitHubInstallationToken;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Providers\ChannelServiceProvider;
use App\Services\Threads\PullRequests\TeammateReviewSync;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Illuminate\Testing\TestResponse;

const REVIEW_THREAD_SYNC_PR_URL = 'https://github.com/acme/web/pull/9';

beforeEach(function () {
    config()->set('yak.channels.github', [
        'app_id' => '123',
        'private_key' => 'key',
        'webhook_secret' => 'secret',
        'app_bot_login' => 'yak-bot[bot]',
        'app_bot_login_override' => 'yak-bot[bot]',
        'installation_id' => 99,
    ]);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    (new ChannelServiceProvider(app()))->boot();

    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'is_active' => true]);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function postReviewEvent(string $event, string $action, array $overrides = []): TestResponse
{
    $payload = array_replace_recursive([
        'action' => $action,
        'pull_request' => ['number' => 9, 'html_url' => REVIEW_THREAD_SYNC_PR_URL],
        'repository' => ['full_name' => 'acme/web'],
        'sender' => ['login' => 'sam-dev'],
        'review' => ['id' => 500, 'state' => 'commented', 'body' => 'Thoughts.', 'user' => ['login' => 'sam-dev', 'id' => 7]],
        'comment' => ['id' => 600, 'body' => 'Nit.', 'user' => ['login' => 'sam-dev', 'id' => 7]],
        'thread' => ['node_id' => 'PRRT_1'],
    ], $overrides);

    return test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ]);
}

function holdPullRequestInThread(): ThreadRepository
{
    return ThreadRepository::factory()->create(['repo' => 'acme/web', 'pull_request_number' => 9, 'pull_request_url' => REVIEW_THREAD_SYNC_PR_URL]);
}

it('queues a review thread fetch for review events on a pull request a thread holds, and calls GitHub for nothing', function (string $event, string $action) {
    Bus::fake();
    Http::preventStrayRequests();
    holdPullRequestInThread();

    postReviewEvent($event, $action)->assertOk();

    Bus::assertDispatched(SyncPullRequestReviewThreadsJob::class, fn (SyncPullRequestReviewThreadsJob $job) => $job->repoFullName === 'acme/web' && $job->prNumber === 9);
    Http::assertNothingSent();
})->with([
    'review submitted' => ['pull_request_review', 'submitted'],
    'review dismissed' => ['pull_request_review', 'dismissed'],
    'review comment' => ['pull_request_review_comment', 'created'],
    'comment edited' => ['pull_request_review_comment', 'edited'],
    'thread resolved' => ['pull_request_review_thread', 'resolved'],
    'thread unresolved' => ['pull_request_review_thread', 'unresolved'],
]);

it('leaves a pull request no thread holds alone', function () {
    Bus::fake();
    Http::preventStrayRequests();

    postReviewEvent('pull_request_review', 'submitted')->assertOk();

    Bus::assertNotDispatched(SyncPullRequestReviewThreadsJob::class);
});

it('ignores the review events Yak made itself', function (string $login) {
    Bus::fake();
    Http::preventStrayRequests();
    holdPullRequestInThread();

    postReviewEvent('pull_request_review_comment', 'created', ['sender' => ['login' => $login]])->assertOk();

    Bus::assertNotDispatched(SyncPullRequestReviewThreadsJob::class);
})->with(['yak-bot[bot]', 'yak-bot']);

it('queues the fetch for a comment on the pull request itself', function () {
    Bus::fake();
    holdPullRequestInThread();

    postReviewEvent('issue_comment', 'edited', ['issue' => ['number' => 9, 'pull_request' => ['url' => 'x']]])->assertOk();

    Bus::assertDispatched(SyncPullRequestReviewThreadsJob::class);
});

it('does not queue the fetch for a comment on an issue', function () {
    Bus::fake();
    holdPullRequestInThread();

    postReviewEvent('issue_comment', 'created', ['issue' => ['number' => 9]])->assertOk();

    Bus::assertNotDispatched(SyncPullRequestReviewThreadsJob::class);
});

it('collapses a burst of events for one pull request into one waiting job', function () {
    Queue::fake();
    holdPullRequestInThread();

    expect(new SyncPullRequestReviewThreadsJob('acme/web', 9))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);

    postReviewEvent('pull_request_review', 'submitted')->assertOk();
    postReviewEvent('pull_request_review_comment', 'created')->assertOk();
    postReviewEvent('pull_request_review_thread', 'resolved')->assertOk();

    Queue::assertPushed(SyncPullRequestReviewThreadsJob::class, 1);
});

/**
 * @param  list<array<string, mixed>>  $threads
 * @return array<string, mixed>
 */
function graphqlThreads(array $threads, bool $hasNextPage = false): array
{
    return ['data' => ['repository' => ['pullRequest' => ['reviewThreads' => [
        'pageInfo' => ['hasNextPage' => $hasNextPage, 'endCursor' => 'c1'],
        'nodes' => $threads,
    ]]]]];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function graphqlThread(string $id, array $overrides = []): array
{
    return array_replace_recursive([
        'id' => $id,
        'isResolved' => false,
        'isOutdated' => false,
        'path' => 'app/Foo.php',
        'line' => 12,
        'originalLine' => 12,
        'resolvedBy' => null,
        'comments' => ['nodes' => [[
            'databaseId' => 600,
            'body' => 'This can be null.',
            'url' => REVIEW_THREAD_SYNC_PR_URL . '#discussion_r600',
            'diffHunk' => "@@ -10,3 +10,4 @@\n ctx\n+added",
            'createdAt' => '2026-12-16T10:00:00Z',
            'author' => ['login' => 'Sam-Dev'],
            'pullRequestReview' => ['databaseId' => 500, 'state' => 'CHANGES_REQUESTED'],
        ]]],
    ], $overrides);
}

function fakeReviewFetch(array $threads, array $reviews = [], bool $hasNextPage = false, array $comments = []): void
{
    // The first matching fake wins, so a second answer needs a fresh factory.
    Http::swap(new HttpFactory);
    Http::fake([
        'api.github.com/repos/acme/web/issues/9/comments*' => Http::response($comments),
        'api.github.com/repos/acme/web/pulls/9/reviews*' => Http::response($reviews),
        'api.github.com/graphql' => Http::response(graphqlThreads($threads, $hasNextPage)),
    ]);
}

function runReviewThreadSync(): void
{
    (new SyncPullRequestReviewThreadsJob('acme/web', 9))->handle(app(TeammateReviewSync::class));

    if (Queue::getFacadeRoot() instanceof QueueFake) {
        app()->call([Queue::pushed(ReadPullRequestFeedbackJob::class)->last(), 'handle']);
    }
}

it('stores a teammate\'s review thread with its author, review state, code and ids', function () {
    holdPullRequestInThread();
    fakeReviewFetch([graphqlThread('PRRT_1')]);

    runReviewThreadSync();

    $thread = PrTeammateReviewThread::sole();
    expect($thread->repo)->toBe('acme/web')
        ->and($thread->pr_number)->toBe(9)
        ->and($thread->pr_url)->toBe(REVIEW_THREAD_SYNC_PR_URL)
        ->and($thread->github_thread_id)->toBe('PRRT_1')
        ->and($thread->github_comment_id)->toBe(600)
        ->and($thread->github_review_id)->toBe(500)
        ->and($thread->author_login)->toBe('Sam-Dev')
        ->and($thread->review_state)->toBe('changes_requested')
        ->and($thread->body)->toBe('This can be null.')
        ->and($thread->file_path)->toBe('app/Foo.php')
        ->and($thread->line_number)->toBe(12)
        ->and($thread->diff_hunk)->toContain('+added')
        ->and($thread->url)->toBe(REVIEW_THREAD_SYNC_PR_URL . '#discussion_r600')
        ->and($thread->is_resolved)->toBeFalse()
        ->and($thread->commented_at?->toIso8601String())->toBe('2026-12-16T10:00:00+00:00')
        ->and($thread->comments)->toHaveCount(1);
});

it('stores every comment of a thread and who resolved it', function () {
    holdPullRequestInThread();
    $thread = graphqlThread('PRRT_1', ['isResolved' => true, 'resolvedBy' => ['login' => 'sam-dev']]);
    $thread['comments']['nodes'][] = ['databaseId' => 601, 'body' => 'Fixed.', 'url' => null, 'diffHunk' => null, 'createdAt' => '2026-12-16T11:00:00Z', 'author' => ['login' => 'alex'], 'pullRequestReview' => null];
    fakeReviewFetch([$thread]);

    runReviewThreadSync();

    $stored = PrTeammateReviewThread::sole();
    expect($stored->is_resolved)->toBeTrue()
        ->and($stored->resolved_by_login)->toBe('sam-dev')
        ->and(array_column($stored->comments, 'author'))->toBe(['Sam-Dev', 'alex'])
        ->and($stored->last_commented_at?->toIso8601String())->toBe('2026-12-16T11:00:00+00:00')
        ->and($stored->commented_at?->toIso8601String())->toBe('2026-12-16T10:00:00+00:00');
});

it('stores the submitted reviews of people other than Yak', function () {
    holdPullRequestInThread();
    fakeReviewFetch([], [
        ['id' => 500, 'state' => 'CHANGES_REQUESTED', 'body' => 'Please fix.', 'user' => ['login' => 'sam-dev'], 'commit_id' => 'abc', 'html_url' => REVIEW_THREAD_SYNC_PR_URL . '#pullrequestreview-500', 'submitted_at' => '2026-12-16T10:00:00Z'],
        ['id' => 501, 'state' => 'APPROVED', 'body' => '', 'user' => ['login' => 'kim'], 'commit_id' => 'abc', 'submitted_at' => '2026-12-16T12:00:00Z'],
        ['id' => 502, 'state' => 'COMMENTED', 'body' => 'Own review.', 'user' => ['login' => 'yak-bot[bot]'], 'commit_id' => 'abc'],
        ['id' => 503, 'state' => 'PENDING', 'body' => 'Draft.', 'user' => ['login' => 'kim']],
    ]);

    runReviewThreadSync();

    $reviews = PrTeammateReview::orderBy('github_review_id')->get();
    expect($reviews->pluck('github_review_id')->all())->toBe([500, 501])
        ->and($reviews->pluck('state')->all())->toBe(['changes_requested', 'approved'])
        ->and($reviews[0]->author_login)->toBe('sam-dev')
        ->and($reviews[0]->body)->toBe('Please fix.')
        ->and($reviews[0]->commit_sha)->toBe('abc')
        ->and($reviews[0]->url)->toBe(REVIEW_THREAD_SYNC_PR_URL . '#pullrequestreview-500')
        ->and($reviews[0]->submitted_at?->toIso8601String())->toBe('2026-12-16T10:00:00+00:00')
        ->and($reviews[0]->repo)->toBe('acme/web');
});

it('leaves out the threads Yak opened', function () {
    holdPullRequestInThread();
    fakeReviewFetch([graphqlThread('PRRT_1'), graphqlThread('PRRT_2', ['comments' => ['nodes' => [['databaseId' => 700, 'author' => ['login' => 'yak-bot']]]]])]);

    runReviewThreadSync();

    expect(PrTeammateReviewThread::pluck('github_thread_id')->all())->toBe(['PRRT_1']);
});

it('updates a stored thread in place when it is resolved, and drops one GitHub no longer lists', function () {
    holdPullRequestInThread();
    fakeReviewFetch([graphqlThread('PRRT_1'), graphqlThread('PRRT_2', ['comments' => ['nodes' => [['databaseId' => 601]]]])]);
    runReviewThreadSync();
    expect(PrTeammateReviewThread::count())->toBe(2);

    fakeReviewFetch([graphqlThread('PRRT_1', ['isResolved' => true, 'resolvedBy' => ['login' => 'alex']])]);
    runReviewThreadSync();

    $thread = PrTeammateReviewThread::sole();
    expect($thread->github_thread_id)->toBe('PRRT_1')
        ->and($thread->is_resolved)->toBeTrue()
        ->and($thread->resolved_by_login)->toBe('alex');
});

it('reads every page of review threads', function () {
    holdPullRequestInThread();
    $page = 0;
    Http::fake([
        'api.github.com/repos/acme/web/issues/9/comments*' => Http::response([]),
        'api.github.com/repos/acme/web/pulls/9/reviews*' => Http::response([]),
        'api.github.com/graphql' => function () use (&$page) {
            $page++;

            return Http::response(graphqlThreads([graphqlThread("PRRT_{$page}", ['comments' => ['nodes' => [['databaseId' => 600 + $page]]]])], hasNextPage: $page < 3));
        },
    ]);

    runReviewThreadSync();

    expect(PrTeammateReviewThread::count())->toBe(3);
});

it('keeps what is stored when GitHub cannot answer', function () {
    holdPullRequestInThread();
    fakeReviewFetch([graphqlThread('PRRT_1')], [['id' => 500, 'state' => 'APPROVED', 'user' => ['login' => 'kim']]]);
    runReviewThreadSync();

    Http::swap(new HttpFactory);
    Http::fake([
        'api.github.com/repos/acme/web/issues/9/comments*' => Http::response([]),
        'api.github.com/repos/acme/web/pulls/9/reviews*' => Http::response([]),
        'api.github.com/graphql' => Http::response('boom', 502),
    ]);

    expect(fn () => runReviewThreadSync())->toThrow(RuntimeException::class)
        ->and(PrTeammateReviewThread::count())->toBe(1)
        ->and(PrTeammateReview::count())->toBe(1);
});

it('does nothing for a pull request no thread holds any more', function () {
    Http::preventStrayRequests();

    runReviewThreadSync();

    expect(PrTeammateReviewThread::count())->toBe(0);
});

it('stores the numeric GitHub id of authors, and none for a bot', function () {
    holdPullRequestInThread();
    User::factory()->create(['github_id' => 7001]);
    $thread = graphqlThread('PRRT_1', ['comments' => ['nodes' => [['author' => ['login' => 'Sam-Dev', '__typename' => 'User', 'databaseId' => 7001]]]]]);
    $thread['comments']['nodes'][] = ['databaseId' => 601, 'body' => 'Bot says.', 'url' => null, 'diffHunk' => null, 'createdAt' => '2026-12-16T11:00:00Z', 'author' => ['login' => 'sam-dev', '__typename' => 'Bot', 'databaseId' => 7001], 'pullRequestReview' => null];
    fakeReviewFetch([$thread], [
        ['id' => 500, 'state' => 'CHANGES_REQUESTED', 'body' => 'Please fix.', 'user' => ['login' => 'sam-dev', 'id' => 7001, 'type' => 'User'], 'commit_id' => 'abc'],
        ['id' => 501, 'state' => 'CHANGES_REQUESTED', 'body' => 'Beep.', 'user' => ['login' => 'sam-dev', 'id' => 7001, 'type' => 'Bot'], 'commit_id' => 'abc'],
    ]);

    runReviewThreadSync();

    $stored = PrTeammateReviewThread::sole();
    $reviews = PrTeammateReview::orderBy('github_review_id')->get();
    expect($stored->author_github_id)->toBe(7001)
        ->and($stored->author_permitted)->toBeTrue()
        ->and(array_column($stored->comments, 'authorId'))->toBe([7001, null])
        ->and(array_column($stored->comments, 'authorType'))->toBe(['User', 'Bot'])
        ->and($reviews->pluck('author_github_id')->all())->toBe([7001])
        ->and($reviews->pluck('author_permitted')->all())->toBe([true]);
});

it('starts the round count again for new feedback of somebody who may start Yak, and not for feedback it knows', function () {
    Queue::fake();
    $row = holdPullRequestInThread();
    User::factory()->create(['github_id' => 7001]);
    $review = ['id' => 500, 'state' => 'CHANGES_REQUESTED', 'body' => 'Please fix.', 'user' => ['login' => 'sam-dev', 'id' => 7001, 'type' => 'User'], 'commit_id' => 'abc'];

    $row->update(['review_rounds' => 3]);
    fakeReviewFetch([], [$review]);
    runReviewThreadSync();
    expect($row->refresh()->review_rounds)->toBeNull();

    $row->update(['review_rounds' => 2]);
    runReviewThreadSync();
    expect($row->refresh()->review_rounds)->toBe(2);
});

it('leaves feedback from before authors were checked to the sweep', function (string $kind) {
    Queue::fake();
    holdPullRequestInThread()->update(['feedback_synced_at' => now()->subHour()]);
    User::factory()->create(['github_id' => 7001]);
    $isReview = $kind === 'review';
    $stored = ($isReview ? PrTeammateReview::factory() : PrTeammateReviewThread::factory())->create(['repo' => 'acme/web', 'pr_number' => 9, 'pr_url' => REVIEW_THREAD_SYNC_PR_URL, 'author_permitted' => null, ...($isReview ? ['github_review_id' => 500] : ['github_thread_id' => 'PRRT_1'])]);
    $thread = graphqlThread('PRRT_1');
    $thread['comments']['nodes'][0]['author'] = ['login' => 'sam-dev', '__typename' => 'User', 'databaseId' => 7001];
    fakeReviewFetch($isReview ? [] : [$thread], ! $isReview ? [] : [['id' => 500, 'state' => 'CHANGES_REQUESTED', 'body' => 'Please fix.', 'user' => ['login' => 'sam-dev', 'id' => 7001, 'type' => 'User'], 'commit_id' => 'abc']]);

    runReviewThreadSync();

    expect($stored->refresh()->author_permitted)->toBeTrue();
    Queue::assertNotPushed(AdvanceReviewLoopJob::class);

    runReviewThreadSync();
    Queue::assertPushed(AdvanceReviewLoopJob::class);
})->with(['review', 'thread']);
