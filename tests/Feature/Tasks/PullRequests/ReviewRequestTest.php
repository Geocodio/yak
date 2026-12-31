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
use App\Services\TaskJobResolver;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 99);
    config()->set('yak.channels.github.app_bot_login', 'yak-bot[bot]');
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    Bus::fake();
    $this->repository = Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'pr_review_enabled' => true, 'is_active' => true, 'approval_level' => 2]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function tasksG1Pull(array $overrides = []): array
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

/** GitHub answers for the author's permission and for the pull request itself. */
function tasksG1GitHubKnows(string $role = 'write', array $pull = []): void
{
    Http::fake([
        'api.github.com/repos/acme/web/collaborators/sam/permission' => Http::response(['role_name' => $role, 'user' => ['id' => 4004]]),
        'api.github.com/repos/acme/web/pulls/5' => Http::response(tasksG1Pull($pull)),
    ]);
}

/** @param  array<string, mixed>  $attributes */
function tasksG1ReviewTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create($attributes + [
        'mode' => TaskMode::Review,
        'repo' => 'acme/web',
        'pr_url' => 'https://github.com/acme/web/pull/5',
        'external_id' => 'https://github.com/acme/web/pull/5',
        'status' => 'success',
        'context' => json_encode(['pr_number' => 5, 'head_sha' => 'old-sha']),
    ]);
}

function tasksG1Reviews(): int
{
    return YakTask::where('mode', TaskMode::Review)->count();
}

it('queues one review for a pull request of a writer, with its head and base', function () {
    tasksG1GitHubKnows();
    $enqueue = app(EnqueuePrReview::class);

    $task = $enqueue->dispatch($this->repository, tasksG1Pull(), 'full');

    expect($task)->description->toBe('Check PR #5: Change')->branch_name->toBe('feature')->external_id->toBe('https://github.com/acme/web/pull/5')->repo->toBe('acme/web')
        ->and(json_decode($task->context, true))->toMatchArray(['pr_number' => 5, 'head_sha' => 'head-sha', 'head_ref' => 'feature', 'base_sha' => 'base-sha', 'base_ref' => 'main', 'author' => 'sam', 'review_scope' => 'full', 'incremental_base_sha' => null]);
    Bus::assertDispatched(TaskJobResolver::jobClass($task));

    expect($enqueue->dispatch($this->repository, tasksG1Pull(), 'full'))->toBeNull()
        ->and($enqueue->dispatch($this->repository, tasksG1Pull(['head' => ['sha' => 'next-sha']]), 'full'))->not->toBeNull()
        ->and(tasksG1Reviews())->toBe(2);
});

it('reviews a linked Yak user or a bot of a private repository without asking GitHub', function (array $user) {
    linkGitHubPerson(4004);
    Http::fake();

    expect(app(EnqueuePrReview::class)->dispatch($this->repository, tasksG1Pull(['user' => $user]), 'full'))->not->toBeNull();
    Http::assertNothingSent();
})->with([
    'linked person' => [['login' => 'sam', 'id' => 4004]],
    'bot' => [['login' => 'yak-bot[bot]', 'id' => 1, 'type' => 'Bot']],
]);

it('holds the job of a review until the repository is set up', function () {
    Http::fake();
    $this->repository->update(['setup_status' => 'running', 'sandbox_snapshot' => null]);

    expect(app(EnqueuePrReview::class)->dispatch($this->repository, tasksG1Pull(['user' => ['type' => 'Bot']]), 'full'))->not->toBeNull();
    Bus::assertNothingDispatched();
});

it('does not review a bot pull request of a repository that counts as public', function (?string $visibility) {
    Http::fake();
    $this->repository->update(['github_visibility' => $visibility]);
    $pull = tasksG1Pull(['user' => ['login' => 'dependency-bot[bot]', 'id' => 1, 'type' => 'Bot']]);

    expect(app(EnqueuePrReview::class)->dispatch($this->repository, $pull, 'full'))->toBeNull()
        ->and(app(EnqueuePrReview::class)->originSkipReason($this->repository, $pull))->toBe('a bot pull request in a public repo is not checked');
})->with(['public', 'unknown' => null]);

it('refuses a pull request that is not from a branch of the repository or not from an allowed person', function (string $role, array $head) {
    tasksG1GitHubKnows($role);
    $pull = tasksG1Pull();
    $pull['head']['repo'] = $head === [] ? null : $head;
    $enqueue = app(EnqueuePrReview::class);

    expect($enqueue->skipReason($this->repository, $pull))->not->toBeNull()
        ->and($enqueue->dispatch($this->repository, $pull, 'full'))->toBeNull()
        ->and($enqueue->dispatchReReview($this->repository, $pull))->toBeNull()
        ->and(tasksG1Reviews())->toBe(0);
})->with([
    'fork' => ['write', ['full_name' => 'someone/web']],
    'fork with the same name in other case' => ['write', ['full_name' => 'Someone/Web']],
    'deleted fork' => ['write', []],
    'outside author' => ['read', ['full_name' => 'acme/web']],
]);

