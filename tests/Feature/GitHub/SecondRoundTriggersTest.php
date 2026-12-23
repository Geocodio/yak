<?php

use App\Actions\EnqueuePrReview;
use App\Actions\StartSecondRound;
use App\Channels\GitHub\AppService;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Jobs\AnswerReviewRequestJob;
use App\Jobs\QuietPeriodReviewJob;
use App\Jobs\StartSecondRoundJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Jobs\WithdrawApprovalsOnPushJob;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const ROUND_PR_URL = 'https://github.com/acme/app/pull/7';

function roundPullRequest(string $headSha = 'sha-new'): array
{
    return [
        'number' => 7,
        'state' => 'open',
        'html_url' => ROUND_PR_URL,
        'title' => 'Change',
        'user' => ['login' => 'dev', 'id' => TEST_GITHUB_PERSON_ID],
        'head' => ['sha' => $headSha, 'ref' => 'feature', 'repo' => ['full_name' => 'acme/app']],
        'base' => ['sha' => 'base-sha', 'ref' => 'main'],
    ];
}

beforeEach(function () {
    linkGitHubPerson();
    configureFakeGitHubApp();
    config()->set('yak.channels.github.webhook_secret', 'secret');
    config()->set('yak.channels.github.installation_id', 12345);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except([ProcessWebhookJob::class, WithdrawApprovalsOnPushJob::class, AnswerReviewRequestJob::class, StartSecondRoundJob::class]);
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
        'pr_url' => ROUND_PR_URL,
        'commit_sha_reviewed' => 'sha-old',
        'risk_assessment' => ['event' => 'COMMENT', 'findings_count' => 1],
    ]);
    PrReviewComment::factory()->create(['pr_review_id' => $this->review->id, 'github_comment_id' => 900]);
});

function fakeRoundGitHub(array $threads = [], string $headSha = 'sha-new', array $checkRuns = []): void
{
    Http::fake(gitHubTokenFake() + [
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => $threads]]]]]),
        'api.github.com/repos/acme/app/pulls/7' => Http::response(roundPullRequest($headSha)),
        'api.github.com/repos/acme/app/collaborators/writer/permission' => Http::response(['role_name' => 'write', 'user' => ['id' => 3003]]),
        'api.github.com/repos/acme/app/collaborators/*/permission' => Http::response(['role_name' => 'read'], 200),
        'api.github.com/repos/acme/app/commits/*/check-runs*' => Http::response(['check_runs' => $checkRuns]),
        'api.github.com/*' => Http::response([]),
    ]);
}

function postRoundEvent(string $event, array $payload): void
{
    $payload += ['repository' => ['id' => 555, 'full_name' => 'acme/app']];

    test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk();
}

function roundReviews(): int
{
    return YakTask::where('mode', TaskMode::Review)->where('external_id', ROUND_PR_URL)->where('status', 'pending')->count();
}

function thread(bool $resolved, int $commentId): array
{
    return ['id' => "t{$commentId}", 'isResolved' => $resolved, 'comments' => ['nodes' => [['databaseId' => $commentId]]]];
}

function resolveThread(int $resolverId = TEST_GITHUB_PERSON_ID): void
{
    postRoundEvent('pull_request_review_thread', ['action' => 'resolved', 'pull_request' => roundPullRequest(), 'sender' => ['login' => 'resolver', 'id' => $resolverId]]);
}

it('starts a review when the last Yak thread is resolved', function () {
    fakeRoundGitHub([thread(true, 900), thread(false, 5)]);

    resolveThread();

    expect(roundReviews())->toBe(1);
});

it('looks at the commits outside the webhook job, whose time is short', function (object $job) {
    // The workers of this queue give one try unless the job says otherwise.
    expect($job->queue)->toBe('yak-interactive')
        ->and($job->tries)->toBe(3);
})->with([
    'threads resolved' => fn () => new StartSecondRoundJob(1, 7, 'threads_resolved'),
    'quiet period' => fn () => new QuietPeriodReviewJob(1, 7, 'sha-new'),
]);

it('starts no review when someone without access resolves the last Yak thread', function () {
    fakeRoundGitHub([thread(true, 900)]);

    resolveThread(4004);

    expect(roundReviews())->toBe(0);
});

it('does not start a review while a Yak thread is unresolved', function () {
    fakeRoundGitHub([thread(true, 901), thread(false, 900)]);

    resolveThread();

    expect(roundReviews())->toBe(0);
});

