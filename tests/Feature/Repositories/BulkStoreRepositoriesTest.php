<?php

use App\Actions\ApplyPrReviewToOpenPulls;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\FinishAddingRepositoryJob;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Repositories\InstallationRepositories;
use App\Services\Repositories\RepositoryVisibility;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

function addableItem(string $fullName, array $overrides = []): array
{
    return [
        'selected_github_repo' => $fullName,
        'selected_github_repo_id' => 1000 + crc32($fullName) % 1000,
        'name' => explode('/', $fullName)[1],
        'description' => 'A widget service',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
        'sentry_projects' => [],
        'pr_review_enabled' => false,
        ...$overrides,
    ];
}

beforeEach(function () {
    linkGitHubPerson();
    Queue::fake();
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    Cache::put('sentry-projects', [], 300);
});

test('it adds every repository and redirects to the progress page', function () {
    $this->post(route('repos.bulk-store'), [
        'repositories' => [addableItem('acme/widgets'), addableItem('acme/gadgets', ['pr_review_enabled' => true])],
        'apply_to_open_prs' => false,
        'default_responsible_user_id' => $this->user->id,
    ])->assertRedirect(route('repos.adding', ['ids' => ['acme/widgets', 'acme/gadgets']]));

    $widgets = Repository::where('slug', 'acme/widgets')->firstOrFail();
    expect($widgets->github_full_name)->toBe('acme/widgets')
        ->and($widgets->git_url)->toBe('https://github.com/acme/widgets.git')
        ->and($widgets->pr_review_enabled)->toBeFalse()
        ->and($widgets->default_responsible_user_id)->toBe($this->user->id)
        ->and(Repository::where('slug', 'acme/gadgets')->value('pr_review_enabled'))->toBeTrue()
        ->and(YakTask::where('repo', 'acme/widgets')->count())->toBe(1);
    Queue::assertPushed(SetupYakJob::class, 2);
});

test('it creates the valid repositories and sends the failed ones back with their errors', function () {
    Repository::factory()->create(['slug' => 'acme/existing', 'github_full_name' => 'acme/existing']);

    $this->from(route('repos.create'))->post(route('repos.bulk-store'), [
        'repositories' => [addableItem('acme/existing'), addableItem('acme/widgets'), addableItem('acme/broken', ['name' => ''])],
    ])->assertRedirect(route('repos.create'))
        ->assertSessionHasErrors(['repositories.0.selected_github_repo', 'repositories.2.name'])
        ->assertSessionMissing('errors.repositories.1')
        ->assertSessionHas('added', ['acme/widgets']);

    expect(Repository::where('slug', 'acme/widgets')->exists())->toBeTrue()
        ->and(Repository::where('slug', 'acme/broken')->exists())->toBeFalse();
});

test('a Sentry project that an earlier repository of the batch took fails the later one', function () {
    $this->post(route('repos.bulk-store'), [
        'repositories' => [
            addableItem('acme/widgets', ['sentry_projects' => ['acme-web']]),
            addableItem('acme/gadgets', ['sentry_projects' => ['acme-web']]),
        ],
    ])->assertSessionHasErrors(['repositories.1.sentry_projects.0']);

    expect(Repository::where('slug', 'acme/widgets')->first()->sentry_projects)->toBe(['acme-web'])
        ->and(Repository::where('slug', 'acme/gadgets')->exists())->toBeFalse();
});

test('it hands the open pull request review to a job only for repositories with review on', function () {
    $this->post(route('repos.bulk-store'), [
        'repositories' => [addableItem('acme/widgets'), addableItem('acme/gadgets', ['pr_review_enabled' => true])],
        'apply_to_open_prs' => true,
    ])->assertRedirect();

    $jobFor = fn (string $slug) => Queue::pushed(FinishAddingRepositoryJob::class)->first(fn (FinishAddingRepositoryJob $job): bool => $job->repositoryId === Repository::where('slug', $slug)->value('id'));
    expect($jobFor('acme/widgets')->reviewOpenPullRequests)->toBeFalse()
        ->and($jobFor('acme/gadgets')->reviewOpenPullRequests)->toBeTrue()
        ->and($jobFor('acme/gadgets')->detectCiSystem)->toBeFalse();
});

