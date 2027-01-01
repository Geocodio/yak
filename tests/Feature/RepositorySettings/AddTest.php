<?php

use App\Actions\ApplyPrReviewToOpenPulls;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\FinishAddingRepositoryJob;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Repositories\InstallationRepositories;
use App\Services\Repositories\RepositoryVisibility;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->admin()->create();
    $this->actingAs($this->user);
    offerRepositories($this->user, 'acme/widgets', 'acme/gadgets', 'acme/existing', 'acme/broken', ['full_name' => 'acme/new-name', 'id' => 555], ['full_name' => 'acme/cool-project', 'id' => 987654]);
});

function repositorySettingsForm(array $overrides = []): array
{
    return [
        'name' => 'My New Repo',
        'selected_github_repo' => 'acme/widgets',
        'git_url' => 'https://github.com/acme/widgets.git',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
        ...$overrides,
    ];
}

function repositorySettingsItem(string $fullName, array $overrides = []): array
{
    return [
        'selected_github_repo' => $fullName,
        'name' => explode('/', $fullName)[1],
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
        'sentry_projects' => [],
        'pr_review_enabled' => false,
        ...$overrides,
    ];
}

function repositorySettingsSetup(string $slug, string $setupStatus, ?TaskStatus $taskStatus = null): void
{
    $repository = Repository::factory()->create(['slug' => $slug, 'name' => $slug, 'setup_status' => $setupStatus]);

    if ($taskStatus !== null) {
        $repository->update(['setup_task_id' => YakTask::factory()->create(['repo' => $slug, 'mode' => TaskMode::Setup, 'status' => $taskStatus])->id]);
    }
}

it('adds a repository under its GitHub name and starts its setup', function () {
    $previousDefault = Repository::factory()->default()->create();

    $this->post(route('repos.store'), repositorySettingsForm([
        'name' => 'Cool Project',
        'selected_github_repo' => 'acme/cool-project',
        // GitHub gave another id. What the browser says is not used.
        'selected_github_repo_id' => 1,
        'git_url' => 'https://github.com/acme/cool-project.git',
        'manifest' => null,
        'is_default' => true,
    ]))->assertSessionHasNoErrors()->assertRedirect();

    $repository = Repository::where('slug', 'acme/cool-project')->sole();
    expect($repository)
        ->name->toBe('Cool Project')
        ->path->toBe('/home/yak/repos/cool-project')
        ->git_url->toBe('https://github.com/acme/cool-project.git')
        ->github_full_name->toBe('acme/cool-project')
        ->github_repo_id->toBe(987654)
        ->is_default->toBeTrue()
        ->setup_task_id->not->toBeNull()
        ->and($previousDefault->fresh()->is_default)->toBeFalse()
        ->and(YakTask::where('repo', 'acme/cool-project')->where('source', 'dashboard')->exists())->toBeTrue();
});

it('refuses a new repository with bad fields', function () {
    $this->post(route('repos.store'), repositorySettingsForm(['name' => '', 'git_url' => '', 'default_branch' => '', 'ci_system' => 'invalid']))
        ->assertSessionHasErrors(['name', 'git_url', 'default_branch', 'ci_system']);
    $this->post(route('repos.store'), repositorySettingsForm(['git_url' => 'https://github.com/acme/somebody-elses.git', 'ci_system' => '']))
        ->assertSessionHasErrors(['git_url', 'ci_system']);
    $this->post(route('repos.store'), repositorySettingsForm(['selected_github_repo' => 'acme/unknown', 'git_url' => 'https://github.com/acme/unknown.git']))
        ->assertSessionHasErrors(['selected_github_repo']);

    expect(Repository::selectable()->count())->toBe(0);
});

it('adds every repository of a batch and shows their progress', function () {
    $this->post(route('repos.bulk-store'), [
        'repositories' => [repositorySettingsItem('acme/widgets'), repositorySettingsItem('acme/gadgets', ['pr_review_enabled' => true, 'ci_system' => ''])],
        'apply_to_open_prs' => true,
        'default_responsible_user_id' => $this->user->id,
    ])->assertSessionHasNoErrors()->assertRedirect(route('repos.adding', ['ids' => ['acme/widgets', 'acme/gadgets']]));

    $widgets = Repository::where('slug', 'acme/widgets')->sole();
    $gadgets = Repository::where('slug', 'acme/gadgets')->sole();
    expect($widgets)
        ->github_full_name->toBe('acme/widgets')
        ->git_url->toBe('https://github.com/acme/widgets.git')
        ->pr_review_enabled->toBeFalse()
        ->default_responsible_user_id->toBe($this->user->id)
        ->and($gadgets->pr_review_enabled)->toBeTrue()
        ->and($gadgets->ci_system)->toBe('none')
        ->and(YakTask::where('repo', 'acme/widgets')->count())->toBe(1);
    Queue::assertPushed(SetupYakJob::class, 2);

    $jobs = Queue::pushed(FinishAddingRepositoryJob::class)->keyBy('repositoryId');
    expect($jobs[$widgets->id])->reviewOpenPullRequests->toBeFalse()->detectCiSystem->toBeFalse()
        ->and($jobs[$gadgets->id])->reviewOpenPullRequests->toBeTrue()->detectCiSystem->toBeTrue();
});