it('starts a review on a /yak review comment', function (string $body, int $expected) {
    fakeRoundGitHub();

    postRoundEvent('issue_comment', [
        'action' => 'created',
        'issue' => ['number' => 7, 'user' => ['login' => 'dev'], 'pull_request' => ['html_url' => ROUND_PR_URL]],
        'comment' => ['body' => $body, 'user' => ['login' => 'dev', 'id' => TEST_GITHUB_PERSON_ID, 'type' => 'User'], 'author_association' => 'NONE'],
    ]);

    expect(roundReviews())->toBe($expected);
})->with([
    'exact' => [" /Yak Review\n", 1],
    'other text' => ['/yak reviewing this', 0],
]);

it('only accepts /yak review from a linked Yak user or a writer, not from the PR author alone', function (string $login, int $id, string $type, int $expected) {
    fakeRoundGitHub();

    postRoundEvent('issue_comment', [
        'action' => 'created',
        'issue' => ['number' => 7, 'user' => ['login' => 'dev', 'id' => 2002], 'pull_request' => ['html_url' => ROUND_PR_URL]],
        'comment' => ['body' => '/yak review', 'user' => ['login' => $login, 'id' => $id, 'type' => $type], 'author_association' => 'OWNER'],
    ]);

    expect(roundReviews())->toBe($expected);
})->with([
    'stranger with read access' => ['rando', 4004, 'User', 0],
    'pr author without write access' => ['dev', 2002, 'User', 0],
    'bot' => ['helper[bot]', 5005, 'Bot', 0],
    'writer' => ['writer', 3003, 'User', 1],
    'linked Yak user' => ['someone', TEST_GITHUB_PERSON_ID, 'User', 1],
    'reused login with another id' => ['writer', 9999, 'User', 0],
]);

it('starts no second round when the shared review gates refuse the PR', function (string $gate) {
    $pullRequest = roundPullRequest();
    match ($gate) {
        'disabled' => $this->repository->update(['pr_review_enabled' => false]),
        'draft' => $pullRequest['draft'] = true,
        'bot' => (function () use (&$pullRequest) {
            config()->set('yak.pr_review.self_review_enabled', false);
            $pullRequest['user']['login'] = app(AppService::class)->appBotLogin();
        })(),
    };
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/pulls/7' => Http::response($pullRequest),
        'api.github.com/*' => Http::response([]),
    ]);

    $answer = app(StartSecondRound::class)->forComment($this->repository->fresh(), $pullRequest);

    expect(roundReviews())->toBe(0)
        ->and($answer)->toStartWith('No review started: ');
})->with(['disabled', 'draft', 'bot']);

it('starts a second round for out-of-diff findings that have no comment rows', function () {
    $this->review->comments()->delete();
    fakeRoundGitHub();

    postRoundEvent('issue_comment', [
        'action' => 'created',
        'issue' => ['number' => 7, 'user' => ['login' => 'dev'], 'pull_request' => ['html_url' => ROUND_PR_URL]],
        'comment' => ['body' => '/yak review', 'user' => ['login' => 'dev', 'id' => TEST_GITHUB_PERSON_ID, 'type' => 'User'], 'author_association' => 'NONE'],
    ]);

    expect(roundReviews())->toBe(1);
});

it('ignores a resolved human thread when Yak has no threads', function () {
    $this->review->comments()->delete();
    $this->review->update(['risk_assessment' => ['event' => 'COMMENT', 'findings_count' => 1]]);
    fakeRoundGitHub([thread(true, 5)]);

    resolveThread();

    expect(roundReviews())->toBe(0);
});

it('starts one review per head sha', function () {
    fakeRoundGitHub([thread(true, 900)]);

    resolveThread();
    resolveThread();

    expect(roundReviews())->toBe(1);

    PrReview::factory()->create([
        'yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review]),
        'repo' => 'acme/app', 'pr_number' => 7, 'pr_url' => ROUND_PR_URL,
        'commit_sha_reviewed' => 'sha-new', 'risk_assessment' => ['event' => 'COMMENT', 'reasons' => []],
    ]);
    YakTask::where('mode', TaskMode::Review)->where('external_id', ROUND_PR_URL)->delete();

    resolveThread();

    expect(roundReviews())->toBe(0);
});

it('starts nothing at level 1 or when the latest review had no findings', function () {
    fakeRoundGitHub([thread(true, 900)]);

    $this->repository->update(['approval_level' => 1]);
    resolveThread();
    expect(roundReviews())->toBe(0);

    $this->repository->update(['approval_level' => 2]);
    $this->review->comments()->delete();
    $this->review->update(['risk_assessment' => ['event' => 'APPROVE', 'reasons' => []]]);
    resolveThread();
    expect(roundReviews())->toBe(0);
});

