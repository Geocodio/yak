<?php

use App\Actions\ApplyPrReviewToOpenPulls;
use App\Actions\EnqueuePrReview;
use App\Actions\RequestReReview;
use App\Actions\StartSecondRound;
use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\TaskMode;
use App\Models\GitHubInstallationToken;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 99);
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    Cache::flush();
    Bus::fake();
    $this->repository = Repository::factory()->create([
        'slug' => 'acme/web',
        'github_full_name' => 'acme/web',
        'pr_review_enabled' => true,
        'is_active' => true,
        'approval_level' => 2,
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function originPullRequest(array $overrides = []): array
{
    return array_replace_recursive([
        'number' => 5,
        'state' => 'open',
        'draft' => false,
        'html_url' => 'https://github.com/acme/web/pull/5',
        'title' => 'Change',
        'user' => ['login' => 'sam', 'id' => 4004, 'type' => 'User'],
        'head' => ['ref' => 'feature', 'sha' => 'head-sha', 'repo' => ['full_name' => 'acme/web']],
        'base' => ['ref' => 'main', 'sha' => 'base-sha'],
    ], $overrides);
}

function fakeAuthorPermission(string $role): void
{
    Http::fake([
        'api.github.com/repos/acme/web/collaborators/sam/permission' => Http::response(['role_name' => $role, 'user' => ['id' => 4004]]),
        'api.github.com/*' => Http::response([]),
    ]);
}

function reviewTaskCount(): int
{
    return YakTask::where('mode', TaskMode::Review)->count();
}

it('reviews a pull request from a writer on a branch of the repository', function () {
    fakeAuthorPermission('write');

    expect(app(EnqueuePrReview::class)->dispatch($this->repository, originPullRequest(), 'full'))->not->toBeNull();
});

it('reviews a pull request from a linked Yak user without asking GitHub', function () {
    linkGitHubPerson(4004);
    Http::fake();

    expect(app(EnqueuePrReview::class)->dispatch($this->repository, originPullRequest(), 'full'))->not->toBeNull();
    Http::assertNothingSent();
});

it('reviews a bot pull request on a branch of the repository', function () {
    Http::fake();
    $pullRequest = originPullRequest(['user' => ['login' => 'yak-bot[bot]', 'id' => 1, 'type' => 'Bot']]);

    expect(app(EnqueuePrReview::class)->dispatch($this->repository, $pullRequest, 'full'))->not->toBeNull();
});

it('does not review a bot pull request of a repository that counts as public', function (string $visibility) {
    Http::fake();
    $this->repository->update(['github_visibility' => $visibility === 'unknown' ? null : $visibility]);
    $pullRequest = originPullRequest(['user' => ['login' => 'dependency-bot[bot]', 'id' => 1, 'type' => 'Bot']]);

    $task = app(EnqueuePrReview::class)->dispatch($this->repository, $pullRequest, 'full');

    expect($task === null)->toBe($visibility !== 'private')
        ->and(app(EnqueuePrReview::class)->originSkipReason($this->repository, $pullRequest))->toBe($visibility === 'private' ? null : 'a bot pull request in a public repo is not reviewed');
})->with(['public', 'unknown', 'private']);

it('does not review a bot pull request from a fork', function () {
    $pullRequest = originPullRequest(['user' => ['login' => 'yak-bot[bot]', 'type' => 'Bot'], 'head' => ['repo' => ['full_name' => 'someone/web']]]);

    expect(app(EnqueuePrReview::class)->dispatch($this->repository, $pullRequest, 'full'))->toBeNull();
});

it('refuses a pull request that is not from a branch of the repository or not from an allowed person', function (string $case) {
    fakeAuthorPermission($case === 'outside author' ? 'read' : 'write');
    $pullRequest = match ($case) {
        'fork' => originPullRequest(['head' => ['repo' => ['full_name' => 'someone/web']]]),
        'fork with the same name in other case' => originPullRequest(['head' => ['repo' => ['full_name' => 'Someone/Web']]]),
        'deleted fork' => (function () {
            $pullRequest = originPullRequest();
            $pullRequest['head']['repo'] = null;

            return $pullRequest;
        })(),
        'outside author' => originPullRequest(),
    };
    $enqueue = app(EnqueuePrReview::class);

    expect($enqueue->skipReason($this->repository, $pullRequest))->not->toBeNull()
        ->and($enqueue->dispatch($this->repository, $pullRequest, 'full'))->toBeNull()
        ->and($enqueue->dispatchReReview($this->repository, $pullRequest))->toBeNull()
        ->and(reviewTaskCount())->toBe(0);
})->with(['fork', 'fork with the same name in other case', 'deleted fork', 'outside author']);

it('compares the head and base repository by id when the payload has both', function () {
    $renamed = originPullRequest(['head' => ['repo' => ['full_name' => 'acme/renamed', 'id' => 7]], 'base' => ['repo' => ['id' => 7]]]);

    expect($this->repository->opensFromFork($renamed))->toBeFalse();
});

it('starts no second round for a fork pull request', function () {
    fakeAuthorPermission('write');
    PrReview::factory()->create([
        'yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review]),
        'repo' => 'acme/web',
        'pr_number' => 5,
        'pr_url' => 'https://github.com/acme/web/pull/5',
        'commit_sha_reviewed' => 'old-sha',
        'risk_assessment' => ['event' => 'COMMENT', 'findings_count' => 1],
    ]);
    $before = reviewTaskCount();

    $started = app(StartSecondRound::class)->handle($this->repository, originPullRequest(['head' => ['repo' => ['full_name' => 'someone/web']]]), 'comment');

    expect($started)->toBeFalse()->and(reviewTaskCount())->toBe($before);
});

it('counts fork and outside pull requests as skipped when reviews are applied to open pull requests', function () {
    fakeAuthorPermission('read');
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('listOpenPullRequests')->andReturn([
        originPullRequest(['head' => ['repo' => ['full_name' => 'someone/web']]]),
        originPullRequest(['number' => 6, 'html_url' => 'https://github.com/acme/web/pull/6']),
    ]);
    app()->instance(GitHubAppService::class, $github);

    $outcome = app(ApplyPrReviewToOpenPulls::class)($this->repository);

    expect($outcome['skipped'])->toBe(2)->and($outcome['queued'])->toBe(0);
});

it('tells the person on the dashboard that a fork is not reviewed', function () {
    $github = mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(originPullRequest(['head' => ['repo' => ['full_name' => 'someone/web']]]));
    app()->instance(GitHubAppService::class, $github);
    $task = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/web', 'pr_url' => 'https://github.com/acme/web/pull/5', 'context' => json_encode(['pr_number' => 5])]);

    $outcome = app(RequestReReview::class)($task);

    expect($outcome->sentence)->toContain('pull requests from forks are not reviewed')
        ->and(reviewTaskCount())->toBe(1);
});

it('skips a pull request Yak opened as a person', function () {
    config()->set('yak.pr_review.self_review_enabled', false);
    ThreadRepository::factory()->create(['repo' => 'acme/web', 'pull_request_number' => 5, 'pull_request_url' => 'https://github.com/acme/web/pull/5', 'pull_request_opened_by_yak' => true]);

    expect(app(EnqueuePrReview::class)->skipReason($this->repository, originPullRequest()))->toBe('yak-authored PR');
});
