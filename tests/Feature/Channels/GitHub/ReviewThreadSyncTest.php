<?php

use App\Ai\Agents\FeedbackReading;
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
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Illuminate\Testing\TestResponse;

const SYNCED_PR_URL = 'https://github.com/acme/web/pull/9';

beforeEach(function (): void {
    config()->set('yak.channels.github', [
        'app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret',
        'app_bot_login' => 'yak-bot[bot]', 'app_bot_login_override' => 'yak-bot[bot]', 'installation_id' => 99,
    ]);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    (new ChannelServiceProvider(app()))->boot();
    FeedbackReading::fake(fn (): array => ['comments' => [], 'disagreements' => []]);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'is_active' => true]);
});

/** @param array<string, mixed> $overrides */
function deliverReviewEvent(string $event, string $action, array $overrides = []): TestResponse
{
    $payload = array_replace_recursive([
        'action' => $action,
        'pull_request' => ['number' => 9, 'html_url' => SYNCED_PR_URL],
        'repository' => ['full_name' => 'acme/web'],
        'sender' => ['login' => 'sam-dev'],
        'review' => ['id' => 500, 'state' => 'commented', 'body' => 'Thoughts.', 'user' => ['login' => 'sam-dev', 'id' => 7]],
        'comment' => ['id' => 600, 'body' => 'Nit.', 'user' => ['login' => 'sam-dev', 'id' => 7]],
        'thread' => ['node_id' => 'PRRT_1'],
    ], $overrides);

    return test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret'),
    ]);
}

function threadHoldingPullRequest(): ThreadRepository
{
    return ThreadRepository::factory()->create(['repo' => 'acme/web', 'pull_request_number' => 9, 'pull_request_url' => SYNCED_PR_URL]);
}

/** @param array<string, mixed> $overrides */
function reviewThreadNode(string $id, array $overrides = []): array
{
    return array_replace_recursive([
        'id' => $id, 'isResolved' => false, 'isOutdated' => false, 'path' => 'app/Foo.php', 'line' => 12, 'originalLine' => 12, 'resolvedBy' => null,
        'comments' => ['nodes' => [[
            'databaseId' => 600, 'body' => 'This can be null.', 'url' => SYNCED_PR_URL . '#discussion_r600',
            'diffHunk' => "@@ -10,3 +10,4 @@\n ctx\n+added", 'createdAt' => '2026-12-16T10:00:00Z',
            'author' => ['login' => 'Sam-Dev'], 'pullRequestReview' => ['databaseId' => 500, 'state' => 'CHANGES_REQUESTED'],
        ]]],
    ], $overrides);
}

/** What GitHub answers from now on; a later call replaces the answer, because the first registered fake stays. */
function answerReviewFetch(array $threads = [], array $reviews = [], int $status = 200, int $pages = 1): void
{
    static $answer = [];
    $isRegistered = app()->bound('test.review-fetch');
    $answer = ['threads' => $threads, 'reviews' => $reviews, 'status' => $status, 'pages' => $pages, 'page' => 0];

    if ($isRegistered) {
        return;
    }

    app()->instance('test.review-fetch', true);
    Http::fake([
        'api.github.com/repos/acme/web/issues/9/comments*' => Http::response([]),
        'api.github.com/repos/acme/web/pulls/9/reviews*' => function () use (&$answer) {
            return Http::response($answer['reviews']);
        },
        'api.github.com/repos/acme/web/collaborators/*' => Http::response(['permission' => 'read']),
        'api.github.com/graphql' => function () use (&$answer) {
            $page = ++$answer['page'];
            $nodes = $answer['pages'] === 1 ? $answer['threads'] : [reviewThreadNode("PRRT_{$page}", ['comments' => ['nodes' => [['databaseId' => 600 + $page]]]])];

            return Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => [
                'pageInfo' => ['hasNextPage' => $page < $answer['pages'], 'endCursor' => 'c' . $page],
                'nodes' => $nodes,
            ]]]]], $answer['status']);
        },
    ]);
}

function syncReviewThreads(): void
{
    (new SyncPullRequestReviewThreadsJob('acme/web', 9))->handle(app(TeammateReviewSync::class));

    if (Queue::getFacadeRoot() instanceof QueueFake) {
        app()->call([Queue::pushed(ReadPullRequestFeedbackJob::class)->last(), 'handle']);
    }
}