it('does not schedule the quiet period job at level 1', function () {
    fakeRoundGitHub();
    $this->repository->update(['approval_level' => 1]);

    postRoundEvent('pull_request', ['action' => 'synchronize', 'pull_request' => roundPullRequest()]);

    Queue::assertNotPushed(QuietPeriodReviewJob::class);
});

it('schedules the quiet period job on push', function () {
    fakeRoundGitHub();

    postRoundEvent('pull_request', ['action' => 'synchronize', 'pull_request' => roundPullRequest()]);

    Queue::assertPushed(QuietPeriodReviewJob::class, fn (QuietPeriodReviewJob $job) => $job->headSha === 'sha-new'
        && $job->delay !== null);
});

it('starts a review after the quiet period only when the head is unchanged and checks are done', function (string $headSha, array $checkRuns, int $expected) {
    fakeRoundGitHub([], $headSha, $checkRuns);

    app()->call([new QuietPeriodReviewJob($this->repository->id, 7, 'sha-new'), 'handle']);

    expect(roundReviews())->toBe($expected);
})->with([
    'quiet' => ['sha-new', [['status' => 'completed']], 1],
    'head moved' => ['sha-newer', [['status' => 'completed']], 0],
    'check running' => ['sha-new', [['status' => 'completed'], ['status' => 'in_progress']], 0],
    'only the Yak review check running' => ['sha-new', [['status' => 'completed'], ['name' => 'Yak review', 'status' => 'in_progress']], 1],
    'a Yak review check of another app running' => ['sha-new', [['status' => 'completed'], ['name' => 'Yak review', 'status' => 'in_progress', 'app' => ['id' => 5, 'slug' => 'other-ci']]], 0],
]);

it('runs a stopped review again on a /yak review comment at any level, and never by itself', function () {
    $this->review->delete();
    $this->repository->update(['approval_level' => 1]);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'app', 'pr_url' => ROUND_PR_URL, 'external_id' => ROUND_PR_URL, 'status' => TaskStatus::Failed]);
    fakeRoundGitHub([thread(true, 900)]);

    resolveThread();
    app(StartSecondRound::class)->handle($this->repository->fresh(), roundPullRequest(), 'quiet_period');

    expect(roundReviews())->toBe(0);

    postRoundEvent('issue_comment', [
        'action' => 'created',
        'issue' => ['number' => 7, 'user' => ['login' => 'dev'], 'pull_request' => ['html_url' => ROUND_PR_URL]],
        'comment' => ['body' => '/yak review', 'user' => ['login' => 'dev', 'id' => TEST_GITHUB_PERSON_ID, 'type' => 'User'], 'author_association' => 'NONE'],
    ]);

    expect(roundReviews())->toBe(1);
});

function requestReview(): void
{
    postRoundEvent('issue_comment', [
        'action' => 'created',
        'issue' => ['number' => 7, 'user' => ['login' => 'dev'], 'pull_request' => ['html_url' => ROUND_PR_URL]],
        'comment' => ['body' => '/yak review', 'user' => ['login' => 'dev', 'id' => TEST_GITHUB_PERSON_ID, 'type' => 'User'], 'author_association' => 'NONE'],
    ]);
}

function answersOnPullRequest(): array
{
    return Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/issues/7/comments'))
        ->map(fn (array $pair): string => (string) $pair[0]['body'])
        ->values()
        ->all();
}

it('reviews a new commit on /yak review after a clean review, at any level', function () {
    $this->repository->update(['approval_level' => 1]);
    $this->review->comments()->delete();
    $this->review->update(['risk_assessment' => ['event' => 'APPROVE', 'findings_count' => 0]]);
    fakeRoundGitHub();

    requestReview();

    expect(roundReviews())->toBe(1)
        ->and(answersOnPullRequest())->toBe([]);
});

it('runs the review of a commit again on /yak review when its Claude account stopped the deep review', function (?string $stoppedBy, int $expected) {
    TaskRun::factory()->create(['yak_task_id' => $this->review->yak_task_id, 'kind' => TaskRunKind::Review]);
    TaskRun::factory()->create(['yak_task_id' => $this->review->yak_task_id, 'kind' => TaskRunKind::ReviewDeep, 'error_subtype' => $stoppedBy]);
    YakTask::query()->whereKey($this->review->yak_task_id)->update(['pr_url' => ROUND_PR_URL, 'status' => TaskStatus::Success]);
    fakeRoundGitHub(headSha: 'sha-old');

    requestReview();

    expect(roundReviews())->toBe($expected);
})->with(['usage limit' => ['usage_limit', 1], 'broken secret' => ['auth_failed', 1], 'finished' => [null, 0]]);

