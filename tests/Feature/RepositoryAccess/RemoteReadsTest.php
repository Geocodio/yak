<?php

use App\Channels\GitHub\AppService;
use App\Channels\Sentry\Service as SentryService;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Repositories\RefreshRepositoryVisibilityJob;
use App\Models\Repository;
use App\Models\User;
use App\Services\CoOwner\CoOwnerGateStatus;
use App\Services\Repositories\RepositoryRemoteReads;
use App\Services\Repositories\RepositoryVisibility;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Runs the queued remote reads the page pushed, as the queue worker would.
 */
function accessRunPushedReads(): void
{
    Queue::pushed(RefreshRemoteReadJob::class)->each(fn (RefreshRemoteReadJob $job) => $job->handle());
}

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create(['is_admin' => true]);
    $this->actingAs($this->user);
});

it('reads the required checks on the review tab in the background', function () {
    $repo = Repository::factory()->create();
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('requiredStatusChecks')->once()->andReturn(['present' => true, 'names' => ['tests', 'lint']]);
    $this->instance(AppService::class, $github);
    $url = route('repos.settings.show', ['repository' => $repo, 'section' => 'review']);

    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('requiredChecks.state', 'loading'));
    accessRunPushedReads();

    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('requiredChecks.state', 'ready')
        ->where('requiredChecks.data.names', ['tests', 'lint']));
});

it('reads the co-owner gate status in the background', function () {
    $repo = Repository::factory()->create();
    $status = ['mode' => 'off', 'source' => 'none', 'profile' => null, 'fallbackOwner' => null];
    $this->mock(CoOwnerGateStatus::class)->shouldReceive('for')->once()->andReturn($status);
    $url = route('repos.settings.show', ['repository' => $repo, 'section' => 'review']);

    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('coOwnerGate.state', 'loading'));
    accessRunPushedReads();

    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('coOwnerGate.state', 'ready')->where('coOwnerGate.data.mode', 'off'));
});

it('reads the Sentry projects in the background for the create and general pages', function () {
    $repo = Repository::factory()->create();
    $this->mock(SentryService::class)->shouldReceive('listProjects')->once()->andReturn([['slug' => 'web', 'name' => 'Web app']]);

    $this->get(route('repos.create'))->assertInertia(fn (Assert $page) => $page->where('sentryProjects.state', 'loading'));
    accessRunPushedReads();

    $this->get(route('repos.edit', $repo))->assertInertia(fn (Assert $page) => $page
        ->where('sentryProjects.state', 'ready')
        ->where('sentryProjects.data', [['value' => 'web', 'label' => 'Web app', 'linkedTo' => null]]));
});

it('marks the Sentry projects unreachable when Sentry fails', function () {
    $this->mock(SentryService::class)->shouldReceive('listProjects')->andThrow(new RuntimeException('down'));

    $this->get(route('repos.create'));
    accessRunPushedReads();

    $this->get(route('repos.create'))->assertInertia(fn (Assert $page) => $page
        ->where('sentryProjects.state', 'unreachable')
        ->where('sentryProjects.data', null));
});

it('derives the repository holds from the stored concerns and the required checks read', function () {
    $repo = Repository::factory()->create();
    $loading = ['state' => 'loading', 'data' => null, 'updatedAt' => null, 'error' => null];
    $ready = ['state' => 'ready', 'data' => ['present' => false, 'names' => []], 'updatedAt' => now()->toIso8601String(), 'error' => null];

    expect(RepositoryRemoteReads::repositoryHolds($repo, $loading)['data'])->toBeNull()
        ->and(RepositoryRemoteReads::repositoryHolds($repo, $ready)['data'])->toContain("Branch protection on {$repo->default_branch} has no required status checks.");
});

it('finds the visibility of a saved repository in a queued job and tells the page', function () {
    $repo = Repository::factory()->create(['github_visibility' => null]);
    $this->mock(RepositoryVisibility::class)->shouldReceive('ensureKnown')->once();

    (new RefreshRepositoryVisibilityJob($repo->id))->handle(app(RepositoryVisibility::class));
});