it('adds the good repositories of a batch and sends the others back with their errors', function () {
    Repository::factory()->create(['slug' => 'acme/existing', 'github_full_name' => 'acme/existing']);
    Repository::factory()->create(['slug' => 'acme/old-name', 'github_full_name' => 'acme/old-name', 'github_repo_id' => 555]);

    $this->from(route('repos.create'))->post(route('repos.bulk-store'), ['repositories' => [
        repositorySettingsItem('acme/existing'),
        repositorySettingsItem('acme/widgets', ['sentry_projects' => ['acme-web']]),
        repositorySettingsItem('acme/broken', ['name' => '']),
        repositorySettingsItem('acme/gadgets', ['sentry_projects' => ['acme-web']]),
        repositorySettingsItem('acme/new-name'),
        ['selected_github_repo' => ['acme/x'], 'name' => 'x', 'default_branch' => 'main', 'ci_system' => 'none'],
        repositorySettingsItem('acme/unknown'),
    ]])->assertRedirect(route('repos.create'))
        ->assertSessionHasErrors([
            'repositories.0.selected_github_repo',
            'repositories.2.name',
            'repositories.3.sentry_projects.0',
            'repositories.4.selected_github_repo',
            'repositories.5.selected_github_repo',
            'repositories.6.selected_github_repo',
        ])
        ->assertSessionDoesntHaveErrors(['repositories.1.selected_github_repo', 'repositories.1.sentry_projects.0'])
        ->assertSessionHas('added', ['acme/widgets']);

    expect(Repository::where('slug', 'acme/widgets')->sole()->sentry_projects)->toBe(['acme-web'])
        ->and(Repository::whereIn('slug', ['acme/gadgets', 'acme/broken', 'acme/new-name', 'acme/unknown'])->count())->toBe(0);
});

it('does not link Sentry projects for somebody who is not a Yak admin', function () {
    $member = User::factory()->create();
    offerRepositories($member, 'acme/widgets');

    $this->actingAs($member)->post(route('repos.bulk-store'), ['repositories' => [repositorySettingsItem('acme/widgets', ['sentry_projects' => ['acme-web']])]])
        ->assertSessionHasErrors(['repositories.0.sentry_projects']);

    expect(Repository::selectable()->count())->toBe(0);
});

it('refuses an empty batch', function () {
    $this->post(route('repos.bulk-store'), ['repositories' => []])->assertSessionHasErrors('repositories');
});

it('finishes adding a repository with the CI system, the visibility and the open pull requests', function () {
    $repository = Repository::factory()->create(['github_full_name' => 'acme/widgets', 'ci_system' => 'none']);
    $this->mock(InstallationRepositories::class)->shouldReceive('detectCiSystem')->with('acme/widgets')->once()->andReturn('github_actions');
    $this->mock(RepositoryVisibility::class)->shouldReceive('ensureKnown')->once();
    $this->mock(ApplyPrReviewToOpenPulls::class)->shouldReceive('__invoke')->once()->andReturn(['queued' => 1, 'alreadyReviewing' => 0, 'skipped' => 0, 'totalOpen' => 1]);

    app()->call([new FinishAddingRepositoryJob($repository->id, true, true), 'handle']);

    expect($repository->fresh()->ci_system)->toBe('github_actions')
        ->and((new FinishAddingRepositoryJob(1, false, true))->timeout)->toBeGreaterThan(30);
});

it('finishes adding a repository while GitHub is down', function () {
    $repository = Repository::factory()->create();
    $this->mock(RepositoryVisibility::class)->shouldReceive('ensureKnown')->once()->andThrow(new RuntimeException('GitHub is down'));
    $this->mock(ApplyPrReviewToOpenPulls::class)->shouldReceive('__invoke')->once()->andThrow(new RuntimeException('GitHub is down'));

    app()->call([new FinishAddingRepositoryJob($repository->id, false, true), 'handle']);
});

it('shows each repository of a batch with its setup state and place in line', function () {
    repositorySettingsSetup('a/ready', 'ready');
    repositorySettingsSetup('b/running', 'running');
    repositorySettingsSetup('c/rerun', 'pending', TaskStatus::Running);
    repositorySettingsSetup('d/cancelled', 'pending', TaskStatus::Cancelled);
    repositorySettingsSetup('e/waiting', 'pending', TaskStatus::Pending);
    Repository::where('slug', 'a/ready')->update(['pr_review_enabled' => true]);

    $this->get(route('repos.adding', ['ids' => ['a/ready', 'b/running', 'c/rerun', 'd/cancelled', 'e/waiting']]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Repositories/Adding')
            ->has('repositories', 5)
            ->where('repositories.0.state', 'ready')
            ->where('repositories.0.prReviewEnabled', true)
            ->where('repositories.1.state', 'running')
            ->where('repositories.2.state', 'running')
            ->where('repositories.3.state', 'failed')
            ->where('repositories.3.detail', 'Setup was cancelled.')
            ->where('repositories.4.state', 'waiting')
            ->where('repositories.4.position', 1));
});

it('stays on the progress page after running setup again from there', function () {
    repositorySettingsSetup('acme/widgets', 'pending', TaskStatus::Running);
    $progress = route('repos.adding', ['ids' => ['acme/widgets']]);

    $this->from($progress)->post(route('repos.rerun-setup', Repository::where('slug', 'acme/widgets')->sole()), ['stay' => true])->assertRedirect($progress);

    $this->get($progress)->assertInertia(fn (Assert $page) => $page->where('repositories.0.state', 'running'));
});

it('does not send a person back to a thread they cannot open', function () {
    $thread = Thread::factory()->private()->create();

    $this->post(route('repos.store'), repositorySettingsForm(['thread' => $thread->public_id]))
        ->assertRedirect(route('repos.edit', Repository::query()->withoutVisibilityScope()->latest('id')->firstOrFail()));
});
