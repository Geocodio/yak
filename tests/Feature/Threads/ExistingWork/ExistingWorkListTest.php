<?php

use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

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

function existingWork(array $query = []): array
{
    return test()->actingAs(test()->user)->getJson(route('threads.existing-work', ['repo' => 'acme/website', ...$query]))->assertOk()->json();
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

    $this->actingAs($this->user)->getJson(route('threads.existing-work', ['repo' => 'acme/website']))->assertStatus(503)->assertJson(['message' => 'GitHub did not answer. Try again in a moment.']);
    $this->actingAs($this->user)->getJson(route('threads.existing-work', ['repo' => 'acme/unknown']))->assertNotFound();
});

it('lists the own pull requests of a person with their failed checks', function () {
    $checks = ['commits' => ['nodes' => [['commit' => ['statusCheckRollup' => ['contexts' => ['nodes' => [['conclusion' => 'FAILURE'], ['state' => 'ERROR'], ['conclusion' => 'SUCCESS'], ['conclusion' => null]]]]]]]]];
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['search' => ['nodes' => [
        pullRequestNode(1, ['author' => ['login' => 'jane-acme'], 'repository' => ['nameWithOwner' => 'Acme/Website'], ...$checks]),
        pullRequestNode(2, ['author' => ['login' => 'jane-acme'], 'repository' => ['nameWithOwner' => 'acme/not-in-yak']]),
        [],
    ]]]])]);

    $answer = $this->actingAs($this->user)->getJson(route('threads.my-pull-requests'))->assertOk()->json('pullRequests');

    expect($answer)->toHaveCount(1)
        ->and($answer[0])->toMatchArray(['repo' => 'acme/website', 'number' => 1, 'isMine' => true, 'failedChecks' => 2, 'thread' => null]);
    Http::assertSent(fn (Request $request): bool => $request['variables']['search'] === 'is:pr is:open archived:false sort:updated-desc author:jane-acme user:acme');
});

it('asks GitHub nothing for a person without a GitHub account', function () {
    Http::fake();
    $this->user->update(['github_login' => null]);

    $this->actingAs($this->user)->getJson(route('threads.my-pull-requests'))->assertOk()->assertExactJson(['pullRequests' => []]);
    Http::assertNothingSent();
});

it('brings the last known own pull requests with the start screen, without asking GitHub', function (string $url) {
    $open = fn (): mixed => $this->actingAs($this->user)->get($url)->assertOk()->inertiaProps('myPullRequests');
    Http::fake(['api.github.com/graphql' => Http::response(['data' => ['search' => ['nodes' => [
        pullRequestNode(1, ['author' => ['login' => 'jane-acme'], 'repository' => ['nameWithOwner' => 'acme/website']]),
    ]]]])]);

    expect($open())->toBeNull();
    Http::assertNothingSent();

    $this->actingAs($this->user)->getJson(route('threads.my-pull-requests'))->assertOk();
    $thread = Thread::factory()->create(['repo' => 'acme/website', 'title' => 'Pricing work', 'last_activity_at' => now()]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/website', 'pull_request_number' => 1]);

    expect($open())->toHaveCount(1)
        ->and($open()[0])->toMatchArray(['number' => 1, 'title' => 'Change 1'])
        ->and($open()[0]['thread']['title'])->toBe('Pricing work');
    Http::assertSentCount(1);

    Repository::factory()->create(['slug' => 'acme/other']);
    Repository::query()->where('slug', 'acme/website')->update(['is_active' => false]);
    expect($open())->toBe([]);

    $this->user->update(['github_login' => 'someone-else']);
    expect($open())->toBeNull();
})->with(['home' => '/', 'new thread' => '/threads/new']);

it('knows without GitHub that a person without a GitHub account has no pull requests', function () {
    $this->user->update(['github_login' => null]);

    expect($this->actingAs($this->user)->get('/')->inertiaProps('myPullRequests'))->toBe([]);
});
