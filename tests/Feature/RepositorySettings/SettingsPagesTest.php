<?php

use App\Channels\GitHub\AppService;
use App\Channels\Sentry\SentryPolicy;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\SentryAlert;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    $this->actingAs(User::factory()->admin()->create());
});

function repositorySettingsSection(Repository $repository, string $section): string
{
    return $section === 'general' ? route('repos.edit', $repository) : route('repos.settings.show', [$repository, $section]);
}

it('renders each section with the shared header and reads GitHub later', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/site', 'approval_level' => 3, 'approval_mode' => 'enforce']);

    foreach (['general', 'review', 'previews', 'sandbox', 'accounts', 'danger'] as $section) {
        $this->get(repositorySettingsSection($repository, $section))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Repositories/Settings/' . ucfirst($section))
            ->where('header.slug', 'acme/site')
            ->where('header.approval', ['level' => 3, 'mode' => 'enforce'])
            ->has('header.sections', 9)
            ->where('yakConfig.state', 'loading'));
    }
});

it('reads the co-owner gate and required checks of the review section in the background', function () {
    $repository = Repository::factory()->create();

    $this->get(route('repos.settings.show', [$repository, 'review']))->assertInertia(fn (Assert $page) => $page
        ->has('repository.slug')
        ->where('coOwnerGate.state', 'loading')
        ->where('requiredChecks.state', 'loading'));

    Queue::assertPushed(RefreshRemoteReadJob::class);
});

it('has no section beyond the known ones', function () {
    $repository = Repository::factory()->create();

    foreach (['nope', 'approvals'] as $section) {
        $this->get("/repos/{$repository->slug}/settings/{$section}")->assertClientError();
    }
});

it('fills the general section with the stored settings', function () {
    $owner = User::factory()->create(['name' => 'Repo Owner']);
    $repository = Repository::factory()->create([
        'slug' => 'acme/installer', 'github_full_name' => 'acme/infrastructure', 'name' => 'Edit Test', 'path' => '/home/yak/repos/edit-test',
        'default_branch' => 'develop', 'ci_system' => 'drone', 'sentry_projects' => ['backend'], 'sentry_policy' => ['eventCount' => 3],
        'is_active' => true, 'is_default' => true, 'public_site_url' => null, 'default_responsible_user_id' => $owner->id,
    ]);
    SentryAlert::factory()->create(['repository_id' => $repository->id, 'project_slug' => 'backend', 'status' => 'failed', 'error' => 'No permission']);

    $this->get(route('repos.edit', $repository))->assertInertia(fn (Assert $page) => $page
        ->where('repository.slug', 'acme/installer')
        ->where('repository.githubFullName', 'acme/infrastructure')
        ->where('repository.githubNameDiverged', true)
        ->where('repository.name', 'Edit Test')
        ->where('repository.path', '/home/yak/repos/edit-test')
        ->where('repository.defaultBranch', 'develop')
        ->where('repository.ciSystem', 'drone')
        ->where('repository.sentryProjects', ['backend'])
        ->where('repository.isActive', true)
        ->where('repository.isDefault', true)
        ->where('repository.publicSiteUrl', null)
        ->where('repository.defaultResponsibleUserId', $owner->id)
        ->where('options.users', fn ($users) => $users->contains(fn (array $user): bool => $user === ['value' => (string) $owner->id, 'label' => 'Repo Owner']))
        ->where('repository.sentryPolicy', ['minimumLevel' => null, 'eventCount' => 3, 'window' => null, 'dailyLimit' => null, 'includeBacklog' => null])
        ->where('sentryDefaults', SentryPolicy::DEFAULTS)
        ->where('sentryAlerts', [['projectSlug' => 'backend', 'status' => 'failed', 'error' => 'No permission']])
        ->where('sentryToday', ['started' => 0, 'waiting' => null]));
});

it('counts the days of shadow checks at a level above 1', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/site']);
    PrReview::factory()->create(['repo' => 'acme/site', 'risk_assessment' => ['mode' => 'shadow', 'level' => 2], 'created_at' => now()->subDays(20)]);
    PrReview::factory()->create(['repo' => 'acme/site', 'risk_assessment' => ['mode' => 'off', 'level' => 1], 'created_at' => now()->subDays(40)]);

    $this->get(route('repos.edit', $repository))->assertInertia(fn (Assert $page) => $page->where('shadowDays', 20));
});

