<?php

use App\Channels\Sentry\SentryPolicy;
use App\Jobs\SweepSentryBacklogJob;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\Repository;
use App\Models\SentryAlert;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    linkGitHubPerson();
    Queue::fake();
    $this->withoutVite();
    Http::fake();
    Cache::put('github-installation-repos', [], 300);
    Cache::put('sentry-projects', [], 300);
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

function validSentryPolicy(array $overrides = []): array
{
    return ['minimumLevel' => 'warning', 'eventCount' => 8, 'window' => '1w', 'dailyLimit' => 4, 'includeBacklog' => false, ...$overrides];
}

it('saves the global policy, queues the sync for linked repositories and never calls Sentry', function () {
    $linked = Repository::factory()->create(['sentry_projects' => ['backend']]);
    Repository::factory()->create();

    $this->put(route('automations.built-in.sentry-policy.update'), validSentryPolicy())->assertRedirect();

    expect(SentryPolicy::global()->values)->toBe(validSentryPolicy());
    Queue::assertPushed(SyncSentryAlertsJob::class, 1);
    Queue::assertPushed(SyncSentryAlertsJob::class, fn (SyncSentryAlertsJob $job) => $job->repositoryId === $linked->id);
    Http::assertNothingSent();
});

it('only lets an admin save the global policy', function () {
    $this->actingAs(User::factory()->create());

    $this->put(route('automations.built-in.sentry-policy.update'), validSentryPolicy())->assertForbidden();
});

it('validates the global policy', function (array $overrides, string $field) {
    $this->put(route('automations.built-in.sentry-policy.update'), validSentryPolicy($overrides))->assertSessionHasErrors($field);
})->with([
    'unknown level' => [['minimumLevel' => 'info'], 'minimumLevel'],
    'no events' => [['eventCount' => 0], 'eventCount'],
    'unknown window' => [['window' => '2d'], 'window'],
    'no limit' => [['dailyLimit' => 0], 'dailyLimit'],
    'backlog not a boolean' => [['includeBacklog' => 'maybe'], 'includeBacklog'],
    'missing level' => [['minimumLevel' => null], 'minimumLevel'],
]);

it('saves a repository override, queues the sync and the first backlog sweep, and never calls Sentry', function () {
    $repository = Repository::factory()->create();

    $this->patch(route('repos.update', $repository), ['sentry_projects' => ['backend'], 'sentry_policy' => ['eventCount' => 12, 'window' => null]])->assertRedirect();

    expect($repository->fresh()->sentry_policy)->toBe(['eventCount' => 12]);
    Queue::assertPushed(SyncSentryAlertsJob::class, fn (SyncSentryAlertsJob $job) => $job->repositoryId === $repository->id);
    Queue::assertPushed(SweepSentryBacklogJob::class, fn (SweepSentryBacklogJob $job) => $job->repositoryId === $repository->id);
    Http::assertNothingSent();
});

it('queues only the sync when the policy changes on an already linked repository, and nothing when nothing changed', function () {
    $repository = Repository::factory()->create(['sentry_projects' => ['backend']]);

    $this->patch(route('repos.update', $repository), ['sentry_policy' => ['dailyLimit' => 2]])->assertRedirect();
    Queue::assertPushed(SyncSentryAlertsJob::class, 1);
    Queue::assertNotPushed(SweepSentryBacklogJob::class);

    $this->patch(route('repos.update', $repository), ['sentry_policy' => ['dailyLimit' => 2]])->assertRedirect();
    Queue::assertPushed(SyncSentryAlertsJob::class, 1);
});

it('clears the override when every field is null', function () {
    $repository = Repository::factory()->create(['sentry_policy' => ['dailyLimit' => 2]]);

    $this->patch(route('repos.update', $repository), ['sentry_policy' => ['dailyLimit' => null]])->assertRedirect();

    expect($repository->fresh()->sentry_policy)->toBeNull();
});

it('validates the repository override', function (array $policy, string $field) {
    $repository = Repository::factory()->create();

    $this->patch(route('repos.update', $repository), ['sentry_policy' => $policy])->assertSessionHasErrors("sentry_policy.{$field}");
})->with([
    'unknown level' => [['minimumLevel' => 'debug'], 'minimumLevel'],
    'zero events' => [['eventCount' => 0], 'eventCount'],
    'unknown window' => [['window' => '5m'], 'window'],
    'zero limit' => [['dailyLimit' => 0], 'dailyLimit'],
]);

it('runs the sync again from the try again route', function () {
    $repository = Repository::factory()->create(['sentry_projects' => ['backend']]);

    $this->post(route('repos.sentry-alerts.retry', $repository))->assertRedirect();

    Queue::assertPushed(SyncSentryAlertsJob::class, fn (SyncSentryAlertsJob $job) => $job->repositoryId === $repository->id);
    Http::assertNothingSent();
});

it('shows the policy, the defaults, the alerts and today to the settings page', function () {
    $repository = Repository::factory()->create(['sentry_projects' => ['backend'], 'sentry_policy' => ['eventCount' => 3]]);
    SentryAlert::factory()->create(['repository_id' => $repository->id, 'project_slug' => 'backend', 'status' => 'failed', 'error' => 'No permission']);

    $r = $this->get(route('repos.edit', $repository));
    $r->assertInertia(fn (Assert $page) => $page
        ->where('repository.sentryPolicy', ['minimumLevel' => null, 'eventCount' => 3, 'window' => null, 'dailyLimit' => null, 'includeBacklog' => null])
        ->where('sentryDefaults', SentryPolicy::DEFAULTS)
        ->where('sentryAlerts', [['projectSlug' => 'backend', 'status' => 'failed', 'error' => 'No permission']])
        ->where('sentryToday', ['started' => 0, 'waiting' => null]));
});

it('shows the global policy and the alert summary on the automations row', function () {
    config()->set('yak.channels.sentry.app_slug', 'yak-app');
    SentryAlert::factory()->create(['status' => 'active']);
    SentryAlert::factory()->create(['status' => 'failed']);

    $this->get(route('automations.index'))->assertInertia(fn (Assert $page) => $page
        ->where('builtIns', fn ($rows) => collect($rows)->firstWhere('id', 'sentry')['sentryPolicy'] === SentryPolicy::DEFAULTS
            && collect($rows)->firstWhere('id', 'sentry')['sentryAlertSummary']['activeCount'] === 1
            && collect($rows)->firstWhere('id', 'sentry')['sentryAlertSummary']['failedCount'] === 1
            && collect($rows)->firstWhere('id', 'ci-failure')['sentryPolicy'] === null));
});
