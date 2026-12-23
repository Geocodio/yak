<?php

use App\Channels\GitHub\AppService;
use App\Channels\GitHub\GitHubAsPerson;
use App\Channels\Sentry\Service as SentryService;
use App\Enums\TaskMode;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Repositories\RefreshRepositoryVisibilityJob;
use App\Jobs\Repositories\ReviewOpenPullRequestsJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\RemoteRead;
use App\Support\Docs;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    linkGitHubPerson();

    Queue::fake();
    $this->user = User::factory()->create(['is_admin' => true]);
    $this->actingAs($this->user);

    // Prevent external API calls during tests.
    offerRepositories($this->user, 'acme/my-new-repo', 'acme/null-manifest-repo', 'acme/setup-test', ['full_name' => 'acme/cool-project', 'id' => 987654], 'acme/new-default', 'acme/api');
    Cache::put('sentry-projects', [], 300);
});

test('it requires authentication', function () {
    auth()->logout();

    $this->get(route('repos'))->assertRedirect(route('login'));
});

test('index renders repositories', function () {
    Repository::factory()->create(['name' => 'My Project', 'slug' => 'my-project']);

    $this->get(route('repos'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Repositories/Index')
            ->has('repositories', 1, fn (Assert $row) => $row
                ->where('slug', 'my-project')
                ->where('name', 'My Project')
                ->etc()));
});

test('index shows task counts and setup status', function () {
    Repository::factory()->create(['slug' => 'test-repo', 'setup_status' => 'ready']);
    YakTask::factory()->count(3)->create(['repo' => 'test-repo']);

    $this->get(route('repos'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('repositories', 1, fn (Assert $row) => $row
                ->where('slug', 'test-repo')
                ->where('setupStatus', 'ready')
                ->where('tasksTotal', 3)
                ->etc()));
});

test('index carries the approval level and mode on each repo', function () {
    $repo = Repository::factory()->create(['slug' => 'approval-repo']);
    $repo->setApproval(3, 'shadow', null);

    $this->get(route('repos'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('repositories', 1, fn (Assert $row) => $row
                ->where('slug', 'approval-repo')
                ->where('approvalLevel', 3)
                ->where('approvalMode', 'shadow')
                ->etc()));
});

test('index includes a 30-day review count on each repo', function () {
    $repo = Repository::factory()->create(['pr_review_enabled' => true, 'slug' => 'acme/api']);

    PrReview::factory()->create(['repo' => 'acme/api', 'submitted_at' => now()->subDays(10)]);
    PrReview::factory()->create(['repo' => 'acme/api', 'submitted_at' => now()->subDays(5)]);
    PrReview::factory()->create(['repo' => 'acme/api', 'submitted_at' => now()->subDays(40)]);

    $this->get(route('repos'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('repositories', 1, fn (Assert $row) => $row
                ->where('slug', 'acme/api')
                ->where('prReviews30d', 2)
                ->etc()));
});

test('create renders the form with github and sentry options', function () {
    $this->get(route('repos.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Repositories/Create')
            ->has('options.ciSystems')
            ->has('options.defaultPathExcludes'));
});

test('create flags sentry projects another repository already links', function () {
    $this->mock(SentryService::class)->shouldReceive('listProjects')->andReturn([['slug' => 'acme', 'name' => 'acme'], ['slug' => 'free', 'name' => 'free']]);
    Repository::factory()->create(['name' => 'acme-core', 'sentry_projects' => ['acme']]);

    $this->get(route('repos.create'));
    runPushedJobs(RefreshRemoteReadJob::class);

    $this->get(route('repos.create'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('sentryProjects.data.0.linkedTo', 'acme-core')
            ->where('sentryProjects.data.1.linkedTo', null));
});

test('create repo takes the slug of GitHub and makes a path', function () {
    $this->post(route('repos.store'), [
        'name' => 'My New Repo',
        'selected_github_repo' => 'acme/my-new-repo',
        'git_url' => 'https://github.com/acme/my-new-repo.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
    ])->assertRedirect();

    $repo = Repository::where('name', 'My New Repo')->first();
    expect($repo)->not->toBeNull();
    expect($repo->slug)->toBe('acme/my-new-repo');
    expect($repo->path)->toBe('/home/yak/repos/my-new-repo');
    expect($repo->git_url)->toBe('https://github.com/acme/my-new-repo.git');
});

test('create repo accepts the null manifest the form submits', function () {
    $this->post(route('repos.store'), [
        'name' => 'Null Manifest Repo',
        'selected_github_repo' => 'acme/null-manifest-repo',
        'git_url' => 'https://github.com/acme/null-manifest-repo.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
        'manifest' => null,
    ])->assertSessionHasNoErrors()->assertRedirect();

    expect(Repository::where('name', 'Null Manifest Repo')->exists())->toBeTrue();
});

test('create repo refuses the address of another repository', function () {
    $this->post(route('repos.store'), [
        'name' => 'Mine',
        'selected_github_repo' => 'acme/my-new-repo',
        'git_url' => 'https://github.com/acme/somebody-elses.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
    ])->assertSessionHasErrors(['git_url']);

    expect(Repository::selectable()->count())->toBe(0);
});

test('create repo dispatches setup task', function () {
    $this->post(route('repos.store'), [
        'name' => 'Setup Test',
        'selected_github_repo' => 'acme/setup-test',
        'git_url' => 'https://github.com/acme/setup-test.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
    ])->assertRedirect();

    $repo = Repository::where('slug', 'acme/setup-test')->first();
    expect($repo->setup_task_id)->not->toBeNull();
    expect(YakTask::where('repo', 'acme/setup-test')->where('source', 'dashboard')->exists())->toBeTrue();
});

test('adding a repo from github records its immutable repo id and full name', function () {
    $this->post(route('repos.store'), [
        'name' => 'cool-project',
        'git_url' => 'https://github.com/acme/cool-project.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
        'selected_github_repo' => 'acme/cool-project',
        // What the browser says about the id is not used: GitHub gave another one.
        'selected_github_repo_id' => 1,
    ])->assertRedirect();

    $repo = Repository::where('slug', 'acme/cool-project')->first();

    expect($repo)->not->toBeNull()
        ->and($repo->github_repo_id)->toBe(987654)
        ->and($repo->github_full_name)->toBe('acme/cool-project');
});

test('validation requires name on create', function () {
    $this->post(route('repos.store'), [
        'name' => '',
        'git_url' => 'https://github.com/acme/test.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
    ])->assertSessionHasErrors(['name']);
});

test('validation requires git url on create', function () {
    $this->post(route('repos.store'), [
        'name' => 'Test',
        'git_url' => '',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
    ])->assertSessionHasErrors(['git_url']);
});

test('validation requires valid ci system', function () {
    $this->post(route('repos.store'), [
        'name' => 'Test',
        'git_url' => 'https://github.com/acme/test.git',
        'default_branch' => 'main',
        'ci_system' => 'invalid',
    ])->assertSessionHasErrors(['ci_system']);
});

test('default toggle clears previous default', function () {
    $existing = Repository::factory()->default()->create();

    $this->post(route('repos.store'), [
        'name' => 'New Default',
        'selected_github_repo' => 'acme/new-default',
        'git_url' => 'https://github.com/acme/new-default.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
        'is_default' => true,
    ])->assertRedirect();

    expect($existing->refresh()->is_default)->toBeFalse();
    expect(Repository::where('slug', 'acme/new-default')->first()->is_default)->toBeTrue();
});

test('edit renders the form pre-filled with repository data', function () {
    $repo = Repository::factory()->create([
        'slug' => 'edit-test',
        'name' => 'Edit Test',
        'path' => '/home/yak/repos/edit-test',
        'default_branch' => 'develop',
        'ci_system' => 'drone',
        'sentry_projects' => ['my-sentry'],
        'is_active' => true,
        'is_default' => true,
    ]);

    $this->get(route('repos.edit', $repo))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Repositories/Settings/General')
            ->where('repository.slug', 'edit-test')
            ->where('repository.name', 'Edit Test')
            ->where('repository.path', '/home/yak/repos/edit-test')
            ->where('repository.defaultBranch', 'develop')
            ->where('repository.ciSystem', 'drone')
            ->where('repository.sentryProjects', ['my-sentry'])
            ->where('repository.isActive', true)
            ->where('repository.isDefault', true));
});

test('edit surfaces the github name when it has diverged from the slug', function () {
    $repo = Repository::factory()->create([
        'slug' => 'acme/installer',
        'github_full_name' => 'acme/infrastructure',
    ]);

    $this->get(route('repos.edit', $repo))
        ->assertInertia(fn (Assert $page) => $page
            ->where('repository.githubFullName', 'acme/infrastructure')
            ->where('repository.githubNameDiverged', true));
});

test('edit exposes setup history limited to 10 most recent setup tasks for the repository', function () {
    $repo = Repository::factory()->create(['slug' => 'history-test']);

    YakTask::factory()->create([
        'repo' => 'history-test',
        'mode' => TaskMode::Setup,
        'external_id' => 'setup-aaa',
    ]);
    YakTask::factory()->create([
        'repo' => 'history-test',
        'mode' => TaskMode::Fix,
        'external_id' => 'fix-bbb',
    ]);
    YakTask::factory()->create([
        'repo' => 'other-repo',
        'mode' => TaskMode::Setup,
        'external_id' => 'setup-ccc',
    ]);

    $this->get(route('repos.settings.show', ['repository' => $repo, 'section' => 'sandbox']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('setupHistory', 1, fn (Assert $row) => $row
                ->where('id', 'setup-aaa')
                ->where('url', route('repos.runs.show', [$repo, YakTask::query()->where('external_id', 'setup-aaa')->firstOrFail()]))
                ->etc()));
});

test('editing a repo persists agent_instructions', function () {
    $repo = Repository::factory()->create(['agent_instructions' => null]);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'agent_instructions' => "- Don't run local tests, CI covers it.\n- Use pnpm.",
    ]))->assertRedirect();

    expect($repo->fresh()->agent_instructions)->toContain("Don't run local tests");
});

test('editing a repo clears agent_instructions when emptied', function () {
    $repo = Repository::factory()->create(['agent_instructions' => 'legacy note']);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'agent_instructions' => '',
    ]))->assertRedirect();

    expect($repo->fresh()->agent_instructions)->toBeNull();
});