it('does not review a bot pull request from a fork', function () {
    $pull = tasksG1Pull(['user' => ['login' => 'yak-bot[bot]', 'type' => 'Bot'], 'head' => ['repo' => ['full_name' => 'someone/web']]]);

    expect(app(EnqueuePrReview::class)->dispatch($this->repository, $pull, 'full'))->toBeNull();
});

it('leaves drafts and pull requests Yak opened as a person unreviewed', function (string $case) {
    config()->set('yak.pr_review.self_review_enabled', false);
    tasksG1GitHubKnows();
    ThreadRepository::factory()->create(['repo' => 'acme/web', 'pull_request_number' => 6, 'pull_request_url' => 'https://github.com/acme/web/pull/6', 'pull_request_opened_by_yak' => true]);
    $pull = tasksG1Pull($case === 'draft' ? ['draft' => true] : ['number' => 6]);

    expect(app(EnqueuePrReview::class)->skipReason($this->repository, $pull))->toBe($case === 'draft' ? 'draft PR' : 'yak-authored PR')
        ->and(app(EnqueuePrReview::class)->dispatchReReview($this->repository, $pull))->toBeNull();
})->with(['draft', 'yak']);

it('compares the head and base repository by id when the payload has both', function () {
    $renamed = tasksG1Pull(['head' => ['repo' => ['full_name' => 'acme/renamed', 'id' => 7]], 'base' => ['repo' => ['id' => 7]]]);

    expect($this->repository->opensFromFork($renamed))->toBeFalse();
});

it('starts no second round for a fork pull request', function () {
    tasksG1GitHubKnows();
    PrReview::factory()->create(['yak_task_id' => tasksG1ReviewTask(), 'repo' => 'acme/web', 'pr_number' => 5, 'pr_url' => 'https://github.com/acme/web/pull/5', 'commit_sha_reviewed' => 'old-sha', 'risk_assessment' => ['event' => 'COMMENT', 'findings_count' => 1]]);

    $started = app(StartSecondRound::class)->handle($this->repository, tasksG1Pull(['head' => ['repo' => ['full_name' => 'someone/web']]]), 'comment');

    expect($started)->toBeFalse()->and(tasksG1Reviews())->toBe(1);
});

it('reviews the open pull requests that need it and counts the others', function (bool $selfReview) {
    config()->set('yak.pr_review.self_review_enabled', $selfReview);
    linkGitHubPerson(4004);
    Http::fake(['api.github.com/repos/acme/web/collaborators/outside/permission' => Http::response(['role_name' => 'read', 'user' => ['id' => 9]])]);
    tasksG1ReviewTask(['status' => 'pending', 'external_id' => 'https://github.com/acme/web/pull/1', 'context' => json_encode(['head_sha' => 'head-sha'])]);
    $pull = fn (int $number, array $more = []) => tasksG1Pull($more + ['number' => $number, 'html_url' => "https://github.com/acme/web/pull/{$number}"]);
    $this->mock(GitHubAppService::class, function ($github) use ($pull): void {
        $github->shouldReceive('appBotLogin')->andReturn('yak-bot[bot]');
        $github->shouldReceive('repositoryPermission', 'collaboratorPermission')->andReturn('read');
        $github->shouldReceive('listOpenPullRequests')->with(99, 'acme/web')->andReturn([
            $pull(1),
            $pull(2),
            $pull(3, ['draft' => true]),
            $pull(4, ['user' => ['login' => 'yak-bot[bot]', 'type' => 'Bot']]),
            $pull(5, ['head' => ['repo' => ['full_name' => 'someone/web']]]),
            $pull(6, ['user' => ['login' => 'outside', 'id' => 9]]),
        ]);
    });

    $outcome = app(ApplyPrReviewToOpenPulls::class)($this->repository);

    expect($outcome)->toBe(['queued' => $selfReview ? 2 : 1, 'alreadyReviewing' => 1, 'skipped' => $selfReview ? 3 : 4, 'totalOpen' => 6]);
})->with(['self review off' => false, 'self review on' => true]);

it('asks for an incremental check after an earlier one and for a full one otherwise', function (?string $reviewed) {
    tasksG1GitHubKnows(pull: ['head' => ['sha' => 'new-head-sha']]);
    $task = tasksG1ReviewTask();
    if ($reviewed !== null) {
        PrReview::factory()->create(['yak_task_id' => $task->id, 'repo' => 'acme/web', 'pr_number' => 5, 'pr_url' => $task->pr_url, 'commit_sha_reviewed' => $reviewed, 'review_scope' => 'full']);
    }

    $outcome = app(RequestReReview::class)($task);

    expect($outcome)->isError->toBeFalse()->sentence->toBe('New check requested. A fresh check is now running for this PR -- this page updates live as it progresses.')
        ->and($outcome->task->id)->not->toBe($task->id)
        ->and(json_decode($outcome->task->context, true))->toMatchArray(['head_sha' => 'new-head-sha', 'review_scope' => $reviewed === null ? 'full' : 'incremental', 'incremental_base_sha' => $reviewed]);
})->with(['reviewed before' => 'previously-reviewed-sha', 'never reviewed' => null]);