test('a repository whose CI system is still being detected is created and detected by the job', function () {
    $this->post(route('repos.bulk-store'), [
        'repositories' => [addableItem('acme/widgets', ['ci_system' => ''])],
    ])->assertSessionHasNoErrors();

    expect(Repository::where('slug', 'acme/widgets')->value('ci_system'))->toBe('none');
    Queue::assertPushed(FinishAddingRepositoryJob::class, fn (FinishAddingRepositoryJob $job): bool => $job->detectCiSystem);
});

test('the finishing job detects the CI system, reads the visibility and reviews the open pull requests', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'ci_system' => 'none']);
    $this->mock(InstallationRepositories::class)->shouldReceive('detectCiSystem')->with('acme/widgets')->once()->andReturn('github_actions');
    $this->mock(RepositoryVisibility::class)->shouldReceive('ensureKnown')->once();
    $this->mock(ApplyPrReviewToOpenPulls::class)->shouldReceive('__invoke')->once()->andReturn(['queued' => 1, 'alreadyReviewing' => 0, 'skipped' => 0, 'totalOpen' => 1]);

    app()->call([new FinishAddingRepositoryJob($repository->id, true, true), 'handle']);

    expect($repository->fresh()->ci_system)->toBe('github_actions');
});

test('a failing visibility lookup or review does not fail the finishing job', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets']);
    $this->mock(RepositoryVisibility::class)->shouldReceive('ensureKnown')->andThrow(new RuntimeException('GitHub is down'));
    $this->mock(ApplyPrReviewToOpenPulls::class)->shouldReceive('__invoke')->once()->andThrow(new RuntimeException('GitHub is down'));

    app()->call([new FinishAddingRepositoryJob($repository->id, false, true), 'handle']);

    expect(Repository::where('slug', 'acme/widgets')->exists())->toBeTrue();
});

test('a GitHub repository id that is already on Yak fails its item and not the batch', function () {
    Repository::factory()->create(['slug' => 'acme/old-name', 'github_full_name' => 'acme/old-name', 'github_repo_id' => 555]);

    $this->post(route('repos.bulk-store'), [
        'repositories' => [addableItem('acme/new-name', ['selected_github_repo_id' => 555]), addableItem('acme/widgets')],
    ])->assertSessionHasErrors(['repositories.0.selected_github_repo'])->assertSessionHas('added', ['acme/widgets']);
});

test('a malformed repository name fails its item and not the batch', function () {
    $this->post(route('repos.bulk-store'), [
        'repositories' => [addableItem('acme/widgets'), ['selected_github_repo' => ['acme/x'], 'name' => 'x', 'default_branch' => 'main', 'ci_system' => 'none']],
    ])->assertSessionHasErrors(['repositories.1.selected_github_repo'])->assertSessionHas('added', ['acme/widgets']);
});
test('an empty batch is refused', function () {
    $this->post(route('repos.bulk-store'), ['repositories' => []])->assertSessionHasErrors('repositories');
});