test('edit form validates slug uniqueness', function () {
    Repository::factory()->create(['slug' => 'taken-slug']);
    $repo = Repository::factory()->create(['slug' => 'my-slug']);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'slug' => 'taken-slug',
    ]))->assertSessionHasErrors(['slug']);
});

test('edit form allows same slug', function () {
    $repo = Repository::factory()->create(['slug' => 'my-slug']);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'slug' => 'my-slug',
        'name' => 'Updated',
    ]))->assertSessionDoesntHaveErrors(['slug']);
});

test('default toggle on edit clears other defaults', function () {
    $existing = Repository::factory()->default()->create();
    $editing = Repository::factory()->create();

    $this->patch(route('repos.update', $editing), array_merge(baseRepoPayload($editing), [
        'is_default' => true,
    ]))->assertRedirect();

    expect($existing->refresh()->is_default)->toBeFalse();
    expect($editing->refresh()->is_default)->toBeTrue();
});

test('a public site url loads and saves', function () {
    $repo = Repository::factory()->create(['public_site_url' => null]);

    $this->get(route('repos.edit', $repo))
        ->assertInertia(fn (Assert $page) => $page->where('repository.publicSiteUrl', null));

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'public_site_url' => 'https://www.example.com',
    ]))->assertRedirect();

    expect($repo->fresh()->public_site_url)->toBe('https://www.example.com');
});

