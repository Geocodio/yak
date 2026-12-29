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
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    linkGitHubPerson();
    configureFakeGitHubApp();
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
    Queue::fake();
    $this->repository = Repository::factory()->create([
        'slug' => 'app',
        'github_full_name' => 'acme/app',
        'approval_level' => 2,
        'pr_review_enabled' => true,
    ]);
    $this->review = PrReview::factory()->create([
        'yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review]),
        'repo' => 'acme/app',
        'pr_number' => 7,
        'commit_sha_reviewed' => 'sha-old',
        // Findings outside the diff have no comment row, and count all the same.
        'risk_assessment' => ['event' => 'COMMENT', 'findings_count' => 1],
    ]);
});

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function roundPullRequest(array $changes = [], string $headSha = 'sha-new'): array
{
    return $changes + [
        'number' => 7,
        'state' => 'open',
        'html_url' => 'https://github.com/acme/app/pull/7',
        'title' => 'Change',
        'user' => ['login' => 'dev', 'id' => TEST_GITHUB_PERSON_ID],
        'head' => ['sha' => $headSha, 'ref' => 'feature', 'repo' => ['full_name' => 'acme/app']],
        'base' => ['sha' => 'base-sha', 'ref' => 'main'],
    ];
}

/**
 * @param  list<array<string, mixed>>  $checkRuns
 * @param  array<string, mixed>|null  $pullRequest  null when GitHub does not know it
 */
function fakeRoundGitHub(?array $pullRequest = null, array $checkRuns = [], int $status = 200): void
{
    Http::fake(gitHubTokenFake() + [
        'api.github.com/app' => Http::response(['slug' => 'yak-bot']),
        'api.github.com/repos/acme/app/pulls/7' => Http::response($pullRequest ?? [], $status),
        'api.github.com/repos/acme/app/commits/*/check-runs*' => Http::response(['check_runs' => $checkRuns]),
        'api.github.com/repos/acme/app/compare/*' => Http::response([]),
        'api.github.com/repos/acme/app/git/commits/*' => Http::response([]),
        'api.github.com/repos/acme/app/pulls/7/*' => Http::response([]),
        'api.github.com/repos/acme/app/issues/7/comments' => Http::response([], 201),
    ]);
}

function startRound(string $trigger = 'threads_resolved'): bool
{
    return app(StartSecondRound::class)->handle(test()->repository->fresh(), roundPullRequest(), $trigger);
}

function queuedRoundReviews(): int
{
    return YakTask::where('mode', TaskMode::Review)->where('external_id', 'https://github.com/acme/app/pull/7')->where('status', 'pending')->count();
}

/** @return list<string> */
function answersOnPullRequest(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/issues/7/comments'))
        ->map(fn (array $pair): string => (string) $pair[0]['body'])->values()->all();
}

function answerReviewRequest(): void
{
    app()->call([new AnswerReviewRequestJob(test()->repository->id, 7), 'handle']);
}

function stoppedReviewTask(): void
{
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'app', 'pr_url' => 'https://github.com/acme/app/pull/7', 'external_id' => 'https://github.com/acme/app/pull/7', 'status' => TaskStatus::Failed]);
}

