<?php

use App\Enums\TaskMode;
use App\Jobs\AnswerReviewRequestJob;
use App\Jobs\QuietPeriodReviewJob;
use App\Jobs\StartSecondRoundJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    linkGitHubPerson();
    configureFakeGitHubApp();
    config()->set('yak.channels.github.webhook_secret', 'secret');
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except([ProcessWebhookJob::class, AnswerReviewRequestJob::class, StartSecondRoundJob::class]);
    $this->repository = Repository::factory()->create([
        'slug' => 'app',
        'github_full_name' => 'acme/app',
        'github_repo_id' => 555,
        'approval_level' => 2,
        'pr_review_enabled' => true,
    ]);
    $this->review = PrReview::factory()->create([
        'yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review]),
        'repo' => 'acme/app',
        'pr_number' => 7,
        'commit_sha_reviewed' => 'sha-old',
        'risk_assessment' => ['event' => 'COMMENT', 'findings_count' => 1],
    ]);
    PrReviewComment::factory()->create(['pr_review_id' => $this->review->id, 'github_comment_id' => 900]);
});

/** @return array<string, mixed> */
function webhookPullRequest(): array
{
    return [
        'number' => 7,
        'state' => 'open',
        'html_url' => 'https://github.com/acme/app/pull/7',
        'title' => 'Change',
        'user' => ['login' => 'dev', 'id' => TEST_GITHUB_PERSON_ID],
        'head' => ['sha' => 'sha-new', 'ref' => 'feature', 'repo' => ['full_name' => 'acme/app']],
        'base' => ['sha' => 'base-sha', 'ref' => 'main'],
    ];
}

/**
 * @param  array<int, bool>  $threads  whether each review thread is resolved, by the id of its first comment
 */
function fakeWebhookGitHub(array $threads = []): void
{
    $nodes = array_map(fn (int $commentId, bool $isResolved): array => ['id' => "t{$commentId}", 'isResolved' => $isResolved, 'comments' => ['nodes' => [['databaseId' => $commentId]]]], array_keys($threads), $threads);

    Http::fake(gitHubTokenFake() + [
        'api.github.com/app' => Http::response(['slug' => 'yak-bot']),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => $nodes]]]]]),
        'api.github.com/repos/acme/app/pulls/7' => Http::response(webhookPullRequest()),
        'api.github.com/repos/acme/app/pulls/7/*' => Http::response([]),
        'api.github.com/repos/acme/app/pulls/7/*?*' => Http::response([]),
        'api.github.com/repos/acme/app/issues/*' => Http::response([]),
        'api.github.com/repos/acme/app/compare/*' => Http::response([]),
        'api.github.com/repos/acme/app/git/commits/*' => Http::response([]),
        'api.github.com/repos/acme/app/collaborators/writer/permission' => Http::response(['role_name' => 'write', 'user' => ['id' => 3003]]),
        'api.github.com/repos/acme/app/collaborators/*/permission' => Http::response(['role_name' => 'read']),
    ]);
}

/** @param array<string, mixed> $payload */
function deliverGitHubEvent(string $event, array $payload): void
{
    $payload += ['repository' => ['id' => 555, 'full_name' => 'acme/app']];

    test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk();
}

function resolveYakReviewThread(int $resolverId = TEST_GITHUB_PERSON_ID): void
{
    deliverGitHubEvent('pull_request_review_thread', ['action' => 'resolved', 'pull_request' => webhookPullRequest(), 'sender' => ['login' => 'resolver', 'id' => $resolverId]]);
}

function commentOnReviewedPullRequest(string $body = '/yak review', string $login = 'dev', int $id = TEST_GITHUB_PERSON_ID, string $type = 'User'): void
{
    deliverGitHubEvent('issue_comment', [
        'action' => 'created',
        'issue' => ['number' => 7, 'user' => ['login' => 'dev', 'id' => 2002], 'pull_request' => ['html_url' => 'https://github.com/acme/app/pull/7']],
        'comment' => ['body' => $body, 'user' => ['login' => $login, 'id' => $id, 'type' => $type], 'author_association' => 'OWNER'],
    ]);
}

function queuedWebhookReviews(): int
{
    return YakTask::where('mode', TaskMode::Review)->where('external_id', 'https://github.com/acme/app/pull/7')->where('status', 'pending')->count();
}