test('public site url stores null when the field is cleared', function () {
    $repo = Repository::factory()->create(['public_site_url' => 'https://www.example.com']);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'public_site_url' => '',
    ]))->assertRedirect();

    expect($repo->fresh()->public_site_url)->toBeNull();
});

test('public site url rejects a value that is not a url', function () {
    $repo = Repository::factory()->create();

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'public_site_url' => 'not a url',
    ]))->assertSessionHasErrors(['public_site_url']);
});

test('canDelete is false when the repository has tasks', function () {
    $repo = Repository::factory()->create(['slug' => 'has-tasks']);
    YakTask::factory()->create(['repo' => 'has-tasks']);

    $this->get(route('repos.settings.show', ['repository' => $repo, 'section' => 'danger']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('canDelete', false)
            ->whereNot('deleteBlockedReason', null));
});

test('delete blocked when repository has tasks', function () {
    $repo = Repository::factory()->create(['slug' => 'has-tasks']);
    YakTask::factory()->create(['repo' => 'has-tasks']);

    $this->delete(route('repos.destroy', $repo))->assertRedirect();

    expect(Repository::where('slug', 'has-tasks')->exists())->toBeTrue();
});

test('delete allowed with zero tasks', function () {
    $repo = Repository::factory()->create(['slug' => 'no-tasks']);

    $this->delete(route('repos.destroy', $repo))
        ->assertRedirect(route('repos'));

    expect(Repository::where('slug', 'no-tasks')->exists())->toBeFalse();
});

test('github search returns the json shape and hides already-added repos', function () {
    Repository::factory()->create(['slug' => 'acme/already-added']);
    offerRepositories($this->user, ...[
        [
            'full_name' => 'acme/already-added',
            'name' => 'already-added',
            'default_branch' => 'main',
            'clone_url' => 'https://github.com/acme/already-added.git',
            'pushed_at' => '2026-04-10T12:00:00Z',
            'private' => false,
            'language' => 'PHP',
        ],
        [
            'full_name' => 'acme/fresh',
            'name' => 'fresh',
            'default_branch' => 'main',
            'clone_url' => 'https://github.com/acme/fresh.git',
            'pushed_at' => '2026-04-10T12:00:00Z',
            'private' => false,
            'language' => 'PHP',
        ],
    ]);

    $response = $this->getJson(route('repos.github-search'))
        ->assertOk()
        ->assertJsonStructure(['repos' => [['fullName', 'private', 'language', 'pushedAt', 'defaultBranch']]]);

    $names = collect($response->json('repos'))->pluck('fullName')->all();
    expect($names)->toBe(['acme/fresh']);
});

test('github search reports an unconfigured installation instead of an empty list', function () {
    config(['yak.channels.github.installation_id' => null]);

    $this->getJson(route('repos.github-search'))
        ->assertOk()
        ->assertJsonPath('repos', [])
        ->assertJsonPath('error', 'The GitHub App is not connected yet. Check the GitHub check on the health page.');
});

test('github search reports an unreachable GitHub instead of an empty list', function () {
    RemoteRead::forget("github-person-repositories:42:{$this->user->id}:{$this->user->github_id}");

    $this->mock(GitHubAsPerson::class)
        ->shouldReceive('installationRepositories')
        ->andThrow(new RuntimeException('502 Bad Gateway'));

    // An outage must not look identical to "nothing matched" -- that sends
    // people looking for a repository they think was never added.
    $this->getJson(route('repos.github-search'))->assertOk()->assertJsonPath('state', 'loading');
    Queue::pushed(RefreshRemoteReadJob::class)->first()->handle();
    $this->getJson(route('repos.github-search'))
        ->assertOk()
        ->assertJsonPath('repos', [])
        ->assertJsonPath('error', 'GitHub did not answer. Try again in a moment.');
});

test('github search returns a null error when it succeeds', function () {
    offerRepositories($this->user, ...[
        [
            'full_name' => 'acme/website',
            'name' => 'website',
            'default_branch' => 'main',
            'clone_url' => 'https://github.com/acme/website.git',
        ],
    ]);

    $this->getJson(route('repos.github-search'))
        ->assertOk()
        ->assertJsonPath('error', null);
});

test('github search filters results by query', function () {
    offerRepositories($this->user, ...[
        [
            'full_name' => 'acme/website',
            'name' => 'website',
            'default_branch' => 'main',
            'clone_url' => 'https://github.com/acme/website.git',
            'pushed_at' => null,
        ],
        [
            'full_name' => 'acme/api-server',
            'name' => 'api-server',
            'default_branch' => 'main',
            'clone_url' => 'https://github.com/acme/api-server.git',
            'pushed_at' => null,
        ],
    ]);

    $response = $this->getJson(route('repos.github-search', ['q' => 'web']))->assertOk();

    $names = collect($response->json('repos'))->pluck('fullName')->all();
    expect($names)->toBe(['acme/website']);
});

test('a repo already tracked under an old slug is not offered again after a github rename', function () {

    Repository::factory()->create([
        'slug' => 'acme/installer',
        'github_full_name' => 'acme/infrastructure',
    ]);

    offerRepositories($this->user, ...[
        [
            'id' => 555,
            'full_name' => 'acme/infrastructure',
            'name' => 'infrastructure',
            'description' => null,
            'default_branch' => 'main',
            'clone_url' => 'https://github.com/acme/infrastructure.git',
            'pushed_at' => '2026-04-10T12:00:00Z',
        ],
    ]);

    $response = $this->getJson(route('repos.github-search'))->assertOk();

    expect($response->json('repos'))->toBe([]);
});

test('github detect returns the detected ci system', function () {
    $github = mock(AppService::class);
    $github->shouldReceive('detectCiSystem')->with(42, 'acme/api')->andReturn('drone');
    app()->instance(AppService::class, $github);

    $this->getJson(route('repos.github-detect', ['full_name' => 'acme/api']))->assertJson(['state' => 'loading']);
    Queue::pushed(RefreshRemoteReadJob::class)->each(fn (RefreshRemoteReadJob $job) => $job->handle());

    $this->getJson(route('repos.github-detect', ['full_name' => 'acme/api']))
        ->assertOk()
        ->assertJson(['ciSystem' => 'drone', 'state' => 'ready']);
});

test('github detect returns none when github actions workflows are found', function () {
    $github = mock(AppService::class);
    $github->shouldReceive('detectCiSystem')->with(42, 'acme/api')->andReturn('github_actions');
    app()->instance(AppService::class, $github);

    $this->getJson(route('repos.github-detect', ['full_name' => 'acme/api']))->assertJson(['state' => 'loading']);
    Queue::pushed(RefreshRemoteReadJob::class)->each(fn (RefreshRemoteReadJob $job) => $job->handle());

    $this->getJson(route('repos.github-detect', ['full_name' => 'acme/api']))
        ->assertOk()
        ->assertJson(['ciSystem' => 'github_actions', 'state' => 'ready']);
});

test('github detect tells nothing about a repository that is not the person\'s to add', function () {
    $this->getJson(route('repos.github-detect', ['full_name' => 'acme/payroll']))->assertExactJson(['ciSystem' => 'none', 'state' => 'ready']);

    Queue::assertNotPushed(RefreshRemoteReadJob::class);
});

test('github detect answers at once and queues the detection without calling GitHub', function () {
    Queue::fake();
    Http::preventStrayRequests();

    $this->getJson(route('repos.github-detect', ['full_name' => 'acme/api']))
        ->assertOk()
        ->assertExactJson(['ciSystem' => 'none', 'state' => 'loading']);

    Queue::assertPushed(RefreshRemoteReadJob::class, fn (RefreshRemoteReadJob $job): bool => $job->key === 'github-ci-detect:acme/api');
    Http::assertNothingSent();
});

test('github detect refuses a name that is not owner/name', function () {
    Queue::fake();

    $this->getJson(route('repos.github-detect', ['full_name' => '../etc']))->assertExactJson(['ciSystem' => 'none', 'state' => 'ready']);

    Queue::assertNothingPushed();
});

test('github detect returns none without an installation configured', function () {
    config(['yak.channels.github.installation_id' => null]);

    $this->getJson(route('repos.github-detect', ['full_name' => 'acme/api']))
        ->assertOk()
        ->assertJson(['ciSystem' => 'none']);
});

test('adding a path exclude pattern persists', function () {
    $repo = Repository::factory()->create(['pr_review_enabled' => true, 'pr_review_path_excludes' => null]);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'pr_review_enabled' => true,
        'path_excludes' => ['custom/**'],
    ]))->assertRedirect();

    expect($repo->fresh()->pr_review_path_excludes)->toBe(['custom/**']);
});

