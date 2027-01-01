<?php

use App\Channels\GitHub\AppService;
use App\Channels\GitHub\GitHubAsPerson;
use App\Channels\Sentry\Service as SentryService;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\RemoteRead;
use App\Support\Docs;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->admin()->create();
    $this->actingAs($this->user);
});

function repositorySettingsDocsLinks(): array
{
    return [
        'guide' => Docs::url('repositories'),
        'config' => Docs::url('repositories.config'),
        'adding' => Docs::url('repositories.adding'),
        'setup' => Docs::url('repositories.setup'),
        'claudeMd' => Docs::url('repositories.claude-md'),
        'routing' => Docs::url('repositories.routing'),
        'prReview' => Docs::url('repositories.pr-review'),
        'refresh' => Docs::url('repositories.refresh'),
        'rerunSetup' => Docs::url('repositories.rerun-setup'),
        'previews' => Docs::url('previews'),
    ];
}

it('lists a repository with its setup state, task count, approval and recent checks', function () {
    Repository::factory()->create(['slug' => 'acme/api', 'name' => 'My Project', 'setup_status' => 'ready', 'approval_level' => 3, 'approval_mode' => 'shadow']);
    YakTask::factory()->count(3)->create(['repo' => 'acme/api']);
    foreach ([5, 10, 40] as $daysAgo) {
        PrReview::factory()->create(['repo' => 'acme/api', 'submitted_at' => now()->subDays($daysAgo)]);
    }

    $this->get(route('repos'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Repositories/Index')
        ->has('repositories', 1, fn (Assert $row) => $row
            ->where('slug', 'acme/api')
            ->where('name', 'My Project')
            ->where('setupStatus', 'ready')
            ->where('tasksTotal', 3)
            ->where('approvalLevel', 3)
            ->where('approvalMode', 'shadow')
            ->where('prReviews30d', 2)
            ->etc()));
});

it('offers on the pick page only the repositories that are not on Yak and counts the others', function () {
    Repository::factory()->create(['slug' => 'acme/existing', 'github_full_name' => 'acme/existing']);
    offerRepositories($this->user, 'acme/existing', ['full_name' => 'acme/widgets', 'archived' => true]);

    $this->get(route('repos.create'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Repositories/Create')
        ->has('options.ciSystems')
        ->has('options.defaultPathExcludes')
        ->where('docsLinks', repositorySettingsDocsLinks())
        ->where('catalog.state', 'ready')
        ->has('catalog.repositories', 1)
        ->where('catalog.repositories.0.fullName', 'acme/widgets')
        ->where('catalog.repositories.0.archived', true)
        ->where('catalog.onYakCount', 1)
        ->where('catalog.error', null));
    $this->get(route('repos.edit', Repository::where('slug', 'acme/existing')->sole()))
        ->assertInertia(fn (Assert $page) => $page->where('docsLinks', repositorySettingsDocsLinks()));
});

it('says on the pick page when GitHub is not connected', function () {
    config(['yak.channels.github.installation_id' => 0]);

    $this->get(route('repos.create'))->assertInertia(fn (Assert $page) => $page
        ->has('catalog.repositories', 0)
        ->where('catalog.error', fn (string $message): bool => str_contains($message, 'GitHub App')));
});

it('marks the Sentry projects that another repository already links', function () {
    $this->mock(SentryService::class)->shouldReceive('listProjects')->andReturn([['slug' => 'acme', 'name' => 'acme'], ['slug' => 'free', 'name' => 'free']]);
    Repository::factory()->create(['name' => 'acme-core', 'sentry_projects' => ['acme']]);

    $this->get(route('repos.create'));
    runPushedJobs(RefreshRemoteReadJob::class);

    $this->get(route('repos.create'))->assertInertia(fn (Assert $page) => $page
        ->where('sentryProjects.data.0.linkedTo', 'acme-core')
        ->where('sentryProjects.data.1.linkedTo', null));
});

it('searches the repositories of the person and hides the ones on Yak, also after a rename', function () {
    Repository::factory()->create(['slug' => 'acme/already-added']);
    Repository::factory()->create(['slug' => 'acme/installer', 'github_full_name' => 'acme/infrastructure']);
    offerRepositories($this->user, 'acme/already-added', 'acme/infrastructure', 'acme/website', 'acme/api-server');

    $all = $this->getJson(route('repos.github-search'))->assertOk()
        ->assertJsonPath('error', null)
        ->assertJsonStructure(['repos' => [['fullName', 'private', 'language', 'pushedAt', 'defaultBranch']]]);
    expect(collect($all->json('repos'))->pluck('fullName')->sort()->values()->all())->toBe(['acme/api-server', 'acme/website']);

    expect($this->getJson(route('repos.github-search', ['q' => 'web']))->json('repos.*.fullName'))->toBe(['acme/website']);
});

it('says why the search is empty without a GitHub installation', function () {
    config(['yak.channels.github.installation_id' => null]);

    $this->getJson(route('repos.github-search'))->assertOk()
        ->assertJsonPath('repos', [])
        ->assertJsonPath('error', 'The GitHub App is not connected yet. Check the GitHub check on the health page.');
});

it('tells an unreachable GitHub apart from an empty search', function () {
    offerRepositories($this->user);
    RemoteRead::forget("github-person-accounts:42:{$this->user->id}:{$this->user->github_id}");
    $this->mock(GitHubAsPerson::class)->shouldReceive('installations')->andThrow(new RuntimeException('502 Bad Gateway'));

    $this->getJson(route('repos.github-search'))->assertOk()->assertJsonPath('state', 'loading');
    runPushedJobs(RefreshRemoteReadJob::class);

    $this->getJson(route('repos.github-search'))->assertOk()
        ->assertJsonPath('repos', [])
        ->assertJsonPath('error', 'GitHub did not answer. Try again in a moment.');
});

it('detects the CI system of an offered repository in the background', function (string $ciSystem) {
    offerRepositories($this->user, 'acme/api');
    $this->mock(AppService::class)->shouldReceive('detectCiSystem')->with(42, 'acme/api')->andReturn($ciSystem);

    $this->getJson(route('repos.github-detect', ['full_name' => 'acme/api']))->assertOk()->assertExactJson(['ciSystem' => 'none', 'state' => 'loading']);
    Queue::assertPushed(RefreshRemoteReadJob::class, fn (RefreshRemoteReadJob $job): bool => $job->key === 'github-ci-detect:acme/api');
    runPushedJobs(RefreshRemoteReadJob::class);

    $this->getJson(route('repos.github-detect', ['full_name' => 'acme/api']))->assertJson(['ciSystem' => $ciSystem, 'state' => 'ready']);
})->with(['drone', 'github_actions']);

it('detects nothing for a repository that is not the person\'s to add', function (string $fullName) {
    offerRepositories($this->user, 'acme/api');

    $this->getJson(route('repos.github-detect', ['full_name' => $fullName]))->assertExactJson(['ciSystem' => 'none', 'state' => 'ready']);

    Queue::assertNothingPushed();
})->with(['acme/payroll', '../etc']);

it('detects nothing without a GitHub installation', function () {
    offerRepositories($this->user, 'acme/api');
    config(['yak.channels.github.installation_id' => null]);

    $this->getJson(route('repos.github-detect', ['full_name' => 'acme/api']))->assertOk()->assertJson(['ciSystem' => 'none']);
});
