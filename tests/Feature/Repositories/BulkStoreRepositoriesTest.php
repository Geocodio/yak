<?php

use App\Actions\ApplyPrReviewToOpenPulls;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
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
    $this->applyPrReview = Mockery::mock(ApplyPrReviewToOpenPulls::class);
    $this->app->instance(ApplyPrReviewToOpenPulls::class, $this->applyPrReview);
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

test('it reviews the open pull requests only for repositories with review on', function () {
    $this->applyPrReview->shouldReceive('__invoke')->once()->with(Mockery::on(fn (Repository $repository): bool => $repository->slug === 'acme/gadgets'))->andReturn(['queued' => 1, 'alreadyReviewing' => 0, 'skipped' => 0, 'totalOpen' => 1]);

    $this->post(route('repos.bulk-store'), [
        'repositories' => [addableItem('acme/widgets'), addableItem('acme/gadgets', ['pr_review_enabled' => true])],
        'apply_to_open_prs' => true,
    ])->assertRedirect();
});

test('a failing review of the open pull requests does not fail the batch', function () {
    $this->applyPrReview->shouldReceive('__invoke')->andThrow(new RuntimeException('GitHub is down'));

    $this->post(route('repos.bulk-store'), [
        'repositories' => [addableItem('acme/gadgets', ['pr_review_enabled' => true])],
        'apply_to_open_prs' => true,
    ])->assertSessionHasNoErrors()->assertRedirect(route('repos.adding', ['ids' => ['acme/gadgets']]));

    expect(Repository::where('slug', 'acme/gadgets')->exists())->toBeTrue();
});

test('a repository whose CI system is still being detected gets it detected on the server', function () {
    $this->post(route('repos.bulk-store'), [
        'repositories' => [addableItem('acme/widgets', ['ci_system' => ''])],
    ])->assertSessionHasNoErrors();

    expect(Repository::where('slug', 'acme/widgets')->value('ci_system'))->toBe('none');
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