function holdInThread(): void
{
    ThreadRepository::factory()->for(Thread::factory())->create(['repo' => 'acme/app', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/app/pull/7']);
}

it('starts a second round at level 2 for findings with no comment rows, once for each head', function () {
    fakeRoundGitHub();
    expect(startRound())->toBeTrue()->and(queuedRoundReviews())->toBe(1);

    PrReview::factory()->create([
        'yak_task_id' => $this->review->yak_task_id,
        'repo' => 'acme/app', 'pr_number' => 7,
        'commit_sha_reviewed' => 'sha-new', 'risk_assessment' => ['event' => 'COMMENT', 'findings_count' => 1],
    ]);
    YakTask::where('external_id', 'https://github.com/acme/app/pull/7')->delete();

    expect(startRound())->toBeFalse()->and(queuedRoundReviews())->toBe(0);
});

it('starts no second round', function (string $reason, string $trigger = 'threads_resolved') {
    fakeRoundGitHub();
    match ($reason) {
        'level 1' => $this->repository->update(['approval_level' => 1]),
        'no findings' => $this->review->update(['risk_assessment' => ['event' => 'APPROVE', 'reasons' => []]]),
        'stopped review' => stoppedReviewTask(),
    };

    expect(startRound($trigger))->toBeFalse()->and(queuedRoundReviews())->toBe(0);
})->with([
    'level 1' => ['level 1'],
    'no findings' => ['no findings'],
    'stopped review, on resolved threads' => ['stopped review'],
    'stopped review, after a quiet period' => ['stopped review', 'quiet_period'],
]);

it('leaves a pull request a thread holds to the address turn, never to a quiet period', function () {
    holdInThread();
    fakeRoundGitHub(roundPullRequest(), [['status' => 'completed']]);

    app()->call([new QuietPeriodReviewJob($this->repository->id, 7, 'sha-new'), 'handle']);

    expect(queuedRoundReviews())->toBe(0)
        ->and(startRound('threads_resolved'))->toBeTrue();
});

it('reviews only the new commits of a held pull request after an address turn, with no deep review forced', function () {
    fakeRoundGitHub();
    holdInThread();

    $task = app(EnqueuePrReview::class)->dispatchReReview($this->repository->fresh(), roundPullRequest(headSha: 'sha-after-turn'));
    $context = json_decode((string) $task->context, true);

    expect($context['review_scope'])->toBe('incremental')
        ->and($context['incremental_base_sha'])->toBe('sha-old')
        ->and($context)->not->toHaveKey('deep_review');
});

it('starts no review from a comment when the shared review gates refuse the pull request', function (string $gate) {
    fakeRoundGitHub();
    $pullRequest = roundPullRequest();
    match ($gate) {
        'disabled' => $this->repository->update(['pr_review_enabled' => false]),
        'draft' => $pullRequest['draft'] = true,
        'written by Yak' => $pullRequest['user'] = ['login' => app(AppService::class)->appBotLogin()],
    };
    config()->set('yak.pr_review.self_review_enabled', false);

    $answer = app(StartSecondRound::class)->forComment($this->repository->fresh(), $pullRequest);

    expect(queuedRoundReviews())->toBe(0)
        ->and($answer)->toStartWith('No review started: ');
})->with(['disabled', 'draft', 'written by Yak']);

it('starts the quiet period review only when the head is unchanged and the other checks are done', function (string $headSha, array $checkRuns, int $expected) {
    fakeRoundGitHub(roundPullRequest(headSha: $headSha), $checkRuns);

    app()->call([new QuietPeriodReviewJob($this->repository->id, 7, 'sha-new'), 'handle']);

    expect(queuedRoundReviews())->toBe($expected);
})->with([
    'quiet' => ['sha-new', [['status' => 'completed']], 1],
    'head moved' => ['sha-newer', [['status' => 'completed']], 0],
    'check running' => ['sha-new', [['status' => 'completed'], ['status' => 'in_progress']], 0],
    'only the Yak review check running' => ['sha-new', [['status' => 'completed'], ['name' => 'Yak review', 'status' => 'in_progress']], 1],
    'a Yak review check of another app running' => ['sha-new', [['status' => 'completed'], ['name' => 'Yak review', 'status' => 'in_progress', 'app' => ['id' => 5, 'slug' => 'other-ci']]], 0],
]);

it('starts the second round of resolved threads from its job, unless the repository is inactive', function (bool $isActive, int $expected) {
    $this->repository->update(['is_active' => $isActive]);
    fakeRoundGitHub(roundPullRequest());

    app()->call([new StartSecondRoundJob($this->repository->id, 7, 'threads_resolved'), 'handle']);

    expect(queuedRoundReviews())->toBe($expected);
})->with(['active' => [true, 1], 'inactive' => [false, 0]]);

it('runs a stopped review again on /yak review, at level 1 too', function () {
    $this->review->delete();
    $this->repository->update(['approval_level' => 1]);
    stoppedReviewTask();
    fakeRoundGitHub(roundPullRequest());

    answerReviewRequest();

    expect(queuedRoundReviews())->toBe(1)
        ->and(answersOnPullRequest())->toBe([]);
});

it('runs the review of a reviewed commit again only when its Claude account stopped the deep review', function (?string $stoppedBy, int $expected) {
    TaskRun::factory()->create(['yak_task_id' => $this->review->yak_task_id, 'kind' => TaskRunKind::Review]);
    TaskRun::factory()->create(['yak_task_id' => $this->review->yak_task_id, 'kind' => TaskRunKind::ReviewDeep, 'error_subtype' => $stoppedBy]);
    YakTask::query()->whereKey($this->review->yak_task_id)->update(['pr_url' => 'https://github.com/acme/app/pull/7', 'status' => TaskStatus::Success]);
    fakeRoundGitHub(roundPullRequest(headSha: 'sha-old'));

    answerReviewRequest();

    expect(queuedRoundReviews())->toBe($expected);
})->with(['usage limit' => ['usage_limit', 1], 'broken secret' => ['auth_failed', 1], 'finished' => [null, 0]]);

it('answers /yak review when no review starts', function (?array $changes, string $headSha, string $answer) {
    fakeRoundGitHub($changes === null ? null : roundPullRequest($changes, $headSha), status: $changes === null ? 404 : 200);

    answerReviewRequest();

    expect(queuedRoundReviews())->toBe(0)
        ->and(answersOnPullRequest())->toHaveCount(1)
        ->and(answersOnPullRequest()[0])->toContain($answer);
})->with([
    'head already reviewed' => [[], 'sha-old', 'I already reviewed sha-old, and nothing was pushed since.'],
    'closed' => [['state' => 'closed'], 'sha-new', 'No review started: this pull request is closed.'],
    'missing' => [null, 'sha-new', 'No review started: GitHub did not return this pull request.'],
]);

it('answers a second /yak review while the first review is still queued', function () {
    fakeRoundGitHub(roundPullRequest());

    answerReviewRequest();
    answerReviewRequest();

    expect(queuedRoundReviews())->toBe(1)
        ->and(answersOnPullRequest())->toBe(['A review of this commit is already running.']);
});

it('fails for a retry when GitHub fails, and says so when it never answers', function () {
    fakeRoundGitHub([], status: 502);

    expect(answerReviewRequest(...))->toThrow(RequestException::class)
        ->and(answersOnPullRequest())->toBe([]);

    (new AnswerReviewRequestJob($this->repository->id, 7))->failed(new RuntimeException('GitHub returned 502'));

    expect(answersOnPullRequest())->toBe(['No review started: GitHub did not answer. Try `/yak review` again in a few minutes.']);
});
