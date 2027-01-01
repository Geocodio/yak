<?php

use App\Jobs\Repositories\RefreshRepositoryVisibilityJob;
use App\Jobs\Repositories\ReviewOpenPullRequestsJob;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->actingAs(User::factory()->admin()->create());
});

/** The fields that the whole form always sends. */
function repositorySettingsPayload(Repository $repository, array $overrides = []): array
{
    return [...$repository->only(['slug', 'name', 'git_url', 'path', 'default_branch', 'ci_system']), ...$overrides];
}

it('saves one field and leaves every other one untouched', function () {
    $repository = Repository::factory()->create([
        'name' => 'Keep Me', 'description' => 'Hello', 'public_site_url' => null, 'preview_repair_enabled' => false,
        'preview_manifest' => ['port' => 5000], 'pr_review_path_excludes' => ['vendor/**'],
        'pr_review_enabled' => true, 'deployments_enabled' => true, 'is_active' => true,
    ]);
    $page = route('repos.settings.show', [$repository, 'review']);

    $this->from($page)->patch(route('repos.update', $repository), ['public_site_url' => 'https://a.test'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Saved.')
        ->assertRedirect($page);

    expect($repository->fresh())
        ->public_site_url->toBe('https://a.test')
        ->name->toBe('Keep Me')
        ->description->toBe('Hello')
        ->preview_repair_enabled->toBeFalse()
        ->preview_manifest->toBe(['port' => 5000])
        ->pr_review_path_excludes->toBe(['vendor/**'])
        ->pr_review_enabled->toBeTrue()
        ->deployments_enabled->toBeTrue()
        ->is_active->toBeTrue();
    Queue::assertPushed(RefreshRepositoryVisibilityJob::class, fn (RefreshRepositoryVisibilityJob $job): bool => $job->repositoryId === $repository->id);
});

it('saves the fields of the whole form', function () {
    $owner = User::factory()->create();
    $previousDefault = Repository::factory()->default()->create();
    $repository = Repository::factory()->create(['deployments_enabled' => false, 'preview_manifest' => null]);
    $manifest = ['port' => 4000, 'health_probe_path' => '/healthz', 'cold_start' => 'docker compose up -d', 'checkout_refresh' => 'composer install', 'wake_timeout_seconds' => 90];

    $this->patch(route('repos.update', $repository), repositorySettingsPayload($repository, [
        'agent_instructions' => '- Use pnpm.',
        'public_site_url' => 'https://www.example.com',
        'default_responsible_user_id' => $owner->id,
        'is_default' => true,
        'pr_review_enabled' => true,
        'deployments_enabled' => true,
        'preview_repair_enabled' => false,
        'path_excludes' => ['custom/**'],
        'manifest' => $manifest,
    ]))->assertSessionHasNoErrors()->assertRedirect();

    expect($repository->fresh())
        ->agent_instructions->toBe('- Use pnpm.')
        ->public_site_url->toBe('https://www.example.com')
        ->default_responsible_user_id->toBe($owner->id)
        ->is_default->toBeTrue()
        ->pr_review_enabled->toBeTrue()
        ->deployments_enabled->toBeTrue()
        ->preview_repair_enabled->toBeFalse()
        ->pr_review_path_excludes->toBe(['custom/**'])
        ->preview_manifest->toEqual($manifest)
        ->and($previousDefault->fresh()->is_default)->toBeFalse();
});

it('clears the optional fields that are sent empty', function () {
    $repository = Repository::factory()->create([
        'description' => 'Hello', 'agent_instructions' => 'note', 'public_site_url' => 'https://www.example.com',
        'sentry_projects' => ['x'], 'sentry_policy' => ['dailyLimit' => 2], 'pr_review_path_excludes' => ['only-this/**'],
        'default_responsible_user_id' => User::factory()->create()->id,
    ]);

    $this->patch(route('repos.update', $repository), [
        'description' => '', 'agent_instructions' => '', 'public_site_url' => '', 'sentry_projects' => [],
        'sentry_policy' => ['dailyLimit' => null], 'path_excludes' => null, 'default_responsible_user_id' => '',
    ])->assertSessionHasNoErrors();

    expect($repository->fresh())
        ->description->toBeNull()
        ->agent_instructions->toBeNull()
        ->public_site_url->toBeNull()
        ->sentry_projects->toBeNull()
        ->sentry_policy->toBeNull()
        ->pr_review_path_excludes->toBeNull()
        ->default_responsible_user_id->toBeNull();
});

it('refuses bad values and saves nothing', function () {
    Repository::factory()->create(['slug' => 'taken-slug']);
    $repository = Repository::factory()->create(['preview_manifest' => null]);
    $before = $repository->fresh()->getAttributes();

    $this->patch(route('repos.update', $repository), repositorySettingsPayload($repository, [
        'slug' => 'taken-slug',
        'path' => 'somewhere',
        'git_url' => 'https://github.com/acme/somebody-elses.git',
        'public_site_url' => 'not a url',
        'path_excludes' => ['bad; rm -rf'],
        'default_responsible_user_id' => 999999,
        'manifest' => ['port' => 0, 'health_probe_path' => '/'],
    ]))->assertSessionHasErrors(['slug', 'path', 'git_url', 'public_site_url', 'path_excludes.0', 'default_responsible_user_id', 'manifest.port']);
    $this->patch(route('repos.update', $repository), ['manifest' => ['health_probe_path' => '/']])->assertSessionHasErrors(['manifest.port']);

    expect($repository->fresh()->getAttributes())->toBe($before);
});

it('saves the preview manifest on its own and goes back', function () {
    $repository = Repository::factory()->create(['preview_manifest' => null]);

    $this->from('/origin')->put(route('repos.manifest.update', $repository), [
        'port' => 8080, 'health_probe_path' => '/', 'cold_start' => 'docker compose up -d', 'checkout_refresh' => '', 'wake_timeout_seconds' => 120,
    ])->assertRedirect('/origin');

    expect($repository->fresh()->preview_manifest)->toEqual(['port' => 8080, 'health_probe_path' => '/', 'cold_start' => 'docker compose up -d', 'checkout_refresh' => '', 'wake_timeout_seconds' => 120]);
});

it('refuses a preview manifest with port 0', function () {
    $repository = Repository::factory()->create(['preview_manifest' => null]);

    $this->put(route('repos.manifest.update', $repository), ['port' => 0, 'health_probe_path' => '/', 'wake_timeout_seconds' => 120])->assertSessionHasErrors(['port']);

    expect($repository->fresh()->preview_manifest)->toBeNull();
});

it('queues the check of the open pull requests only when checks are turned on with that wish', function (bool $apply, int $jobs) {
    $repository = Repository::factory()->create(['pr_review_enabled' => false]);

    $this->patch(route('repos.update', $repository), ['pr_review_enabled' => true, 'apply_to_open_prs' => $apply])->assertSessionHasNoErrors();

    Queue::assertPushed(ReviewOpenPullRequestsJob::class, $jobs);
    expect(YakTask::count())->toBe(0);
    expect($repository->fresh()->pr_review_enabled)->toBeTrue();
})->with([[true, 1], [false, 0]]);
