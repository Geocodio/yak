<?php

use App\Channels\Sentry\Service;
use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
});

it('sends a guest to the login page and does nothing', function () {
    $repository = Repository::factory()->create();

    foreach ([
        $this->get(route('repos')),
        $this->get(route('repos.runs.index', $repository)),
        $this->get(route('repos.risk-profile.show', $repository)),
        $this->put(route('repos.approvals.update', $repository), ['level' => 3, 'mode' => 'shadow']),
        $this->post(route('repos.concerns.draft', $repository)),
    ] as $response) {
        $response->assertRedirect(route('login'));
    }

    expect($repository->fresh()->approval_level)->toBe(1)->and(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('refuses every managing action of somebody who does not administer the repository', function () {
    $repository = Repository::factory()->create(['sentry_projects' => ['backend']]);
    $run = YakTask::factory()->failed()->create(['repo' => $repository->slug, 'mode' => 'setup']);
    $before = $repository->fresh()->getAttributes();
    $this->actingAs(User::factory()->create());

    foreach ([
        ['put', 'repos.approvals.update', ['level' => 3, 'mode' => 'shadow']],
        ['post', 'repos.approvals.check'],
        ['post', 'repos.approvals.review', [], [7]],
        ['patch', 'repos.update', ['name' => 'Taken over']],
        ['delete', 'repos.destroy'],
        ['post', 'repos.toggle-active'],
        ['post', 'repos.rerun-setup'],
        ['post', 'repos.config.refresh'],
        ['post', 'repos.config.migrate'],
        ['post', 'repos.review-open-prs'],
        ['post', 'repos.concerns.draft'],
        ['post', 'repos.rebuild-deployments'],
        ['put', 'repos.manifest.update', ['port' => 80, 'health_probe_path' => '/']],
        ['post', 'repos.sentry-alerts.retry'],
        ['put', 'repos.review-deep.update', []],
        ['post', 'repos.runs.retry', [], [$run]],
    ] as $case) {
        [$method, $name] = $case;
        $url = route($name, [$repository, ...($case[3] ?? [])]);

        expect($this->{$method}($url, $case[2] ?? [])->status())->toBe(403, $name);
    }

    expect($repository->fresh()->getAttributes())->toBe($before)->and(YakTask::count())->toBe(1)
        ->and($run->fresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertNothingPushed();
});

it('leaves the fields that reach past one repository to Yak admins', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/site', 'name' => 'Site', 'is_default' => false]);
    $path = $repository->path;
    $member = User::factory()->create();
    askGitHubWhoOpensRepositories();
    letOpen($repository, RepositoryPermission::Admin, $member);

    $this->actingAs($member)->patch(route('repos.update', $repository), [
        'name' => 'Renamed',
        'is_default' => true,
        'sentry_projects' => ['backend'],
        'sentry_policy' => ['dailyLimit' => 2],
        'slug' => 'acme/other',
        'path' => '/tmp/elsewhere',
    ])->assertSessionHasNoErrors()->assertRedirect();

    expect($repository->fresh())
        ->name->toBe('Renamed')
        ->is_default->toBeFalse()
        ->sentry_projects->toBeNull()
        ->sentry_policy->toBeNull()
        ->slug->toBe('acme/site')
        ->path->toBe($path);
});

it('tells only a Yak admin the names of the Sentry projects', function (string $route) {
    $repository = Repository::factory()->create();
    $this->actingAs(User::factory()->create());

    $this->get(route($route, $route === 'repos.edit' ? $repository : []))
        ->assertInertia(fn (Assert $page) => $page->where('sentryProjects.state', 'ready')->where('sentryProjects.data', []));

    Queue::assertNotPushed(RefreshRemoteReadJob::class, fn (RefreshRemoteReadJob $job): bool => str_contains($job->key, 'sentry'));
})->with(['repos.create', 'repos.edit']);

it('leaves repositories the person cannot open out of the list and the setup progress', function () {
    $open = Repository::factory()->create(['slug' => 'acme/open']);
    Repository::factory()->create(['slug' => 'acme/hidden']);
    $member = User::factory()->create();
    askGitHubWhoOpensRepositories();
    letOpen($open, RepositoryPermission::Read, $member);
    $this->actingAs($member);

    $this->get(route('repos'))
        ->assertInertia(fn (Assert $page) => $page->has('repositories', 1)->where('repositories.0.slug', 'acme/open'));
    $this->get(route('repos.adding', ['ids' => ['acme/open', 'acme/hidden']]))
        ->assertInertia(fn (Assert $page) => $page->has('repositories', 1)->where('repositories.0.slug', 'acme/open'));
});

it('keeps the name of a repository the person cannot open away from its Sentry project', function () {
    $this->mock(Service::class)->shouldReceive('listProjects')->andReturn([['slug' => 'backend', 'name' => 'backend']]);
    Repository::factory()->create(['name' => 'Secret name', 'sentry_projects' => ['backend']]);
    $repository = Repository::factory()->create();
    $admin = User::factory()->admin()->create();
    askGitHubWhoOpensRepositories();
    letOpen($repository, RepositoryPermission::Admin, $admin);

    $this->actingAs($admin)->patch(route('repos.update', $repository), ['sentry_projects' => ['backend']])
        ->assertSessionHasErrors(['sentry_projects.0' => '"backend" is already linked to another repository.']);

    $this->get(route('repos.edit', $repository));
    runPushedJobs(RefreshRemoteReadJob::class);
    $this->get(route('repos.edit', $repository))
        ->assertInertia(fn (Assert $page) => $page->where('sentryProjects.data.0.linkedTo', 'another repository'));
});

it('keeps a repository whose only tasks the person cannot see', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/site']);
    $thread = Thread::factory()->private()->create(['repo' => 'acme/site']);
    YakTask::factory()->create(['repo' => 'acme/site', 'thread_id' => $thread->id]);
    $this->actingAs(User::factory()->admin()->create());
    expect(YakTask::where('repo', 'acme/site')->count())->toBe(0);

    $this->delete(route('repos.destroy', $repository))->assertRedirect(route('repos.edit', $repository));

    expect(Repository::where('slug', 'acme/site')->exists())->toBeTrue();
});

it('tells the settings pages who may manage the repository', function (bool $isAdmin) {
    $repository = Repository::factory()->create();
    $this->actingAs(User::factory()->create(['is_admin' => $isAdmin]));

    $this->get(route('repos.settings.show', [$repository, 'review']))->assertInertia(fn (Assert $page) => $page
        ->where('header.canEdit', $isAdmin)
        ->where('canManage', $isAdmin));
    $this->get(route('repos.settings.show', [$repository, 'dataset']))
        ->assertInertia(fn (Assert $page) => $page->where('canApprove', $isAdmin));
})->with([true, false]);

it('leaves the dataset and the approval of its size to Yak admins', function () {
    $repository = Repository::factory()->create();
    $member = User::factory()->create();
    askGitHubWhoOpensRepositories();
    letOpen($repository, RepositoryPermission::Admin, $member);
    $this->actingAs($member);

    foreach (['repos.dataset.enable', 'repos.dataset.disable', 'repos.dataset.retry'] as $name) {
        expect($this->post(route($name, $repository))->status())->toBe(403, $name);
    }

    $this->get(route('repos.settings.show', [$repository, 'dataset']))
        ->assertInertia(fn (Assert $page) => $page->where('header.canEdit', true)->where('canApprove', false));
});