test('removing a path exclude pattern persists', function () {
    $repo = Repository::factory()->create([
        'pr_review_enabled' => true,
        'pr_review_path_excludes' => ['a/**', 'b/**'],
    ]);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'pr_review_enabled' => true,
        'path_excludes' => ['b/**'],
    ]))->assertRedirect();

    expect($repo->fresh()->pr_review_path_excludes)->toBe(['b/**']);
});

test('resetting path excludes to defaults persists null', function () {
    $repo = Repository::factory()->create([
        'pr_review_enabled' => true,
        'pr_review_path_excludes' => ['only-this/**'],
    ]);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'pr_review_enabled' => true,
        'apply_to_open_prs' => false,
        'path_excludes' => null,
    ]))->assertRedirect();

    expect($repo->fresh()->pr_review_path_excludes)->toBeNull();
});

test('rejects an invalid glob pattern in path excludes', function () {
    $repo = Repository::factory()->create(['pr_review_enabled' => true, 'pr_review_path_excludes' => null]);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'pr_review_enabled' => true,
        'path_excludes' => ['bad; rm -rf'],
    ]))->assertSessionHasErrors(['path_excludes.0']);
});

test('pr_review_enabled toggle persists', function () {
    $repo = Repository::factory()->create(['pr_review_enabled' => false]);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'pr_review_enabled' => true,
        'apply_to_open_prs' => false,
    ]))->assertRedirect();

    expect($repo->fresh()->pr_review_enabled)->toBeTrue();
});