test('the progress page lists the repositories with their setup state', function () {
    Repository::factory()->create(['slug' => 'acme/ready', 'name' => 'ready', 'setup_status' => 'ready', 'pr_review_enabled' => true]);
    Repository::factory()->create(['slug' => 'acme/running', 'name' => 'running', 'setup_status' => 'running']);
    Repository::factory()->create(['slug' => 'acme/waiting', 'name' => 'waiting', 'setup_status' => 'pending']);

    $this->get(route('repos.adding', ['ids' => ['acme/ready', 'acme/running', 'acme/waiting']]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Repositories/Adding')
            ->has('repositories', 3)
            ->where('repositories.0.state', 'ready')
            ->where('repositories.0.prReviewEnabled', true)
            ->where('repositories.1.state', 'running')
            ->where('repositories.2.state', 'waiting')
            ->where('repositories.2.position', 1));
});

test('the pick page lists only repositories that are not on Yak, with the count of those that are', function () {
    Repository::factory()->create(['slug' => 'acme/existing', 'github_full_name' => 'acme/existing']);
    Cache::put('github-installation-repos', [
        ['id' => 1, 'full_name' => 'acme/existing', 'name' => 'existing', 'description' => null, 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/existing.git', 'pushed_at' => null, 'private' => true, 'language' => 'PHP', 'archived' => false],
        ['id' => 2, 'full_name' => 'acme/widgets', 'name' => 'widgets', 'description' => 'Widgets', 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/widgets.git', 'pushed_at' => '2026-12-01T10:00:00Z', 'private' => false, 'language' => 'Go', 'archived' => true],
    ], 300);
    config(['yak.channels.github.installation_id' => 42]);

    $this->get(route('repos.create'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Repositories/Create')
            ->missing('catalog')
            ->loadDeferredProps(fn (Assert $reloaded) => $reloaded
                ->has('catalog.repositories', 1)
                ->where('catalog.repositories.0.fullName', 'acme/widgets')
                ->where('catalog.repositories.0.archived', true)
                ->where('catalog.onYakCount', 1)
                ->where('catalog.error', null)));
});

test('the pick page says when GitHub is not reachable', function () {
    Cache::forget('github-installation-repos');
    config(['yak.channels.github.installation_id' => 0]);

    $this->get(route('repos.create'))
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reloaded) => $reloaded
            ->has('catalog.repositories', 0)
            ->where('catalog.error', fn (string $message): bool => str_contains($message, 'GitHub App'))));
});

test('a re-run from the progress page stays on that page and a running re-run shows as running', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'setup_status' => 'pending']);
    $task = YakTask::factory()->create(['repo' => 'acme/widgets', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Running]);
    $repository->update(['setup_task_id' => $task->id]);

    $this->from(route('repos.adding', ['ids' => ['acme/widgets']]))->post(route('repos.rerun-setup', $repository), ['stay' => true])
        ->assertRedirect(route('repos.adding', ['ids' => ['acme/widgets']]));

    $this->get(route('repos.adding', ['ids' => ['acme/widgets']]))
        ->assertInertia(fn (Assert $page) => $page->where('repositories.0.state', 'running'));
});

test('the queue position leaves out a re-run that is already running', function () {
    $running = Repository::factory()->create(['slug' => 'acme/rerun', 'setup_status' => 'pending']);
    $runningTask = YakTask::factory()->create(['repo' => 'acme/rerun', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Running]);
    $running->update(['setup_task_id' => $runningTask->id]);
    $waiting = Repository::factory()->create(['slug' => 'acme/waiting', 'name' => 'waiting', 'setup_status' => 'pending']);
    $waitingTask = YakTask::factory()->create(['repo' => 'acme/waiting', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Pending]);
    $waiting->update(['setup_task_id' => $waitingTask->id]);

    $this->get(route('repos.adding', ['ids' => ['acme/rerun', 'acme/waiting']]))
        ->assertInertia(fn (Assert $page) => $page->where('repositories.1.position', 1));
});

test('a setup cancelled while it waits shows as failed and leaves the line', function () {
    $cancelled = Repository::factory()->create(['slug' => 'acme/stale', 'name' => 'stale', 'setup_status' => 'pending']);
    $cancelledTask = YakTask::factory()->create(['repo' => 'acme/stale', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Cancelled]);
    $cancelled->update(['setup_task_id' => $cancelledTask->id]);
    $waiting = Repository::factory()->create(['slug' => 'acme/fresh', 'name' => 'fresh', 'setup_status' => 'pending']);
    $waitingTask = YakTask::factory()->create(['repo' => 'acme/fresh', 'mode' => TaskMode::Setup, 'status' => TaskStatus::Pending]);
    $waiting->update(['setup_task_id' => $waitingTask->id]);

    $this->get(route('repos.adding', ['ids' => ['acme/stale', 'acme/fresh']]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('repositories.1.state', 'failed')
            ->where('repositories.1.detail', 'Setup was cancelled.')
            ->where('repositories.0.position', 1));
});

test('the finishing job has room for a long review of open pull requests', function () {
    expect((new FinishAddingRepositoryJob(1, false, true))->timeout)->toBeGreaterThan(30);
});
