<?php

use App\Actions\OpenConfigMigrationPullRequest;
use App\DataTransferObjects\ConfigFile;
use App\DataTransferObjects\ConfigSnapshot;
use App\Http\Resources\YakConfigData;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Repositories\OpenConfigMigrationPullRequestJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\User;
use App\Services\ConfigPullRequests;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryRemoteReads;
use App\Services\RepositoryConfig;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    $this->actingAs(User::factory()->admin()->create());
});

/** Opens the settings page, runs the queued read of .yak/ and opens the page again. */
function repositorySettingsConfigPage(Repository $repository): TestResponse
{
    test()->get(route('repos.edit', $repository));
    $key = RepositoryRemoteReads::key($repository, 'yak-config');
    Queue::pushed(RefreshRemoteReadJob::class)->first(fn (RefreshRemoteReadJob $job): bool => $job->key === $key)->handle();

    return test()->get(route('repos.edit', $repository));
}

function repositorySettingsMigrationBody(array $checksLostAppPin, string $name = 'acme'): string
{
    return view('pull-requests.config-migration', [
        'repository' => Repository::factory()->make(['name' => $name]),
        'files' => ['.yak/config.yml' => 'Description, CI system'],
        'checksLostAppPin' => $checksLostAppPin,
    ])->render();
}

/** The migration branch is not on GitHub yet. */
function repositorySettingsNoBranch(): array
{
    return ['api.github.com/repos/acme/api/compare/*' => Http::response([])];
}

function repositorySettingsApiRepository(array $attributes = []): Repository
{
    return Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'default_branch' => 'main', ...$attributes]);
}

it('shows what .yak/ says on the settings page', function () {
    $repository = Repository::factory()->create(['description' => 'db']);
    fakeYakFiles(['config.yml' => "version: 1\ndescription: From file\n", 'AGENTS.md' => "# Rules\n"]);
    $this->mock(ConfigPullRequests::class)->shouldReceive('openPullRequest')->andThrow(new RuntimeException('GitHub App is not configured'));

    repositorySettingsConfigPage($repository)->assertInertia(fn (Assert $page) => $page
        ->where('yakConfig.state', 'ready')
        ->where('yakConfig.data.state', 'read')
        ->where('yakConfig.data.values.description', 'From file')
        ->where('yakConfig.data.values.agentInstructions', "# Rules\n")
        ->where('yakConfig.data.values.ciSystem', null)
        ->where('yakConfig.data.values.hasConcernsFile', false)
        ->where('yakConfig.data.files.0.valid', true)
        ->where('yakConfig.data.configPullRequest', null));
});

it('keeps the last good value of an invalid file', function () {
    $pullRequest = ['number' => 1482, 'title' => 'Fix config', 'url' => 'https://github.com/o/r/pull/1482'];
    $file = new ConfigFile('config.yml', ['version' => 1, 'description' => 'Last good'], "ci: nope\n", str_repeat('1', 40), 'ci: The selected ci is invalid.', str_repeat('2', 40), $pullRequest);
    bindConfigSnapshot(new ConfigSnapshot('read', str_repeat('2', 40), CarbonImmutable::now(), null, ['config.yml' => $file]));

    repositorySettingsConfigPage(Repository::factory()->create())->assertInertia(fn (Assert $page) => $page
        ->where('yakConfig.data.values.description', 'Last good')
        ->where('yakConfig.data.files.0.valid', false)
        ->where('yakConfig.data.files.0.error', 'ci: The selected ci is invalid.')
        ->where('yakConfig.data.files.0.errorPullRequest.number', 1482));
});

it('says that .yak/ could not be read', function () {
    bindConfigSnapshot(new ConfigSnapshot('unreachable', null, null, 'GitHub returned 503', []));

    repositorySettingsConfigPage(Repository::factory()->create())->assertInertia(fn (Assert $page) => $page
        ->where('yakConfig.state', 'ready')
        ->where('yakConfig.data.state', 'unreachable')
        ->where('yakConfig.data.readError', 'GitHub returned 503')
        ->where('yakConfig.data.files', [])
        ->where('yakConfig.data.values.description', null));
});

it('shows the open config pull request and a version 2 concerns file', function () {
    fakeYakFiles(['risk-profile.yml' => "version: 2\nconcerns:\n  - name: Billing\n    approval: always_human\n    description: Money moves here.\n"]);
    $repository = Repository::factory()->create();

    repositorySettingsConfigPage($repository)->assertInertia(fn (Assert $page) => $page->where('yakConfig.data.values.hasConcernsFile', true));

    Queue::fake();
    fakeYakFiles([]);
    RemoteRead::forget(RepositoryRemoteReads::key($repository, 'yak-config'));
    $this->mock(ConfigPullRequests::class)->shouldReceive('openPullRequest')->andReturn(['number' => 1490, 'title' => 'Add Yak config in .yak/', 'url' => 'https://github.com/o/r/pull/1490']);

    repositorySettingsConfigPage($repository)->assertInertia(fn (Assert $page) => $page
        ->where('yakConfig.data.values.hasConcernsFile', false)
        ->where('yakConfig.data.configPullRequest.number', 1490));
});