it('queues a fetch for a review event on a pull request a thread holds, and calls GitHub for nothing', function (string $event, string $action, array $overrides = []): void {
    Bus::fake();
    threadHoldingPullRequest();

    deliverReviewEvent($event, $action, $overrides)->assertOk();

    Bus::assertDispatched(SyncPullRequestReviewThreadsJob::class, fn (SyncPullRequestReviewThreadsJob $job) => $job->repoFullName === 'acme/web' && $job->prNumber === 9);
    Http::assertNothingSent();
})->with([
    'review submitted' => ['pull_request_review', 'submitted'],
    'review dismissed' => ['pull_request_review', 'dismissed'],
    'review comment' => ['pull_request_review_comment', 'created'],
    'comment edited' => ['pull_request_review_comment', 'edited'],
    'thread resolved' => ['pull_request_review_thread', 'resolved'],
    'thread unresolved' => ['pull_request_review_thread', 'unresolved'],
    'comment on the pull request itself' => ['issue_comment', 'edited', ['issue' => ['number' => 9, 'pull_request' => ['url' => 'x']]]],
]);

it('queues no fetch', function (bool $isHeld, string $event, string $sender): void {
    Bus::fake();
    if ($isHeld) {
        threadHoldingPullRequest();
    }

    deliverReviewEvent($event, 'created', ['sender' => ['login' => $sender], 'issue' => ['number' => 9]])->assertOk();

    Bus::assertNotDispatched(SyncPullRequestReviewThreadsJob::class);
})->with([
    'no thread holds it' => [false, 'pull_request_review_comment', 'sam-dev'],
    'by the bot' => [true, 'pull_request_review_comment', 'yak-bot[bot]'],
    'by the bot without suffix' => [true, 'pull_request_review_comment', 'yak-bot'],
    'a comment on an issue' => [true, 'issue_comment', 'sam-dev'],
]);

it('collapses a burst of events for one pull request into one waiting job', function (): void {
    Queue::fake();
    threadHoldingPullRequest();

    expect(new SyncPullRequestReviewThreadsJob('acme/web', 9))->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class);

    deliverReviewEvent('pull_request_review', 'submitted')->assertOk();
    deliverReviewEvent('pull_request_review_comment', 'created')->assertOk();
    deliverReviewEvent('pull_request_review_thread', 'resolved')->assertOk();

    Queue::assertPushed(SyncPullRequestReviewThreadsJob::class, 1);
});

it('stores a review thread with its comments, author, review state, code and ids', function (): void {
    threadHoldingPullRequest();
    $node = reviewThreadNode('PRRT_1', ['isResolved' => true, 'resolvedBy' => ['login' => 'sam-dev']]);
    $node['comments']['nodes'][] = ['databaseId' => 601, 'body' => 'Fixed.', 'url' => null, 'diffHunk' => null, 'createdAt' => '2026-12-16T11:00:00Z', 'author' => ['login' => 'alex'], 'pullRequestReview' => null];
    answerReviewFetch([$node, reviewThreadNode('PRRT_2', ['comments' => ['nodes' => [['databaseId' => 700, 'author' => ['login' => 'yak-bot']]]]])]);

    syncReviewThreads();

    $stored = PrTeammateReviewThread::sole();
    expect($stored->repo)->toBe('acme/web')
        ->and($stored->pr_number)->toBe(9)
        ->and($stored->pr_url)->toBe(SYNCED_PR_URL)
        ->and($stored->github_thread_id)->toBe('PRRT_1')
        ->and($stored->github_comment_id)->toBe(600)
        ->and($stored->github_review_id)->toBe(500)
        ->and($stored->author_login)->toBe('Sam-Dev')
        ->and($stored->review_state)->toBe('changes_requested')
        ->and($stored->body)->toBe('This can be null.')
        ->and($stored->file_path)->toBe('app/Foo.php')
        ->and($stored->line_number)->toBe(12)
        ->and($stored->diff_hunk)->toContain('+added')
        ->and($stored->url)->toBe(SYNCED_PR_URL . '#discussion_r600')
        ->and($stored->is_resolved)->toBeTrue()
        ->and($stored->resolved_by_login)->toBe('sam-dev')
        ->and(array_column($stored->comments, 'author'))->toBe(['Sam-Dev', 'alex'])
        ->and($stored->commented_at?->toIso8601String())->toBe('2026-12-16T10:00:00+00:00')
        ->and($stored->last_commented_at?->toIso8601String())->toBe('2026-12-16T11:00:00+00:00');
});

