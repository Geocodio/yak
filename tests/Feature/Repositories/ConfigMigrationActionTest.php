<?php

use App\Actions\OpenConfigMigrationPullRequest;
use App\Jobs\Repositories\OpenConfigMigrationPullRequestJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\User;
use App\Services\RepositoryConfig;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function migrationBody(array $checksLostAppPin): string
{
    return view('pull-requests.config-migration', [
        'repository' => Repository::factory()->make(['name' => 'acme']),
        'files' => ['.yak/config.yml' => 'Description, CI system'],
        'checksLostAppPin' => $checksLostAppPin,
    ])->render();
}

it('renders the C5 sections', function () {
    $body = migrationBody([]);

    expect($body)->toContain('## Summary')
        ->toContain('| `.yak/config.yml` | Description, CI system |')
        ->toContain('## After merging')
        ->toContain('`yak / config`')
        ->not->toContain('match by name');
});

it('names the checks that lose their app pin only when there are some', function () {
    expect(migrationBody(['tests', 'phpstan']))->toContain('Required checks match by name')->toContain('`tests` and `phpstan`');
});

it('refuses to migrate a repository that already has .yak/ files', function () {
    $repository = Repository::factory()->create(['slug' => 'api']);
    fakeYakFiles(['config.yml' => "version: 1\n"]);

    app(OpenConfigMigrationPullRequest::class)->handle($repository);
})->throws(RuntimeException::class, 'api already has .yak/ files');

it('migrates a repository that has only agent instructions, and leaves that file alone', function () {
    fakeGithubConfigPullRequestApi();
    $repository = Repository::factory()->create(['slug' => 'api', 'github_full_name' => 'acme/api', 'default_branch' => 'main', 'agent_instructions' => 'Old text.']);
    fakeYakFiles(['AGENTS.md' => "- A review rule.\n"]);

    app(OpenConfigMigrationPullRequest::class)->handle($repository);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/trees') && array_column($request['tree'], 'path') === ['.yak/config.yml']);
});

it('answers at once and queues the migration without calling GitHub', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $repository = Repository::factory()->create();
    $user = User::factory()->create(['is_admin' => true]);

    $this->actingAs($user)->post(route('repos.config.migrate', $repository))->assertRedirect();
    $this->actingAs($user)->post(route('repos.config.migrate', $repository))->assertRedirect();

    Queue::assertPushed(OpenConfigMigrationPullRequestJob::class, 1);
    Http::assertNothingSent();
    expect(ActionRun::where('kind', 'migrate-config')->value('status'))->toBe('pending');
});

it('records the opened pull request on the run', function () {
    $repository = Repository::factory()->create();
    $this->mock(OpenConfigMigrationPullRequest::class)->shouldReceive('handle')->once()
        ->andReturn(['number' => 12, 'url' => 'https://github.com/acme/api/pull/12', 'created' => true]);

    $this->actingAs(User::factory()->create(['is_admin' => true]))->post(route('repos.config.migrate', $repository))->assertRedirect();

    $run = ActionRun::where('kind', 'migrate-config')->firstOrFail();
    expect($run->status)->toBe('done')
        ->and($run->result)->toBe(['number' => 12, 'url' => 'https://github.com/acme/api/pull/12', 'created' => true]);
});

it('fails the run with a fixed sentence when the action throws something unexpected', function () {
    $repository = Repository::factory()->create();
    $this->mock(OpenConfigMigrationPullRequest::class)->shouldReceive('handle')->once()->andThrow(new RuntimeException('GitHub App is not configured'));

    $this->actingAs(User::factory()->create(['is_admin' => true]))->post(route('repos.config.migrate', $repository))->assertRedirect();

    $run = ActionRun::where('kind', 'migrate-config')->firstOrFail();
    expect($run->status)->toBe('failed')->and($run->message)->toBe('Something went wrong on our side. Try again.');
});

it('refuses to migrate and writes nothing when .yak/ could not be read', function () {
    Http::fake();
    $repository = Repository::factory()->create(['slug' => 'api']);
    fakeUnreachableYakRead(['api']);

    expect(fn () => app(OpenConfigMigrationPullRequest::class)->handle($repository))
        ->toThrow(RuntimeException::class, 'Could not read .yak/ for api from GitHub');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'git/blobs'));
});

it('escapes the repository name and check names', function () {
    $body = view('pull-requests.config-migration', [
        'repository' => Repository::factory()->make(['name' => 'a <!-- @org/team']),
        'files' => ['.yak/config.yml' => 'x'],
        'checksLostAppPin' => ['te`st'],
    ])->render();

    expect($body)->toContain('**a \<\!\-\- @' . "\u{200B}" . 'org/team**')
        ->toContain("`te'st`")
        ->not->toContain('<!--');
});

it('never puts .yak/risk-profile.yml in the pull request', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'default_branch' => 'main']);
    fakeUnreachableYakRead([]);
    fakeGithubConfigPullRequestApi();

    app(OpenConfigMigrationPullRequest::class)->handle($repository);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/pulls')
        && ! str_contains($request['body'], 'risk-profile.yml'));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'risk-profile.yml'));
});

it('reads the default branch head again instead of trusting a cached one', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'default_branch' => 'main']);
    app()->forgetInstance(RepositoryConfig::class);
    Cache::put(RepositoryConfig::headCacheKey($repository), str_repeat('9', 40), now()->addMinutes(5));
    fakeGithubConfigPullRequestApi(overrides: [
        'api.github.com/repos/acme/api/contents/*' => Http::response(['message' => 'Not Found'], 404),
    ]);

    app(OpenConfigMigrationPullRequest::class)->handle($repository);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/branches/main'));
});
