<?php

use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ExistingWork\ExistingWorkThreads;
use App\Services\Threads\ExistingWork\OpenWorkList;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 42);
    GitHubInstallationToken::query()->create(['installation_id' => 42, 'token' => 'ghs_x', 'expires_at' => now()->addHour()]);
    $this->user = User::factory()->create(['github_login' => 'jane-acme']);
    Repository::factory()->create(['slug' => 'acme/website', 'default_branch' => 'main']);
});

function pullRequestNode(int $number, array $overrides = []): array
{
    return ['number' => $number, 'title' => "Change {$number}", 'url' => "https://github.com/acme/website/pull/{$number}", 'state' => 'OPEN', 'isDraft' => false, 'isCrossRepository' => false, 'headRefName' => "change-{$number}", 'author' => ['login' => 'sam-acme'], ...$overrides];
}

function fakeRepositoryWork(array $pullRequests, array $branches = [], ?array $named = null, array $errors = []): void
{
    Http::fake(['api.github.com/graphql' => Http::response([
        'data' => ['repository' => [
            'named' => $named,
            'pullRequests' => ['totalCount' => count($pullRequests), 'nodes' => $pullRequests],
            'refs' => ['totalCount' => count($branches), 'nodes' => array_map(fn (string $name): array => ['name' => $name, 'associatedPullRequests' => ['totalCount' => $name === 'change-1' ? 1 : 0]], $branches)],
        ]],
        ...($errors === [] ? [] : ['errors' => $errors]),
    ])]);
}

/** The first request of a read only queues it, and the sync queue runs the job at once; the next one has the answer. */
function existingWork(array $query = []): array
{
    $url = route('threads.existing-work', ['repo' => 'acme/website', ...$query]);
    $first = test()->actingAs(test()->user)->getJson($url)->assertOk();

    return $first->json('state') === 'loading' ? test()->getJson($url)->assertOk()->assertJsonPath('state', 'ready')->json() : $first->json();
}

it('lists the open pull requests and the branches without one', function () {
    fakeRepositoryWork([pullRequestNode(1, ['author' => ['login' => 'Jane-Acme'], 'isDraft' => true]), pullRequestNode(2, ['isCrossRepository' => true])], ['main', 'change-1', 'spare', 'bad name;']);

    $work = existingWork();

    expect(array_column($work['pullRequests'], 'isMine', 'number'))->toBe([1 => true, 2 => false])
        ->and($work['pullRequests'][0]['isDraft'])->toBeTrue()
        ->and($work['pullRequests'][1]['isFork'])->toBeTrue()
        ->and(array_column($work['branches'], 'name'))->toBe(['spare'])
        ->and($work['defaultBranch'])->toBe('main')
        ->and($work['hasMore'])->toBeFalse();
});

it('adds the pull request of a pasted link when it is open', function () {
    fakeRepositoryWork([pullRequestNode(1)], named: pullRequestNode(900));
    expect(array_column(existingWork(['number' => 900])['pullRequests'], 'number'))->toBe([1, 900]);
});

it('leaves out a pull request of a pasted link that is closed or does not exist', function (?array $named, array $errors) {
    fakeRepositoryWork([pullRequestNode(1)], named: $named, errors: $errors);
    expect(array_column(existingWork(['number' => 900])['pullRequests'], 'number'))->toBe([1]);
})->with([
    'closed' => [fn () => pullRequestNode(900, ['state' => 'CLOSED']), []],
    'missing' => [null, [['type' => 'NOT_FOUND', 'message' => 'Could not resolve to a PullRequest']]],
]);

it('names the thread that already works on a pull request or a branch', function () {
    fakeRepositoryWork([pullRequestNode(1), pullRequestNode(2), pullRequestNode(3), pullRequestNode(4)], ['spare']);
    $own = Thread::factory()->create(['repo' => 'acme/website', 'title' => 'Pricing work', 'last_activity_at' => now()]);
    ThreadRepository::factory()->create(['thread_id' => $own->id, 'repo' => 'acme/website', 'pull_request_number' => 1]);
    ThreadRepository::factory()->create(['thread_id' => Thread::factory()->closed()->create(['repo' => 'acme/website'])->id, 'repo' => 'acme/website', 'pull_request_number' => 2]);
    $comment = Thread::factory()->create(['repo' => 'acme/website', 'title' => 'A comment']);
    YakTask::factory()->create(['repo' => 'acme/website', 'thread_id' => $comment->id, 'pr_number' => 3, 'targets_external_pr' => true]);
    YakTask::factory()->create(['repo' => 'acme/website', 'thread_id' => Thread::factory()->create(['repo' => 'acme/website'])->id, 'pr_number' => 4, 'mode' => TaskMode::Review]);
    $branch = Thread::factory()->create(['repo' => 'acme/website', 'title' => 'Branch work']);
    ThreadRepository::factory()->create(['thread_id' => $branch->id, 'repo' => 'acme/website', 'branch' => 'spare']);

    $work = existingWork();

    expect(array_map(fn (array $pullRequest): ?string => $pullRequest['thread']['title'] ?? null, $work['pullRequests']))->toBe(['Pricing work', null, 'A comment', null])
        ->and($work['pullRequests'][0]['thread'])->toMatchArray(['id' => $own->public_id, 'isVisible' => true, 'owner' => null])
        ->and($work['branches'][0]['thread']['title'])->toBe('Branch work');
});