it('reads the open concerns pull request in the background', function (int $status, array $answer, string $state, ?int $number) {
    $repository = Repository::factory()->create();
    $this->partialMock(AppService::class)->shouldReceive('getInstallationToken')->andReturn('ghs_test');
    Http::fake(['api.github.com/repos/*/pulls?*' => Http::response($answer, $status)]);

    $this->get(route('repos.edit', $repository))->assertInertia(fn (Assert $page) => $page->where('concernsPullRequest.state', 'loading'));
    Queue::pushed(RefreshRemoteReadJob::class)->first(fn (RefreshRemoteReadJob $job): bool => $job->key === "repo:{$repository->id}:concerns-pr")->handle();

    $this->get(route('repos.edit', $repository))->assertInertia(fn (Assert $page) => $page
        ->where('concernsPullRequest.state', $state)
        ->where('concernsPullRequest.data', fn ($data): bool => ($data === null ? null : $data['pullRequest']['number'] ?? null) === $number));
})->with([
    'found' => [200, [['number' => 9431, 'html_url' => 'https://github.com/acme/site/pull/9431']], 'ready', 9431],
    'none open' => [200, [], 'ready', null],
    'GitHub fails' => [502, ['message' => 'Server Error'], 'unreachable', null],
]);

it('shows the newest ten setup runs of the repository', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/site']);
    YakTask::factory()->count(12)->sequence(fn ($sequence) => ['external_id' => "setup-{$sequence->index}", 'created_at' => now()->subMinutes(12 - $sequence->index)])
        ->create(['repo' => 'acme/site', 'mode' => 'setup']);
    YakTask::factory()->create(['repo' => 'acme/site', 'mode' => 'fix']);
    YakTask::factory()->create(['repo' => 'acme/other', 'mode' => 'setup']);

    $this->get(route('repos.settings.show', [$repository, 'sandbox']))->assertInertia(fn (Assert $page) => $page
        ->has('setupHistory', 10)
        ->where('setupHistory.0.id', 'setup-11')
        ->where('setupHistory.0.url', route('repos.runs.show', [$repository, YakTask::where('external_id', 'setup-11')->sole()]))
        ->where('setupHistory.9.id', 'setup-2'));
});

it('shows the preview settings', function () {
    $repository = Repository::factory()->create(['preview_repair_enabled' => false, 'preview_manifest' => ['port' => 3000, 'health_probe_path' => '/healthz']]);

    $this->get(route('repos.settings.show', [$repository, 'previews']))->assertInertia(fn (Assert $page) => $page
        ->where('manifest.port', 3000)
        ->where('manifest.healthProbePath', '/healthz')
        ->where('repository.previewRepairEnabled', false));
});

it('offers the preview notes switch only when the installation allows it', function (bool $isAllowed) {
    config(['yak.threads.app_notes' => $isAllowed]);
    $repository = Repository::factory()->create(['deployments_enabled' => true]);

    $this->patch(route('repos.update', $repository), ['preview_notes_policy_rewrite_enabled' => true])->assertSessionHasNoErrors()->assertRedirect();

    expect($repository->fresh()->preview_notes_policy_rewrite_enabled)->toBe($isAllowed);
    $this->get(route('repos.settings.show', [$repository, 'previews']))->assertInertia(fn (Assert $page) => $isAllowed
        ? $page->where('repository.previewNotesPolicyRewriteEnabled', true)
        : $page->missing('repository.previewNotesPolicyRewriteEnabled'));
})->with([true, false]);

it('reads the previews section with the same queries with and without the preview notes switch', function () {
    $repository = Repository::factory()->create(['deployments_enabled' => true]);
    $queries = function (bool $isAllowed) use ($repository): int {
        config(['yak.threads.app_notes' => $isAllowed]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('repos.settings.show', [$repository, 'previews']))->assertOk();

        return count(DB::getQueryLog());
    };
    $queries(false);

    expect($queries(true))->toBe($queries(false));
});

it('says why a repository with tasks cannot be deleted', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/site']);
    YakTask::factory()->create(['repo' => 'acme/site']);

    $this->get(route('repos.settings.show', [$repository, 'danger']))->assertInertia(fn (Assert $page) => $page
        ->where('canDelete', false)
        ->where('deleteBlockedReason', 'This repository has tasks and cannot be deleted. Deactivate it instead.'));
});