it('starts one review when the last Yak thread is resolved, however many human threads are open', function () {
    fakeWebhookGitHub([900 => true, 5 => false]);

    resolveYakReviewThread();
    resolveYakReviewThread();

    expect(queuedWebhookReviews())->toBe(1);
});

it('starts no review on a resolved thread', function (array $threads, int $resolverId, bool $hasYakThreads) {
    if (! $hasYakThreads) {
        $this->review->comments()->delete();
    }
    fakeWebhookGitHub($threads);

    resolveYakReviewThread($resolverId);

    expect(queuedWebhookReviews())->toBe(0);
})->with([
    'by someone without access' => [[900 => true], 4004, true],
    'while a Yak thread is open' => [[901 => true, 900 => false], TEST_GITHUB_PERSON_ID, true],
    'when Yak has no threads' => [[5 => true], TEST_GITHUB_PERSON_ID, false],
]);

it('takes /yak review only from a linked Yak user or a writer, written exactly', function (string $body, string $login, int $id, string $type, int $expected) {
    fakeWebhookGitHub();

    commentOnReviewedPullRequest($body, $login, $id, $type);

    expect(queuedWebhookReviews())->toBe($expected);
})->with([
    'linked Yak user, other case and spaces' => [" /Yak Review\n", 'someone', TEST_GITHUB_PERSON_ID, 'User', 1],
    'writer' => ['/yak review', 'writer', 3003, 'User', 1],
    '/yak check, other case and spaces' => [" /Yak Check\n", 'someone', TEST_GITHUB_PERSON_ID, 'User', 1],
    '/yak check by a writer' => ['/yak check', 'writer', 3003, 'User', 1],
    '/yak check by a stranger' => ['/yak check', 'rando', 4004, 'User', 0],
    'other text' => ['/yak reviewing this', 'writer', 3003, 'User', 0],
    'stranger with read access' => ['/yak review', 'rando', 4004, 'User', 0],
    'author of the pull request without write access' => ['/yak review', 'dev', 2002, 'User', 0],
    'bot, even with write access' => ['/yak review', 'writer', 3003, 'Bot', 0],
    'reused login with another id' => ['/yak review', 'writer', 9999, 'User', 0],
]);

it('reviews the new commits on /yak review after a clean review at level 1, with no answer comment', function () {
    $this->repository->update(['approval_level' => 1]);
    $this->review->comments()->delete();
    $this->review->update(['risk_assessment' => ['event' => 'APPROVE', 'findings_count' => 0]]);
    fakeWebhookGitHub();

    commentOnReviewedPullRequest();

    expect(queuedWebhookReviews())->toBe(1);
    Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/issues/7/comments'));
});

it('schedules a quiet period review on a push, unless the level is 1 or a thread holds the pull request', function (int $level, bool $isHeld, bool $isScheduled) {
    $this->repository->update(['approval_level' => $level]);
    if ($isHeld) {
        ThreadRepository::factory()->for(Thread::factory())->create(['repo' => 'acme/app', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/app/pull/7']);
    }
    fakeWebhookGitHub();

    deliverGitHubEvent('pull_request', ['action' => 'synchronize', 'pull_request' => webhookPullRequest()]);

    expect(Queue::pushed(QuietPeriodReviewJob::class)->map(fn (QuietPeriodReviewJob $job): array => [$job->repositoryId, $job->prNumber, $job->headSha, $job->delay !== null])->all())
        ->toBe($isScheduled ? [[$this->repository->id, 7, 'sha-new', true]] : []);
})->with([
    'level 2' => [2, false, true],
    'level 1' => [1, false, false],
    'held by a thread' => [2, true, false],
]);

it('starts no review of a stopped review when GitHub asks Yak for one', function () {
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'app', 'pr_url' => 'https://github.com/acme/app/pull/7', 'external_id' => 'https://github.com/acme/app/pull/7', 'status' => 'failed']);
    fakeWebhookGitHub();

    deliverGitHubEvent('pull_request', [
        'action' => 'review_requested',
        'pull_request' => webhookPullRequest(),
        'requested_reviewer' => ['login' => 'yak-bot[bot]'],
    ]);

    expect(queuedWebhookReviews())->toBe(0);
});