it('answers /yak review when no review starts', function (string $case, string $answer) {
    $pullRequest = roundPullRequest($case === 'head reviewed' ? 'sha-old' : 'sha-new');
    if ($case === 'closed') {
        $pullRequest['state'] = 'closed';
    }
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/pulls/7' => $case === 'missing' ? Http::response([], 404) : Http::response($pullRequest),
        'api.github.com/*' => Http::response([]),
    ]);

    requestReview();

    expect(roundReviews())->toBe(0)
        ->and(answersOnPullRequest())->toHaveCount(1)
        ->and(answersOnPullRequest()[0])->toContain($answer);
})->with([
    'head reviewed' => ['head reviewed', 'I already reviewed sha-old'],
    'closed' => ['closed', 'this pull request is closed'],
    'missing' => ['missing', 'GitHub did not return this pull request'],
]);

it('answers a second /yak review while the first review is still queued', function () {
    fakeRoundGitHub();

    requestReview();
    requestReview();

    expect(roundReviews())->toBe(1)
        ->and(answersOnPullRequest())->toBe(['A review of this commit is already running.']);
});

it('retries a /yak review when GitHub fails, and says so when it never answers', function () {
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/pulls/7' => Http::response([], 502),
        'api.github.com/*' => Http::response([]),
    ]);
    $job = new AnswerReviewRequestJob($this->repository->id, 7);

    expect(fn () => $job->handle(app(AppService::class), app(StartSecondRound::class)))->toThrow(RequestException::class)
        ->and($job->tries)->toBeGreaterThan(1);

    $job->failed(new RuntimeException('GitHub returned 502'));

    expect(answersOnPullRequest())->toBe(['No review started: GitHub did not answer. Try `/yak review` again in a few minutes.']);
});

function threadHoldsRoundPullRequest(): void
{
    ThreadRepository::factory()->for(Thread::factory())->create(['repo' => 'acme/app', 'pull_request_number' => 7, 'pull_request_url' => ROUND_PR_URL]);
}

function stoppedRoundReview(): void
{
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'app', 'pr_url' => ROUND_PR_URL, 'external_id' => ROUND_PR_URL, 'status' => TaskStatus::Failed]);
}

it('schedules no quiet period review on a pull request a thread holds', function (bool $isHeld, bool $isScheduled) {
    fakeRoundGitHub();
    if ($isHeld) {
        threadHoldsRoundPullRequest();
    }

    postRoundEvent('pull_request', ['action' => 'synchronize', 'pull_request' => roundPullRequest()]);

    $isScheduled ? Queue::assertPushed(QuietPeriodReviewJob::class) : Queue::assertNotPushed(QuietPeriodReviewJob::class);
})->with([
    'not held' => [false, true],
    'held' => [true, false],
]);

it('starts no quiet period review on a held pull request when the job was queued before', function () {
    fakeRoundGitHub([], 'sha-new', [['status' => 'completed']]);
    threadHoldsRoundPullRequest();

    app()->call([new QuietPeriodReviewJob($this->repository->id, 7, 'sha-new'), 'handle']);

    expect(roundReviews())->toBe(0);
});

it('retries a stopped review on no automatic trigger', function (string $trigger) {
    stoppedRoundReview();
    fakeRoundGitHub([thread(true, 900)]);

    if ($trigger === 'threads_resolved') {
        resolveThread();
    } elseif ($trigger === 'quiet_period') {
        app(StartSecondRound::class)->handle($this->repository->fresh(), roundPullRequest(), 'quiet_period');
    } else {
        postRoundEvent('pull_request', [
            'action' => 'review_requested',
            'pull_request' => roundPullRequest(),
            'requested_reviewer' => ['login' => app(AppService::class)->appBotLogin()],
        ]);
    }

    expect(roundReviews())->toBe(0);
})->with(['threads_resolved', 'quiet_period', 'review_requested']);

it('still runs a person\'s /yak review after a stopped review', function () {
    stoppedRoundReview();
    fakeRoundGitHub();

    requestReview();

    expect(roundReviews())->toBe(1);
});

it('reviews the new commits of a pull request a thread holds after an address turn, with no deep review forced', function () {
    Queue::fake();
    threadHoldsRoundPullRequest();
    Http::fake();

    $task = app(EnqueuePrReview::class)->dispatchReReview($this->repository->fresh(), roundPullRequest('sha-after-turn'));

    $context = json_decode((string) $task->context, true);
    expect($context['review_scope'])->toBe('incremental')
        ->and($context['incremental_base_sha'])->toBe('sha-old')
        ->and($context)->not->toHaveKey('deep_review');
});