test('deployments_enabled toggle persists', function () {
    $repo = Repository::factory()->create(['deployments_enabled' => false]);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'deployments_enabled' => true,
    ]))->assertRedirect();

    expect($repo->fresh()->deployments_enabled)->toBeTrue();
});

test('saves the preview repair switch', function () {
    $repo = Repository::factory()->create(['deployments_enabled' => true]);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'deployments_enabled' => true,
        'preview_repair_enabled' => false,
    ]))->assertRedirect();

    expect($repo->fresh()->preview_repair_enabled)->toBeFalse();
});

test('keeps the preview repair switch when the payload leaves it out', function () {
    $repo = Repository::factory()->create(['preview_repair_enabled' => false]);

    $this->patch(route('repos.update', $repo), baseRepoPayload($repo))->assertRedirect();

    expect($repo->fresh()->preview_repair_enabled)->toBeFalse();
});

test('the settings page exposes the preview repair switch', function () {
    $repo = Repository::factory()->create(['preview_repair_enabled' => false]);

    $this->get(route('repos.settings.show', ['repository' => $repo, 'section' => 'previews']))
        ->assertInertia(fn (Assert $page) => $page->where('repository.previewRepairEnabled', false));
});

test('setup history is limited to the 10 most recent setup tasks', function () {
    $repo = Repository::factory()->create(['slug' => 'limit-test']);

    YakTask::factory()->count(12)->sequence(fn ($sequence) => [
        'external_id' => 'setup-limit-' . $sequence->index,
        'created_at' => now()->subMinutes(12 - $sequence->index),
    ])->create([
        'repo' => 'limit-test',
        'mode' => TaskMode::Setup,
    ]);

    $this->get(route('repos.settings.show', ['repository' => $repo, 'section' => 'sandbox']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('setupHistory', 10)
            ->where('setupHistory.0.id', 'setup-limit-11')
            ->where('setupHistory.9.id', 'setup-limit-2'));
});

test('edit exposes docs links for the repositories guide', function () {
    $repo = Repository::factory()->create();

    $this->get(route('repos.edit', $repo))
        ->assertInertia(fn (Assert $page) => $page
            ->has('docsLinks', fn (Assert $links) => $links
                ->where('guide', Docs::url('repositories'))
                ->where('config', Docs::url('repositories.config'))
                ->where('adding', Docs::url('repositories.adding'))
                ->where('setup', Docs::url('repositories.setup'))
                ->where('claudeMd', Docs::url('repositories.claude-md'))
                ->where('routing', Docs::url('repositories.routing'))
                ->where('prReview', Docs::url('repositories.pr-review'))
                ->where('refresh', Docs::url('repositories.refresh'))
                ->where('rerunSetup', Docs::url('repositories.rerun-setup'))
                ->where('previews', Docs::url('previews'))));
});

test('create exposes docs links for the repositories guide', function () {
    $this->get(route('repos.create'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('docsLinks', fn (Assert $links) => $links
                ->where('guide', Docs::url('repositories'))
                ->where('config', Docs::url('repositories.config'))
                ->where('adding', Docs::url('repositories.adding'))
                ->where('setup', Docs::url('repositories.setup'))
                ->where('claudeMd', Docs::url('repositories.claude-md'))
                ->where('routing', Docs::url('repositories.routing'))
                ->where('prReview', Docs::url('repositories.pr-review'))
                ->where('refresh', Docs::url('repositories.refresh'))
                ->where('rerunSetup', Docs::url('repositories.rerun-setup'))
                ->where('previews', Docs::url('previews'))));
});

test('saving the repository form persists manifest fields in the same request', function () {
    $repo = Repository::factory()->create(['deployments_enabled' => true, 'preview_manifest' => null]);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'manifest' => [
            'port' => 4000,
            'health_probe_path' => '/healthz',
            'cold_start' => 'docker compose up -d',
            'checkout_refresh' => 'docker compose build && composer install',
            'wake_timeout_seconds' => 90,
        ],
    ]))->assertRedirect();

    $manifest = $repo->fresh()->preview_manifest;
    expect($manifest['port'])->toBe(4000);
    expect($manifest['health_probe_path'])->toBe('/healthz');
    expect($manifest['cold_start'])->toBe('docker compose up -d');
    expect($manifest['checkout_refresh'])->toBe('docker compose build && composer install');
    expect($manifest['wake_timeout_seconds'])->toBe(90);
});

