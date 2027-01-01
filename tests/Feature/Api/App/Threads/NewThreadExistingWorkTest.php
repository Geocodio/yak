<?php

use App\DataTransferObjects\ResolvedAccount;
use App\Exceptions\ExistingWorkUnavailable;
use App\Jobs\Threads\ResolveExistingWorkJob;
use App\Models\ClaudeAccount;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\RepositorySlugAlias;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Queue::fake();
    Storage::fake('artifacts');
    config()->set('yak.channels.github.installation_id', 42);
    GitHubInstallationToken::query()->create(['installation_id' => 42, 'token' => 'ghs_x', 'expires_at' => now()->addHour()]);
    $this->headers = phoneHeadersFor(User::factory()->create(['name' => 'Test person'])) + ['Accept' => 'application/json'];
    $this->repository = Repository::factory()->create(['slug' => 'example/web', 'default_branch' => 'main']);
    $resolver = Mockery::mock(ClaudeAccountResolver::class);
    $resolver->shouldReceive('forNewThread')->andReturnUsing(
        fn (User $starter) => new ResolvedAccount(ClaudeAccount::factory()->create(['owner_user_id' => $starter->id]), 'sonnet'),
    );
    app()->instance(ClaudeAccountResolver::class, $resolver);
});

/** @return array<string, mixed> */
function appContinuedPullRequest(array $overrides = []): array
{
    return array_replace_recursive([
        'number' => 412,
        'title' => 'Try a new hero',
        'html_url' => 'https://github.com/example/web/pull/412',
        'state' => 'open',
        'draft' => false,
        'created_at' => '2026-12-01T10:00:00Z',
        'head' => ['ref' => 'try-new-hero', 'sha' => str_repeat('a', 40), 'repo' => ['full_name' => 'example/web']],
        'base' => ['ref' => 'main', 'repo' => ['full_name' => 'example/web']],
    ], $overrides);
}

/** @param array<string, mixed> $input */
function appStartOnExistingWork(array $input): TestResponse
{
    return test()->postJson('/api/app/v1/threads', ['repo' => 'example/web', 'mode' => 'fix', 'description' => 'Finish the hero', 'send_key' => '7a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', ...$input], test()->headers);
}

function appStartedThread(TestResponse $response): Thread
{
    return Thread::query()->withoutVisibilityScope()->where('public_id', $response->json('id'))->firstOrFail();
}

/** Runs the job that asks GitHub, as a worker would, and returns the thread with its run. */
function appResolvedThread(TestResponse $response): array
{
    app()->call([Queue::pushed(ResolveExistingWorkJob::class)->last(), 'handle']);
    $thread = appStartedThread($response)->refresh();

    return [$thread, ActionRuns::latest($thread, ResolveExistingWorkJob::KIND)];
}

it('creates the thread without asking GitHub, then continues the pull request in a job', function (string $repo) {
    RepositorySlugAlias::query()->create(['repository_id' => $this->repository->id, 'slug' => 'example/old-web']);
    Http::fake(['api.github.com/repos/example/web/pulls/412' => Http::response(appContinuedPullRequest())]);

    $response = appStartOnExistingWork(['repo' => $repo, 'pull_request' => 412])->assertCreated();

    Http::assertNothingSent();
    expect(appStartedThread($response)->branch)->toBeNull();

    [$thread, $run] = appResolvedThread($response);

    expect($run->status)->toBe('done')
        ->and($thread->repo)->toBe('example/web')
        ->and($thread->started_from_pull_request)->toBe(412)
        ->and($thread->branch)->toBe('try-new-hero')
        ->and($thread->builds_on_existing_branch)->toBeTrue()
        ->and($thread->primaryRepository->pull_request_number)->toBe(412);
})->with(['the repository' => 'example/web', 'an old name of it' => 'example/old-web']);