it('says who owns a private thread and nothing else about it', function () {
    fakeRepositoryWork([pullRequestNode(1)]);
    $owner = User::factory()->create(['name' => 'Priya Shah']);
    $hidden = Thread::factory()->create(['repo' => 'acme/website', 'title' => 'Secret plan', 'visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id, 'last_activity_at' => now()]);
    ThreadRepository::factory()->create(['thread_id' => $hidden->id, 'repo' => 'acme/website', 'pull_request_number' => 1]);

    expect(existingWork()['pullRequests'][0]['thread'])->toBe(['id' => $hidden->public_id, 'isVisible' => false, 'title' => null, 'lastActiveAt' => null, 'owner' => ['name' => 'Priya Shah', 'firstName' => 'Priya'], 'request' => 'none']);

    $shared = Thread::factory()->create(['repo' => 'acme/website', 'title' => 'Team work', 'last_activity_at' => now()->subDay()]);
    ThreadRepository::factory()->create(['thread_id' => $shared->id, 'repo' => 'acme/website', 'pull_request_number' => 1]);

    expect(existingWork()['pullRequests'][0]['thread']['title'])->toBe('Team work');
});

it('answers with an error that the form can show when GitHub fails', function () {
    Http::fake(['api.github.com/graphql' => Http::response([], 502)]);

    $url = route('threads.existing-work', ['repo' => 'acme/website']);
    $this->actingAs($this->user)->getJson($url)->assertOk()->assertJsonPath('state', 'loading');
    $this->getJson($url)->assertStatus(503)->assertJson(['message' => 'GitHub did not answer. Try again in a moment.', 'error' => 'github_unavailable', 'state' => 'unreachable']);
});

it('answers 404 for a repository a thread cannot be started in', function (Closure $make) {
    $make();

    $this->actingAs($this->user)->getJson(route('threads.existing-work', ['repo' => 'acme/other']))->assertNotFound();
})->with([
    'unknown' => [fn () => fn () => null],
    'switched off' => [fn () => fn () => Repository::factory()->create(['slug' => 'acme/other', 'is_active' => false])],
    'the workspace' => [fn () => fn () => Repository::factory()->create(['slug' => 'acme/other', 'is_workspace' => true])],
]);

it('answers 404 for a repository the person cannot open on GitHub', function () {
    askGitHubWhoOpensRepositories();
    $url = route('threads.existing-work', ['repo' => 'acme/website']);
    Queue::fake();

    $this->actingAs($this->user)->getJson($url)->assertNotFound();
    Queue::assertNothingPushed();
});

it('names no thread to a person who cannot open the repository', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/website', 'last_activity_at' => now()]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/website', 'pull_request_number' => 1, 'branch' => 'spare']);
    askGitHubWhoOpensRepositories();

    expect(app(ExistingWorkThreads::class)->find($this->user, 'acme/website', [1], ['spare']))->toBe(['pullRequests' => [], 'branches' => []]);
});

it('does not ask the personal account of a repository the person cannot open', function () {
    Repository::query()->update(['github_installation_id' => 77, 'github_full_name' => 'acme/website']);
    GitHubInstallationToken::query()->create(['installation_id' => 77, 'token' => 'ghs_personal', 'expires_at' => now()->addHour()]);
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['search' => ['nodes' => []]]])]);
    askGitHubWhoOpensRepositories();

    expect(app(OpenWorkList::class)->fetchMine($this->user))->toBe([]);
    Http::assertNothingSent();
});

it('answers the repository search of the form without asking GitHub, and queues the read', function () {
    Queue::fake();
    $admin = User::factory()->admin()->withGitHub()->create();
    $admin->forceFill(['github_access_token' => 'gho_token'])->save();

    $this->actingAs($admin)->getJson(route('repos.github-search'))->assertOk()->assertJsonPath('state', 'loading')->assertJsonPath('repos', []);
    Queue::assertPushed(RefreshRemoteReadJob::class, 1);

    $this->actingAs($this->user)->getJson(route('threads.existing-work', ['repo' => 'acme/website']))->assertOk()->assertJsonPath('state', 'loading')->assertJsonPath('defaultBranch', 'main');
    Queue::assertPushed(RefreshRemoteReadJob::class, 2);
});

