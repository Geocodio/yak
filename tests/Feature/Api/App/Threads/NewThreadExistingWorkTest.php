<?php

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\ThreadVisibility;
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

const EXISTING_WORK_SEND_KEY = '7a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';

beforeEach(function () {
    Queue::fake();
    Storage::fake('artifacts');
    config()->set('yak.channels.github.installation_id', 42);
    GitHubInstallationToken::query()->create(['installation_id' => 42, 'token' => 'ghs_x', 'expires_at' => now()->addHour()]);
    $this->user = User::factory()->create(['name' => 'Test person']);
    $this->headers = phoneHeadersFor($this->user) + ['Accept' => 'application/json'];
    Repository::factory()->create(['slug' => 'example/web', 'default_branch' => 'main']);
    $resolver = Mockery::mock(ClaudeAccountResolver::class);
    $resolver->shouldReceive('forNewThread')->andReturnUsing(
        fn (User $starter) => new ResolvedAccount(ClaudeAccount::factory()->create(['owner_user_id' => $starter->id]), 'sonnet'),
    );
    app()->instance(ClaudeAccountResolver::class, $resolver);
});

/** @return array<string, mixed> */
function openPullRequestAnswer(array $overrides = []): array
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

/** Fakes the pull request endpoint with the answer that `$answer` holds when the request arrives. */
function fakePullRequestWith(ArrayObject $answer): void
{
    Http::fake(['api.github.com/repos/example/web/pulls/412' => fn () => Http::response($answer['body'], $answer['status'])]);
}

/** @param array<string, mixed> $input */
function startFromExistingWork(array $input, string $sendKey = EXISTING_WORK_SEND_KEY): TestResponse
{
    return test()->postJson('/api/app/v1/threads', ['repo' => 'example/web', 'mode' => 'fix', 'description' => 'Finish the hero', 'send_key' => $sendKey, ...$input], test()->headers);
}

function startedThread(TestResponse $response): Thread
{
    return Thread::query()->withoutVisibilityScope()->where('public_id', $response->json('id'))->firstOrFail();
}

/** The job GitHub is asked in runs after the response; this runs it as a worker would and returns the thread with its run. */
function resolvedThread(TestResponse $response): array
{
    $job = Queue::pushed(ResolveExistingWorkJob::class)->last();
    app()->call([$job, 'handle']);
    $thread = startedThread($response)->refresh();

    return [$thread, ActionRuns::latest($thread, ResolveExistingWorkJob::KIND)];
}

it('creates the thread without asking GitHub, then continues a pull request in a job', function () {
    Http::fake(['api.github.com/repos/example/web/pulls/412' => Http::response(openPullRequestAnswer())]);

    $response = startFromExistingWork(['pull_request' => 412])->assertCreated();

    Http::assertNothingSent();
    expect(startedThread($response)->branch)->toBeNull();

    [$thread, $run] = resolvedThread($response);

    expect($run->status)->toBe('done')
        ->and($thread->started_from_pull_request)->toBe(412)
        ->and($thread->branch)->toBe('try-new-hero')
        ->and($thread->builds_on_existing_branch)->toBeTrue()
        ->and($thread->primaryRepository->pull_request_number)->toBe(412);
});

it('continues a pull request named through an old repository name', function () {
    RepositorySlugAlias::query()->create(['repository_id' => Repository::query()->where('slug', 'example/web')->value('id'), 'slug' => 'example/old-web']);
    Http::fake(['api.github.com/repos/example/web/pulls/412' => Http::response(openPullRequestAnswer())]);

    [$thread] = resolvedThread(startFromExistingWork(['repo' => 'example/old-web', 'pull_request' => 412])->assertCreated());

    expect($thread->started_from_pull_request)->toBe(412)->and($thread->repo)->toBe('example/web');
});