test('saving the repository form without a manifest payload leaves the existing manifest untouched', function () {
    $repo = Repository::factory()->create([
        'deployments_enabled' => false,
        'preview_manifest' => ['port' => 5000, 'health_probe_path' => '/', 'cold_start' => 'x', 'checkout_refresh' => 'y', 'wake_timeout_seconds' => 60],
    ]);

    $this->patch(route('repos.update', $repo), baseRepoPayload($repo))->assertRedirect();

    expect($repo->fresh()->preview_manifest['port'])->toBe(5000);
});

test('manifest port validation errors surface on the merged save', function () {
    $repo = Repository::factory()->create(['deployments_enabled' => true]);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'manifest' => [
            'port' => 0,
            'health_probe_path' => '/',
            'cold_start' => '',
            'checkout_refresh' => '',
            'wake_timeout_seconds' => 60,
        ],
    ]))->assertSessionHasErrors(['manifest.port']);
});

/**
 * Minimal valid payload for an edit-mode save, so each test only needs to
 * override the fields it cares about.
 *
 * @return array<string, mixed>
 */
function baseRepoPayload(Repository $repo): array
{
    return [
        'slug' => $repo->slug,
        'name' => $repo->name,
        'git_url' => $repo->git_url ?? 'https://github.com/acme/repo.git',
        'path' => $repo->path,
        'default_branch' => $repo->default_branch,
        'ci_system' => $repo->ci_system,
    ];
}