it('lists the own pull requests of a person with their failed checks', function () {
    $checks = ['commits' => ['nodes' => [['commit' => ['statusCheckRollup' => ['contexts' => ['nodes' => [['conclusion' => 'FAILURE'], ['state' => 'ERROR'], ['conclusion' => 'SUCCESS'], ['conclusion' => null]]]]]]]]];
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['search' => ['nodes' => [
        pullRequestNode(1, ['author' => ['login' => 'jane-acme'], 'repository' => ['nameWithOwner' => 'Acme/Website'], ...$checks]),
        pullRequestNode(2, ['author' => ['login' => 'jane-acme'], 'repository' => ['nameWithOwner' => 'acme/not-in-yak']]),
        pullRequestNode(3, ['author' => ['login' => 'jane-acme'], 'repository' => ['nameWithOwner' => 'acme/website'], 'isCrossRepository' => true]),
        [],
    ]]]])]);

    $this->actingAs($this->user)->getJson(route('threads.my-pull-requests'))->assertOk()->assertJsonPath('state', 'loading');
    $answer = $this->getJson(route('threads.my-pull-requests'))->assertOk()->json('pullRequests');

    expect($answer)->toHaveCount(1)
        ->and($answer[0])->toMatchArray(['repo' => 'acme/website', 'number' => 1, 'isMine' => true, 'failedChecks' => 2, 'thread' => null]);
    Http::assertSent(fn (Request $request): bool => $request['variables']['search'] === 'is:pr is:open archived:false sort:updated-desc author:jane-acme user:acme');
});

it('asks GitHub nothing for a person without a usable GitHub login', function (?string $login) {
    $this->user->update(['github_login' => $login]);

    $this->actingAs($this->user)->getJson(route('threads.my-pull-requests'))->assertOk()->assertJsonPath('pullRequests', []);
    $this->getJson(route('threads.my-pull-requests'))->assertOk()->assertJsonPath('state', 'ready')->assertJsonPath('pullRequests', []);
})->with(['none' => null, 'one that would add to the search' => 'jane-acme user:other']);

it('brings the last read own pull requests with the start screen, without waiting on GitHub', function (string $url) {
    $open = fn (): mixed => $this->actingAs($this->user)->get($url)->assertOk()->inertiaProps('myPullRequests');
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['search' => ['nodes' => [
        pullRequestNode(1, ['author' => ['login' => 'jane-acme'], 'repository' => ['nameWithOwner' => 'acme/website']]),
    ]]]])]);
    Queue::fake();

    expect($open())->toMatchArray(['state' => 'loading', 'data' => null]);
    Http::assertNothingSent();
    Queue::assertPushed(RefreshRemoteReadJob::class, 1);

    Queue::pushed(RefreshRemoteReadJob::class)->first()->handle();
    $thread = Thread::factory()->create(['repo' => 'acme/website', 'title' => 'Pricing work', 'last_activity_at' => now()]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/website', 'pull_request_number' => 1]);

    expect($open())->toMatchArray(['state' => 'ready'])
        ->and($open()['data'])->toHaveCount(1)
        ->and($open()['data'][0])->toMatchArray(['number' => 1, 'title' => 'Change 1'])
        ->and($open()['data'][0]['thread']['title'])->toBe('Pricing work');
    Http::assertSentCount(1);

    Repository::factory()->create(['slug' => 'acme/other']);
    Repository::query()->where('slug', 'acme/website')->update(['is_active' => false]);
    expect($open()['data'])->toBe([]);

    $this->user->update(['github_login' => 'someone-else']);
    expect($open())->toMatchArray(['state' => 'loading', 'data' => null]);
})->with(['home' => '/', 'new thread' => '/threads/new']);

it('says what GitHub could not answer for the own pull requests, and starts again on Retry', function () {
    Http::fake(['api.github.com/graphql' => Http::sequence()->push([], 502)->push(['data' => ['search' => ['nodes' => []]]])]);

    $this->actingAs($this->user)->getJson(route('threads.my-pull-requests'))->assertOk()->assertJsonPath('state', 'loading');
    $this->getJson(route('threads.my-pull-requests'))->assertStatus(503)->assertJsonPath('state', 'unreachable')->assertJsonPath('error', 'github_unavailable');

    $this->getJson(route('threads.my-pull-requests', ['retry' => 1]))->assertOk()->assertJsonPath('state', 'loading');
    $this->getJson(route('threads.my-pull-requests'))->assertOk()->assertJsonPath('state', 'ready');
});

it('knows without GitHub that a person without a GitHub account has no pull requests', function () {
    $this->user->update(['github_login' => null]);
    Queue::fake();

    expect($this->actingAs($this->user)->get('/')->inertiaProps('myPullRequests')['state'])->toBe('loading');
});