it('continues a branch', function () {
    Http::fake([
        'api.github.com/repos/example/web/branches/*' => Http::response(['commit' => ['sha' => str_repeat('b', 40)]]),
        'api.github.com/repos/example/web/pulls?*' => Http::response([]),
    ]);

    [$thread] = resolvedThread(startFromExistingWork(['branch' => 'try-new-hero'])->assertCreated());

    expect($thread->branch)->toBe('try-new-hero')
        ->and($thread->builds_on_existing_branch)->toBeTrue()
        ->and($thread->started_from_pull_request)->toBeNull();
});

it('continues the open pull request of a branch', function () {
    Http::fake([
        'api.github.com/repos/example/web/branches/*' => Http::response(['commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/example/web/pulls?*' => Http::response([openPullRequestAnswer()]),
    ]);

    [$thread] = resolvedThread(startFromExistingWork(['branch' => 'try-new-hero'])->assertCreated());

    expect($thread->started_from_pull_request)->toBe(412)->and($thread->primaryRepository->pull_request_number)->toBe(412);
});

it('fails the run of a pull request that Yak cannot continue, with the reason', function (array $pullRequest, string $message) {
    Http::fake(['api.github.com/repos/example/web/pulls/412' => Http::response($pullRequest)]);

    [$thread, $run] = resolvedThread(startFromExistingWork(['pull_request' => 412])->assertCreated());

    expect($run->status)->toBe('failed')->and($run->message)->toBe($message)->and($thread->branch)->toBeNull();
})->with([
    'closed' => [fn () => openPullRequestAnswer(['state' => 'closed']), 'Pull request #412 is not open.'],
    'from a fork' => [fn () => openPullRequestAnswer(['head' => ['repo' => ['full_name' => 'someone/web']]]), 'Pull request #412 comes from a fork, and Yak cannot push to a fork.'],
]);

it('refuses a pull request together with a branch', function () {
    startFromExistingWork(['pull_request' => 412, 'branch' => 'try-new-hero'])->assertUnprocessable();

    expect(Thread::query()->withoutVisibilityScope()->count())->toBe(0);
});

it('fails the run when GitHub does not answer, and a retry can succeed', function () {
    Exceptions::fake();
    $answer = new ArrayObject(['body' => [], 'status' => 500]);
    fakePullRequestWith($answer);

    $response = startFromExistingWork(['pull_request' => 412])->assertCreated();
    [, $run] = resolvedThread($response);

    expect($run->status)->toBe('failed')->and($run->message)->toBe(ExistingWorkUnavailable::MESSAGE);
});

it('answers a repeated send with the same thread although GitHub is down now', function () {
    $answer = new ArrayObject(['body' => openPullRequestAnswer(), 'status' => 200]);
    fakePullRequestWith($answer);
    $first = startFromExistingWork(['pull_request' => 412])->assertCreated();

    $answer['body'] = [];
    $answer['status'] = 500;
    $second = startFromExistingWork(['pull_request' => 412])->assertCreated();

    expect($second->json('id'))->toBe($first->json('id'))->and(Thread::query()->withoutVisibilityScope()->count())->toBe(1);
    Queue::assertPushed(ResolveExistingWorkJob::class, 1);
});

it('keeps the files of a thread whose work cannot be continued, because the thread exists', function () {
    Http::fake(['api.github.com/repos/example/web/pulls/412' => Http::response(openPullRequestAnswer(['state' => 'closed']))]);

    startFromExistingWork(['pull_request' => 412, 'attachments' => [UploadedFile::fake()->image('shot.png')]])->assertCreated();

    expect(TaskAttachment::query()->count())->toBe(1);
});

it('refuses a branch Yak must not use, with the reason and without asking GitHub', function (string $branch, string $message) {
    Http::fake();

    startFromExistingWork(['branch' => $branch])->assertUnprocessable()->assertJsonPath('details.errors.branch.0', $message);

    Http::assertNothingSent();
    expect(Thread::query()->withoutVisibilityScope()->count())->toBe(0);
})->with([
    'default branch' => ['main', 'Yak does not push to main. Start from a new branch instead.'],
]);

it('fails the run of a branch that does not exist', function () {
    Http::fake(['api.github.com/repos/example/web/branches/*' => Http::response([], 404)]);

    [, $run] = resolvedThread(startFromExistingWork(['branch' => 'gone'])->assertCreated());

    expect($run->status)->toBe('failed')->and($run->message)->toBe('The branch gone does not exist in example/web.');
});

it('lists open work for the app', function () {
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['repository' => [
        'named' => null,
        'pullRequests' => ['totalCount' => 1, 'nodes' => [['number' => 1, 'title' => 'Change 1', 'url' => 'https://github.com/example/web/pull/1', 'state' => 'OPEN', 'isDraft' => false, 'isCrossRepository' => false, 'headRefName' => 'change-1', 'author' => ['login' => 'sam-example']]]],
        'refs' => ['totalCount' => 1, 'nodes' => [['name' => 'spare', 'associatedPullRequests' => ['totalCount' => 0]]]],
    ]]])]);

    // The first answer only queues the read; the app asks again.
    $this->getJson('/api/app/v1/threads/new/existing-work?repo=example/web', $this->headers)->assertOk()->assertJsonPath('state', 'loading')->assertJsonPath('pullRequests', []);
    Http::assertNothingSent();
    runRemoteReads();

    $this->getJson('/api/app/v1/threads/new/existing-work?repo=example/web', $this->headers)->assertOk()
        ->assertJsonStructure(['defaultBranch', 'pullRequests', 'branches', 'hasMore', 'state'])
        ->assertJsonPath('pullRequests.0.number', 1)
        ->assertJsonPath('branches.0.name', 'spare');
});