it('requests a check from the task that opened the pull request', function () {
    tasksG1GitHubKnows();
    $task = YakTask::factory()->create(['mode' => TaskMode::Fix, 'repo' => 'acme/web', 'pr_url' => 'https://github.com/acme/web/pull/5', 'pr_number' => 5]);

    $outcome = app(RequestReReview::class)($task);

    expect($outcome)->isError->toBeFalse()->sentence->toBe('Check requested. Yak is now checking this PR -- this page updates live as it progresses.')
        ->and(YakTask::where('mode', TaskMode::Review)->sole()->pr_url)->toBe('https://github.com/acme/web/pull/5');
});

it('shows the check that already runs for this head', function () {
    tasksG1GitHubKnows();
    $task = tasksG1ReviewTask();
    $running = tasksG1ReviewTask(['status' => 'running', 'context' => json_encode(['pr_number' => 5, 'head_sha' => 'head-sha'])]);

    $outcome = app(RequestReReview::class)($task);

    expect($outcome)->isError->toBeTrue()->sentence->toBe("A new check of this PR is already in progress. Showing the run that's already underway.")
        ->and($outcome->task->is($running))->toBeTrue()
        ->and(tasksG1Reviews())->toBe(2);
});

it('says why a pull request cannot be checked again and stays on the task', function (array $pull, string $sentence) {
    tasksG1GitHubKnows(pull: $pull);
    $task = tasksG1ReviewTask();

    $outcome = app(RequestReReview::class)($task);

    expect($outcome)->isError->toBeTrue()->sentence->toContain($sentence)
        ->and($outcome->task->is($task))->toBeTrue()
        ->and(tasksG1Reviews())->toBe(1);
})->with([
    'closed' => [['state' => 'closed'], "This pull request isn't open for review"],
    'draft' => [['draft' => true], "This pull request isn't open for review"],
    'fork' => [['head' => ['repo' => ['full_name' => 'someone/web']]], 'pull requests from forks are not checked'],
]);

it('404s when the task has no reviewable pull request', function (array $task, array $repository) {
    $this->repository->update($repository);

    expect(fn () => app(RequestReReview::class)(tasksG1ReviewTask($task)))->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(404));
})->with([
    'no pull request address' => [['pr_url' => null], []],
    'no pull request number' => [['context' => null], []],
    'reviews off' => [[], ['pr_review_enabled' => false]],
    'repository inactive' => [[], ['is_active' => false]],
]);

it('answers 502 when GitHub does not return the pull request', function () {
    Http::fake(['api.github.com/repos/acme/web/pulls/5' => Http::response([])]);

    expect(fn () => app(RequestReReview::class)(tasksG1ReviewTask()))->toThrow(fn (HttpException $e) => expect($e->getStatusCode())->toBe(502));
});

it('does not review for a repository that is switched off or has reviews off', function (string $column, string $reason) {
    Http::fake();
    $this->repository->update([$column => false]);
    $pull = tasksG1Pull(['user' => ['type' => 'Bot']]);

    expect(app(EnqueuePrReview::class)->skipCode($this->repository, $pull)?->value)->toBe($reason)
        ->and(app(EnqueuePrReview::class)->dispatchReReview($this->repository, $pull))->toBeNull();
})->with([
    'inactive' => ['is_active', 'repository_inactive'],
    'reviews off' => ['pr_review_enabled', 'review_disabled'],
]);

it('says in one sentence what happened to the open pull requests', function (int $queued, int $already, int $skipped, string $sentence) {
    $outcome = ['queued' => $queued, 'alreadyReviewing' => $already, 'skipped' => $skipped, 'totalOpen' => $queued + $already + $skipped];

    expect(ApplyPrReviewToOpenPulls::sentence($outcome, 'acme/web'))->toBe($sentence);
})->with([
    'nothing open' => [0, 0, 0, 'acme/web has no open pull requests.'],
    'one queued' => [1, 0, 0, 'Queued a check for 1 open PR.'],
    'queued and one running' => [2, 1, 0, 'Queued checks for 2 open PRs. 1 more is already being checked.'],
    'queued and more running' => [1, 2, 0, 'Queued a check for 1 open PR. 2 more are already being checked.'],
    'one running' => [0, 1, 0, '1 open PR is already being checked. Nothing new to queue.'],
    'more running' => [0, 2, 1, '2 open PRs are already being checked. Nothing new to queue.'],
    'one skipped' => [0, 0, 1, 'No PRs to check. 1 open PR is a draft, a fork or opened by Yak.'],
    'more skipped' => [0, 0, 2, 'No PRs to check. 2 open PRs are drafts, forks or opened by Yak.'],
]);