it('continues a branch, and the open pull request of the branch when there is one', function (bool $hasPullRequest) {
    Http::fake([
        'api.github.com/repos/example/web/branches/*' => Http::response(['commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/example/web/pulls?*' => Http::response($hasPullRequest ? [appContinuedPullRequest()] : []),
    ]);

    [$thread] = appResolvedThread(appStartOnExistingWork(['branch' => 'try-new-hero'])->assertCreated());

    expect($thread->branch)->toBe('try-new-hero')
        ->and($thread->builds_on_existing_branch)->toBeTrue()
        ->and($thread->started_from_pull_request)->toBe($hasPullRequest ? 412 : null)
        ->and($thread->primaryRepository->pull_request_number)->toBe($hasPullRequest ? 412 : null);
})->with(['without a pull request' => false, 'with one' => true]);

it('fails the run of work that Yak cannot continue, with the reason, and keeps the sent files', function (array $input, array $pullRequest, int $status, string $message) {
    Exceptions::fake();
    Http::fake([
        'api.github.com/repos/example/web/pulls/412' => Http::response($pullRequest === [] ? [] : appContinuedPullRequest($pullRequest), $status),
        'api.github.com/repos/example/web/branches/*' => Http::response([], 404),
    ]);

    [$thread, $run] = appResolvedThread(appStartOnExistingWork($input + ['attachments' => [UploadedFile::fake()->image('shot.png')]])->assertCreated());

    expect($run->status)->toBe('failed')
        ->and($run->message)->toBe($message)
        ->and($thread->branch)->toBeNull()
        ->and(TaskAttachment::count())->toBe(1);
})->with([
    'closed pull request' => [['pull_request' => 412], ['state' => 'closed'], 200, 'Pull request #412 is not open.'],
    'pull request from a fork' => [['pull_request' => 412], ['head' => ['repo' => ['full_name' => 'someone/web']]], 200, 'Pull request #412 comes from a fork, and Yak cannot push to a fork.'],
    'GitHub does not answer' => [['pull_request' => 412], [], 500, ExistingWorkUnavailable::MESSAGE],
    'missing branch' => [['branch' => 'gone'], [], 200, 'The branch gone does not exist in example/web.'],
]);

it('answers a repeated send with the same thread although GitHub is down by then', function () {
    Http::fake([]);
    $first = appStartOnExistingWork(['pull_request' => 412])->assertCreated();

    $second = appStartOnExistingWork(['pull_request' => 412])->assertCreated();

    expect($second->json('id'))->toBe($first->json('id'))->and(Thread::query()->withoutVisibilityScope()->count())->toBe(1);
    Queue::assertPushed(ResolveExistingWorkJob::class, 1);
    Http::assertNothingSent();
});

it('refuses the default branch, and a pull request together with a branch, without asking GitHub', function () {
    Http::fake([]);

    appStartOnExistingWork(['branch' => 'main'])->assertUnprocessable()
        ->assertJsonPath('details.errors.branch.0', 'Yak does not push to main. Start from a new branch instead.');
    appStartOnExistingWork(['pull_request' => 412, 'branch' => 'try-new-hero'])->assertUnprocessable();

    Http::assertNothingSent();
    expect(Thread::query()->withoutVisibilityScope()->count())->toBe(0);
});

it('lists open work from the last read and names nothing of a private thread on it', function () {
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['repository' => [
        'named' => null,
        'pullRequests' => ['totalCount' => 1, 'nodes' => [['number' => 1, 'title' => 'Change 1', 'url' => 'https://github.com/example/web/pull/1', 'state' => 'OPEN', 'isDraft' => false, 'isCrossRepository' => false, 'headRefName' => 'change-1', 'author' => ['login' => 'sam-example']]]],
        'refs' => ['totalCount' => 1, 'nodes' => [['name' => 'spare', 'associatedPullRequests' => ['totalCount' => 0]]]],
    ]]])]);
    $hidden = privateThreadOf(User::factory()->create(), ['repo' => 'example/web', 'title' => 'Quiet plan', 'last_activity_at' => now()]);
    ThreadRepository::factory()->create(['thread_id' => $hidden->id, 'repo' => 'example/web', 'pull_request_number' => 1]);
    $path = '/api/app/v1/threads/new/existing-work?repo=example/web';

    $this->getJson($path, $this->headers)->assertOk()->assertJsonPath('state', 'loading')->assertJsonPath('pullRequests', []);
    Http::assertNothingSent();
    runRemoteReads();

    $response = $this->getJson($path, $this->headers)->assertOk()
        ->assertJsonStructure(['defaultBranch', 'pullRequests', 'branches', 'hasMore', 'state'])
        ->assertJsonPath('pullRequests.0.number', 1)
        ->assertJsonPath('branches.0.name', 'spare')
        ->assertJsonPath('pullRequests.0.thread.title', null)
        ->assertJsonPath('pullRequests.0.thread.isVisible', false);

    expect($response->getContent())->not->toContain('Quiet plan');
});

it('answers 503 with a code when GitHub does not answer for the list', function () {
    Exceptions::fake();
    Http::fake(['api.github.com/graphql' => Http::response([], 502)]);
    $path = '/api/app/v1/threads/new/existing-work?repo=example/web';

    $this->getJson($path, $this->headers)->assertOk();
    runRemoteReads();

    $this->getJson($path, $this->headers)->assertStatus(503)
        ->assertJsonPath('error', 'github_unavailable')
        ->assertJsonPath('message', ExistingWorkUnavailable::MESSAGE);
});
