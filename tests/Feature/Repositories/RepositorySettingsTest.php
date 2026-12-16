<?php

use App\Channels\GitHub\AppService;
use App\Jobs\Repositories\ReviewOpenPullRequestsJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    $this->actingAs(User::factory()->create(['is_admin' => true]));
});

test('each section url renders its component with the shared header', function (string $section, string $component) {
    $repo = Repository::factory()->create(['slug' => 'acme/site', 'approval_level' => 3, 'approval_mode' => 'enforce']);

    $url = $section === 'general' ? route('repos.edit', $repo) : route('repos.settings.show', ['repository' => $repo, 'section' => $section]);

    $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component($component)
        ->where('header.slug', 'acme/site')
        ->where('header.approval.level', 3)
        ->where('header.approval.mode', 'enforce')
        ->has('header.sections', 8)
        ->where('yakConfig.state', 'loading'));
})->with([
    ['general', 'Repositories/Settings/General'],
    ['review', 'Repositories/Settings/Review'],
    ['previews', 'Repositories/Settings/Previews'],
    ['sandbox', 'Repositories/Settings/Sandbox'],
    ['accounts', 'Repositories/Settings/Accounts'],
    ['danger', 'Repositories/Settings/Danger'],
]);

test('the approvals page receives the header', function () {
    $repo = Repository::factory()->create();

    $this->get(route('repos.approvals.show', $repo))->assertInertia(fn (Assert $page) => $page
        ->where('header.approval.level', 1)
        ->where('header.approval.mode', 'off'));
});

test('an unknown section returns 404', function () {
    $repo = Repository::factory()->create();

    $this->get("/repos/{$repo->slug}/settings/nope")->assertClientError();
    $this->get("/repos/{$repo->slug}/settings/approvals")->assertClientError();
});