it('hides a private thread\'s title in the list', function () {
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['repository' => [
        'named' => null,
        'pullRequests' => ['totalCount' => 1, 'nodes' => [['number' => 1, 'title' => 'Change 1', 'url' => 'https://github.com/example/web/pull/1', 'state' => 'OPEN', 'isDraft' => false, 'isCrossRepository' => false, 'headRefName' => 'change-1', 'author' => ['login' => 'sam-example']]]],
        'refs' => ['totalCount' => 0, 'nodes' => []],
    ]]])]);
    $hidden = Thread::factory()->create(['repo' => 'example/web', 'title' => 'Secret plan', 'visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create(['name' => 'Priya Shah'])->id, 'last_activity_at' => now()]);
    ThreadRepository::factory()->create(['thread_id' => $hidden->id, 'repo' => 'example/web', 'pull_request_number' => 1]);

    $this->getJson('/api/app/v1/threads/new/existing-work?repo=example/web', $this->headers)->assertOk();
    runRemoteReads();
    $response = $this->getJson('/api/app/v1/threads/new/existing-work?repo=example/web', $this->headers)->assertOk()
        ->assertJsonPath('pullRequests.0.thread.title', null)
        ->assertJsonPath('pullRequests.0.thread.isVisible', false);

    expect($response->getContent())->not->toContain('Secret plan');
});

it('answers 503 with a code when GitHub does not answer for the list', function () {
    Http::fake(['api.github.com/graphql' => Http::response([], 502)]);

    $this->getJson('/api/app/v1/threads/new/existing-work?repo=example/web', $this->headers)->assertOk();
    runRemoteReads();
    $this->getJson('/api/app/v1/threads/new/existing-work?repo=example/web', $this->headers)->assertStatus(503)
        ->assertJsonPath('error', 'github_unavailable')
        ->assertJsonPath('message', ExistingWorkUnavailable::MESSAGE);
});

it('refuses the list without a device token', function () {
    $this->getJson('/api/app/v1/threads/new/existing-work?repo=example/web', ['X-Yak-Protocol' => '1'])->assertUnauthorized();
});