it('gives the raw approval block of .yak/ next to the merged policy', function () {
    $repository = Repository::factory()->create();
    fakeYakFiles(['config.yml' => "version: 1\nreview:\n  approval:\n    mode: shadow\n"]);

    $values = YakConfigData::from($repository, $repository->settings()->snapshot)['values'];

    expect($values['reviewApproval'])->toBe(['mode' => 'shadow'])
        ->and($values['reviewPolicy']['max_files'])->toBe(5);
});

it('queues one migration for two clicks', function () {
    $repository = Repository::factory()->create();

    $this->post(route('repos.config.migrate', $repository))->assertRedirect();
    $this->post(route('repos.config.migrate', $repository))->assertRedirect();

    Queue::assertPushed(OpenConfigMigrationPullRequestJob::class, 1);
    expect(ActionRun::where('kind', 'migrate-config')->value('status'))->toBe('pending');
});

it('records how the migration ended on its run', function (?Throwable $failure, string $status) {
    $result = ['number' => 12, 'url' => 'https://github.com/acme/api/pull/12', 'created' => true];
    $handle = $this->mock(OpenConfigMigrationPullRequest::class)->shouldReceive('handle')->once();
    $failure === null ? $handle->andReturn($result) : $handle->andThrow($failure);
    $this->post(route('repos.config.migrate', Repository::factory()->create()));

    runPushedJobs(OpenConfigMigrationPullRequestJob::class);

    expect(ActionRun::where('kind', 'migrate-config')->sole())
        ->status->toBe($status)
        ->result->toBe($failure === null ? $result : null)
        ->message->toBe($failure === null ? null : 'Something went wrong on our side. Try again.');
})->with([
    'opened' => [null, 'done'],
    'something unexpected' => [new RuntimeException('GitHub App is not configured'), 'failed'],
]);

it('describes the migration in the pull request', function () {
    expect(repositorySettingsMigrationBody([]))
        ->toContain('## Summary')
        ->toContain('| `.yak/config.yml` | Description, CI system |')
        ->toContain('## After merging')
        ->toContain('`yak / config`')
        ->not->toContain('match by name')
        ->and(repositorySettingsMigrationBody(['tests', 'phpstan']))
        ->toContain('Required checks match by name')
        ->toContain('`tests` and `phpstan`');
});

it('escapes the repository name and check names in the pull request', function () {
    expect(repositorySettingsMigrationBody(['te`st'], 'a <!-- @org/team'))
        ->toContain('**a \<\!\-\- @' . "\u{200B}" . 'org/team**')
        ->toContain("`te'st`")
        ->not->toContain('<!--');
});

it('refuses to migrate when .yak/ exists or cannot be read, and writes nothing', function (Closure $arrange, string $message) {
    Http::fake();
    $repository = Repository::factory()->create(['slug' => 'api']);
    $arrange();

    expect(fn () => app(OpenConfigMigrationPullRequest::class)->handle($repository))->toThrow(RuntimeException::class, $message);

    Http::assertNothingSent();
})->with([
    'already has files' => [fn () => fakeYakFiles(['config.yml' => "version: 1\n"]), 'api already has .yak/ files'],
    'cannot be read' => [fn () => fakeUnreachableYakRead(['api']), 'Could not read .yak/ for api from GitHub'],
]);

it('writes only the config file when the repository has agent instructions already', function () {
    fakeGithubConfigPullRequestApi(overrides: repositorySettingsNoBranch());
    fakeYakFiles(['AGENTS.md' => "- A review rule.\n"]);

    app(OpenConfigMigrationPullRequest::class)->handle(repositorySettingsApiRepository(['agent_instructions' => 'Old text.']));

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/trees') && array_column($request['tree'], 'path') === ['.yak/config.yml']);
});

it('never puts the concerns file in the migration pull request', function () {
    fakeUnreachableYakRead([]);
    fakeGithubConfigPullRequestApi(overrides: repositorySettingsNoBranch());

    app(OpenConfigMigrationPullRequest::class)->handle(repositorySettingsApiRepository());

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls') && ! str_contains($request['body'], 'risk-profile.yml'));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'risk-profile.yml'));
});

it('reads the head of the default branch again instead of trusting the cache', function () {
    $repository = repositorySettingsApiRepository();
    app()->forgetInstance(RepositoryConfig::class);
    Cache::put(RepositoryConfig::headCacheKey($repository), str_repeat('9', 40), now()->addMinutes(5));
    fakeGithubConfigPullRequestApi(overrides: [...repositorySettingsNoBranch(), 'api.github.com/repos/acme/api/contents/*' => Http::response(['message' => 'Not Found'], 404)]);

    app(OpenConfigMigrationPullRequest::class)->handle($repository);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/branches/main'));
});