it('stores the submitted reviews of people other than Yak', function (): void {
    threadHoldingPullRequest();
    answerReviewFetch(reviews: [
        ['id' => 500, 'state' => 'CHANGES_REQUESTED', 'body' => 'Please fix.', 'user' => ['login' => 'sam-dev'], 'commit_id' => 'abc', 'html_url' => SYNCED_PR_URL . '#pullrequestreview-500', 'submitted_at' => '2026-12-16T10:00:00Z'],
        ['id' => 501, 'state' => 'APPROVED', 'body' => '', 'user' => ['login' => 'kim'], 'commit_id' => 'abc', 'submitted_at' => '2026-12-16T12:00:00Z'],
        ['id' => 502, 'state' => 'COMMENTED', 'body' => 'Own review.', 'user' => ['login' => 'yak-bot[bot]'], 'commit_id' => 'abc'],
        ['id' => 503, 'state' => 'PENDING', 'body' => 'Draft.', 'user' => ['login' => 'kim']],
    ]);

    syncReviewThreads();

    $reviews = PrTeammateReview::orderBy('github_review_id')->get();
    expect($reviews->pluck('github_review_id')->all())->toBe([500, 501])
        ->and($reviews->pluck('state')->all())->toBe(['changes_requested', 'approved'])
        ->and($reviews[0]->repo)->toBe('acme/web')
        ->and($reviews[0]->author_login)->toBe('sam-dev')
        ->and($reviews[0]->body)->toBe('Please fix.')
        ->and($reviews[0]->commit_sha)->toBe('abc')
        ->and($reviews[0]->url)->toBe(SYNCED_PR_URL . '#pullrequestreview-500')
        ->and($reviews[0]->submitted_at?->toIso8601String())->toBe('2026-12-16T10:00:00+00:00');
});

it('updates a stored thread in place and drops one GitHub no longer lists', function (): void {
    threadHoldingPullRequest();
    answerReviewFetch([reviewThreadNode('PRRT_1'), reviewThreadNode('PRRT_2', ['comments' => ['nodes' => [['databaseId' => 601]]]])]);
    syncReviewThreads();
    $first = PrTeammateReviewThread::where('github_thread_id', 'PRRT_1')->sole();
    expect(PrTeammateReviewThread::count())->toBe(2)->and($first->is_resolved)->toBeFalse();

    answerReviewFetch([reviewThreadNode('PRRT_1', ['isResolved' => true, 'resolvedBy' => ['login' => 'alex']])]);
    syncReviewThreads();

    $thread = PrTeammateReviewThread::sole();
    expect($thread->id)->toBe($first->id)
        ->and($thread->is_resolved)->toBeTrue()
        ->and($thread->resolved_by_login)->toBe('alex');
});

it('reads every page of review threads', function (): void {
    threadHoldingPullRequest();
    answerReviewFetch(pages: 3);

    syncReviewThreads();

    expect(PrTeammateReviewThread::count())->toBe(3);
});

it('keeps what is stored when GitHub cannot answer', function (): void {
    threadHoldingPullRequest();
    answerReviewFetch([reviewThreadNode('PRRT_1')], [['id' => 500, 'state' => 'APPROVED', 'user' => ['login' => 'kim']]]);
    syncReviewThreads();

    answerReviewFetch(status: 502);

    expect(fn () => syncReviewThreads())->toThrow(RuntimeException::class)
        ->and(PrTeammateReviewThread::count())->toBe(1)
        ->and(PrTeammateReview::count())->toBe(1);
});

it('calls GitHub for nothing when no thread holds the pull request any more', function (): void {
    syncReviewThreads();

    Http::assertNothingSent();
    expect(PrTeammateReviewThread::count())->toBe(0);
});