test('editing a repo sets and clears the default responsible user', function () {
    $owner = User::factory()->create(['name' => 'Repo Owner']);
    $repo = Repository::factory()->create();

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'default_responsible_user_id' => $owner->id,
    ]))->assertRedirect();

    expect($repo->fresh()->default_responsible_user_id)->toBe($owner->id);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'default_responsible_user_id' => '',
    ]))->assertRedirect();

    expect($repo->fresh()->default_responsible_user_id)->toBeNull();
});

test('default responsible user must exist', function () {
    $repo = Repository::factory()->create();

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), [
        'default_responsible_user_id' => 999999,
    ]))->assertSessionHasErrors('default_responsible_user_id');
});

test('edit exposes the default responsible user and the user options', function () {
    $owner = User::factory()->create(['name' => 'Repo Owner']);
    $repo = Repository::factory()->create(['default_responsible_user_id' => $owner->id]);

    $this->get(route('repos.edit', $repo))->assertInertia(fn (Assert $page) => $page
        ->where('repository.defaultResponsibleUserId', $owner->id)
        ->where('options.users', fn ($users) => collect($users)->contains(fn ($user) => $user['value'] === (string) $owner->id && $user['label'] === 'Repo Owner')));
});

test('saving a repository queues the visibility lookup and calls nothing in the request', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $repo = Repository::factory()->create();

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), ['description' => 'New words']))->assertRedirect();

    Queue::assertPushed(RefreshRepositoryVisibilityJob::class, fn (RefreshRepositoryVisibilityJob $job): bool => $job->repositoryId === $repo->id);
    Http::assertNothingSent();
});

test('enabling pr review with apply_to_open_prs queues the review of open pull requests instead of listing them', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $repo = Repository::factory()->create(['pr_review_enabled' => false]);

    $this->patch(route('repos.update', $repo), array_merge(baseRepoPayload($repo), ['pr_review_enabled' => true, 'apply_to_open_prs' => true]))->assertRedirect();

    Queue::assertPushed(ReviewOpenPullRequestsJob::class, 1);
    Http::assertNothingSent();
});