test('saving one field leaves every other section untouched', function () {
    $repo = Repository::factory()->create([
        'name' => 'Keep Me',
        'public_site_url' => null,
        'preview_manifest' => ['port' => 5000, 'health_probe_path' => '/', 'cold_start' => '', 'checkout_refresh' => '', 'wake_timeout_seconds' => 60],
        'pr_review_path_excludes' => ['vendor/**'],
        'pr_review_enabled' => true,
        'deployments_enabled' => true,
        'is_active' => true,
        'description' => 'Hello',
    ]);

    $this->patch(route('repos.update', $repo), ['public_site_url' => 'https://a.test'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $fresh = $repo->fresh();
    expect($fresh->public_site_url)->toBe('https://a.test')
        ->and($fresh->name)->toBe('Keep Me')
        ->and($fresh->description)->toBe('Hello')
        ->and($fresh->preview_manifest['port'])->toBe(5000)
        ->and($fresh->pr_review_path_excludes)->toBe(['vendor/**'])
        ->and($fresh->pr_review_enabled)->toBeTrue()
        ->and($fresh->deployments_enabled)->toBeTrue()
        ->and($fresh->is_active)->toBeTrue();
});

test('saving a single field redirects back with a saved message', function () {
    $repo = Repository::factory()->create();

    $this->from(route('repos.settings.show', ['repository' => $repo, 'section' => 'review']))
        ->patch(route('repos.update', $repo), ['path_excludes' => ['a/**']])
        ->assertRedirect(route('repos.settings.show', ['repository' => $repo, 'section' => 'review']))
        ->assertSessionHas('success', 'Saved.');
});

test('a blank optional text field clears the column', function () {
    $repo = Repository::factory()->create(['description' => 'Hello', 'sentry_projects' => ['x']]);

    $this->patch(route('repos.update', $repo), ['description' => '', 'sentry_projects' => null])->assertSessionHasNoErrors();

    expect($repo->fresh()->description)->toBeNull()->and($repo->fresh()->sentry_projects)->toBeNull();
});

test('turning pr review on without apply_to_open_prs enqueues nothing', function () {
    Bus::fake();
    $repo = Repository::factory()->create(['pr_review_enabled' => false]);
    $github = mock(AppService::class);
    $github->shouldNotReceive('listOpenPullRequests');
    app()->instance(AppService::class, $github);

    $this->patch(route('repos.update', $repo), ['pr_review_enabled' => true, 'apply_to_open_prs' => false])->assertSessionHasNoErrors();

    expect($repo->fresh()->pr_review_enabled)->toBeTrue()
        ->and(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('turning pr review on with apply_to_open_prs queues the review of the open pull requests', function () {
    $repo = Repository::factory()->create(['pr_review_enabled' => false, 'slug' => 'acme/api']);
    Http::preventStrayRequests();

    $this->patch(route('repos.update', $repo), ['pr_review_enabled' => true, 'apply_to_open_prs' => true])->assertSessionHasNoErrors();

    Queue::assertPushed(ReviewOpenPullRequestsJob::class, 1);
    expect(YakTask::count())->toBe(0);
});

test('store still requires the create fields', function () {
    $this->post(route('repos.store'), [])->assertSessionHasErrors(['name', 'git_url', 'default_branch', 'ci_system']);
});

test('index rows carry the approval level and mode', function () {
    Repository::factory()->create(['slug' => 'a/b', 'approval_level' => 4, 'approval_mode' => 'shadow']);

    $this->get(route('repos'))->assertInertia(fn (Assert $page) => $page
        ->has('repositories.0', fn (Assert $row) => $row
            ->where('approvalLevel', 4)
            ->where('approvalMode', 'shadow')
            ->etc()));
});

test('general counts the days of shadow reviews at a level above 1', function () {
    $repo = Repository::factory()->create(['slug' => 'acme/site', 'approval_level' => 2, 'approval_mode' => 'shadow']);
    PrReview::factory()->create(['repo' => 'acme/site', 'risk_assessment' => ['mode' => 'shadow', 'level' => 2], 'created_at' => now()->subDays(20)]);
    PrReview::factory()->create(['repo' => 'acme/site', 'risk_assessment' => ['mode' => 'off', 'level' => 1], 'created_at' => now()->subDays(40)]);

    $this->get(route('repos.edit', $repo))->assertInertia(fn (Assert $page) => $page->where('shadowDays', 20));
});

test('general reads the open concerns pull request in the background and survives GitHub failing', function () {
    $repo = Repository::factory()->create(['slug' => 'acme/site']);
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('findOpenPullRequestForBranch')->once()->andReturn(['number' => 9431, 'html_url' => 'https://github.com/acme/site/pull/9431']);
    $this->instance(AppService::class, $github);

    $this->get(route('repos.edit', $repo))->assertInertia(fn (Assert $page) => $page
        ->where('concernsPullRequest.state', 'loading'));

    runRemoteReads();

    $this->get(route('repos.edit', $repo))->assertInertia(fn (Assert $page) => $page
        ->where('concernsPullRequest.state', 'ready')
        ->where('concernsPullRequest.data.pullRequest.number', 9431));
});

test('general shows the concerns pull request as unreachable when GitHub fails', function () {
    $repo = Repository::factory()->create(['slug' => 'acme/site']);
    $failing = Mockery::mock(AppService::class);
    $failing->shouldReceive('findOpenPullRequestForBranch')->andThrow(new RuntimeException('down'));
    $this->instance(AppService::class, $failing);

    $this->get(route('repos.edit', $repo));
    runRemoteReads();

    $this->get(route('repos.edit', $repo))->assertInertia(fn (Assert $page) => $page
        ->where('concernsPullRequest.state', 'unreachable')
        ->where('concernsPullRequest.data', null));
});

it('saves several sentry projects, trimmed and de-duplicated', function () {
    $repo = Repository::factory()->create(['sentry_projects' => null]);

    $this->patch(route('repos.update', $repo), ['sentry_projects' => [' yak ', 'yak-ios', '']])->assertSessionHasNoErrors();

    expect($repo->fresh()->sentry_projects)->toBe(['yak', 'yak-ios']);
});

it('refuses a sentry project that another repository links', function () {
    Repository::factory()->create(['name' => 'Geocodio/website', 'sentry_projects' => ['yak-docs']]);
    $repo = Repository::factory()->create(['sentry_projects' => null]);

    $this->patch(route('repos.update', $repo), ['sentry_projects' => ['yak-docs']])
        ->assertSessionHasErrors(['sentry_projects.0' => '"yak-docs" is already linked to Geocodio/website.']);

    expect($repo->fresh()->sentry_projects)->toBeNull();
});

it('keeps a sentry project the same repository already links', function () {
    $repo = Repository::factory()->create(['sentry_projects' => ['yak']]);

    $this->patch(route('repos.update', $repo), ['sentry_projects' => ['yak', 'yak-ios']])->assertSessionHasNoErrors();

    expect($repo->fresh()->sentry_projects)->toBe(['yak', 'yak-ios']);
});

it('clears the sentry projects with an empty list', function () {
    $repo = Repository::factory()->create(['sentry_projects' => ['yak']]);

    $this->patch(route('repos.update', $repo), ['sentry_projects' => []])->assertSessionHasNoErrors();

    expect($repo->fresh()->sentry_projects)->toBeNull();
});