it('stores the numeric id of each author and whether they may start Yak, and neither for a bot, whose review it leaves out', function (): void {
    threadHoldingPullRequest();
    User::factory()->create(['github_id' => 7001]);
    $node = reviewThreadNode('PRRT_1', ['comments' => ['nodes' => [['author' => ['login' => 'Sam-Dev', '__typename' => 'User', 'databaseId' => 7001]]]]]);
    $node['comments']['nodes'][] = ['databaseId' => 601, 'body' => 'Bot says.', 'url' => null, 'diffHunk' => null, 'createdAt' => '2026-12-16T11:00:00Z', 'author' => ['login' => 'sam-dev', '__typename' => 'Bot', 'databaseId' => 7001], 'pullRequestReview' => null];
    answerReviewFetch([$node], [
        ['id' => 500, 'state' => 'CHANGES_REQUESTED', 'body' => 'Please fix.', 'user' => ['login' => 'sam-dev', 'id' => 7001, 'type' => 'User']],
        ['id' => 501, 'state' => 'CHANGES_REQUESTED', 'body' => 'Beep.', 'user' => ['login' => 'sam-dev', 'id' => 7001, 'type' => 'Bot']],
        ['id' => 502, 'state' => 'COMMENTED', 'body' => 'Hi.', 'user' => ['login' => 'stranger', 'id' => 8002, 'type' => 'User']],
    ]);

    syncReviewThreads();

    $thread = PrTeammateReviewThread::sole();
    $reviews = PrTeammateReview::orderBy('github_review_id')->get();
    expect($thread->author_github_id)->toBe(7001)
        ->and($thread->author_permitted)->toBeTrue()
        ->and(array_column($thread->comments, 'authorId'))->toBe([7001, null])
        ->and(array_column($thread->comments, 'authorType'))->toBe(['User', 'Bot'])
        ->and(array_column($thread->comments, 'authorPermitted'))->toBe([true, false])
        ->and($reviews->pluck('author_github_id')->all())->toBe([7001, 8002])
        ->and($reviews->pluck('author_permitted')->all())->toBe([true, false]);
});

it('starts the round count again for new feedback of somebody who may start Yak only', function (): void {
    Queue::fake();
    $row = threadHoldingPullRequest();
    User::factory()->create(['github_id' => 7001]);
    $review = fn (int $id, string $login, int $userId): array => ['id' => $id, 'state' => 'CHANGES_REQUESTED', 'body' => 'Please fix.', 'user' => ['login' => $login, 'id' => $userId, 'type' => 'User']];

    $row->update(['review_rounds' => 3]);
    answerReviewFetch(reviews: [$review(499, 'stranger', 8002)]);
    syncReviewThreads();
    expect($row->refresh()->review_rounds)->toBe(3);

    answerReviewFetch(reviews: [$review(500, 'sam-dev', 7001)]);
    syncReviewThreads();
    expect($row->refresh()->review_rounds)->toBeNull();

    $row->update(['review_rounds' => 2]);
    syncReviewThreads();
    expect($row->refresh()->review_rounds)->toBe(2);
});

it('leaves feedback from before authors were checked to the sweep', function (string $kind): void {
    Queue::fake();
    threadHoldingPullRequest()->update(['feedback_synced_at' => now()->subHour()]);
    User::factory()->create(['github_id' => 7001]);
    $values = ['repo' => 'acme/web', 'pr_number' => 9, 'pr_url' => SYNCED_PR_URL, 'author_permitted' => null];

    if ($kind === 'review') {
        $stored = PrTeammateReview::factory()->create([...$values, 'github_review_id' => 500]);
        answerReviewFetch(reviews: [['id' => 500, 'state' => 'CHANGES_REQUESTED', 'body' => 'Please fix.', 'user' => ['login' => 'sam-dev', 'id' => 7001, 'type' => 'User']]]);
    } else {
        $stored = PrTeammateReviewThread::factory()->create([...$values, 'github_thread_id' => 'PRRT_1']);
        answerReviewFetch([reviewThreadNode('PRRT_1', ['comments' => ['nodes' => [['author' => ['login' => 'sam-dev', '__typename' => 'User', 'databaseId' => 7001]]]]])]);
    }

    syncReviewThreads();

    expect($stored->refresh()->author_permitted)->toBeTrue();
    Queue::assertNotPushed(AdvanceReviewLoopJob::class);

    syncReviewThreads();
    Queue::assertPushed(AdvanceReviewLoopJob::class);
})->with(['review', 'thread']);
