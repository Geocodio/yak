<?php

use App\Channels\Sentry\SentryPolicy;
use App\Jobs\SweepSentryBacklogJob;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\Repository;
use App\Models\SentryAlert;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    $this->actingAs(User::factory()->admin()->create());
});

function repositorySettingsPolicy(array $overrides = []): array
{
    return ['minimumLevel' => 'warning', 'eventCount' => 8, 'window' => '1w', 'dailyLimit' => 4, 'includeBacklog' => false, ...$overrides];
}

it('saves the global policy and queues the sync of the linked repositories', function () {
    $linked = Repository::factory()->create(['sentry_projects' => ['backend']]);
    Repository::factory()->create();

    $this->put(route('automations.built-in.sentry-policy.update'), repositorySettingsPolicy())->assertRedirect();

    expect(SentryPolicy::global()->values)->toBe(repositorySettingsPolicy());
    Queue::assertPushed(SyncSentryAlertsJob::class, 1);
    Queue::assertPushed(SyncSentryAlertsJob::class, fn (SyncSentryAlertsJob $job): bool => $job->repositoryId === $linked->id);
});

it('lets only an admin save the global policy', function () {
    $this->actingAs(User::factory()->create());

    $this->put(route('automations.built-in.sentry-policy.update'), repositorySettingsPolicy())->assertForbidden();

    expect(SentryPolicy::global()->values)->toBe(SentryPolicy::DEFAULTS);
});

it('validates the global policy', function () {
    $this->put(route('automations.built-in.sentry-policy.update'), ['minimumLevel' => 'info', 'eventCount' => 0, 'window' => '2d', 'dailyLimit' => 0, 'includeBacklog' => 'maybe'])
        ->assertSessionHasErrors(['minimumLevel', 'eventCount', 'window', 'dailyLimit', 'includeBacklog']);
    $this->put(route('automations.built-in.sentry-policy.update'), repositorySettingsPolicy(['minimumLevel' => null]))->assertSessionHasErrors('minimumLevel');
});

it('validates the override of a repository', function () {
    $repository = Repository::factory()->create();

    $this->patch(route('repos.update', $repository), ['sentry_policy' => ['minimumLevel' => 'debug', 'eventCount' => 0, 'window' => '5m', 'dailyLimit' => 0]])
        ->assertSessionHasErrors(['sentry_policy.minimumLevel', 'sentry_policy.eventCount', 'sentry_policy.window', 'sentry_policy.dailyLimit']);
});

it('queues the sync and the first backlog sweep when a project is linked', function () {
    $repository = Repository::factory()->create(['sentry_projects' => null]);

    $this->patch(route('repos.update', $repository), ['sentry_projects' => [' yak ', 'yak-ios', ''], 'sentry_policy' => ['eventCount' => 12, 'window' => null]])
        ->assertSessionHasNoErrors();

    expect($repository->fresh())->sentry_projects->toBe(['yak', 'yak-ios'])->sentry_policy->toBe(['eventCount' => 12]);
    Queue::assertPushed(SyncSentryAlertsJob::class, fn (SyncSentryAlertsJob $job): bool => $job->repositoryId === $repository->id);
    Queue::assertPushed(SweepSentryBacklogJob::class, fn (SweepSentryBacklogJob $job): bool => $job->repositoryId === $repository->id);
});

it('queues only the sync for a new policy and nothing when nothing changed', function () {
    $repository = Repository::factory()->create(['sentry_projects' => ['backend']]);

    foreach ([1, 2] as $save) {
        $this->patch(route('repos.update', $repository), ['sentry_projects' => ['backend'], 'sentry_policy' => ['dailyLimit' => 2]])->assertSessionHasNoErrors();
    }

    Queue::assertPushed(SyncSentryAlertsJob::class, 1);
    Queue::assertNotPushed(SweepSentryBacklogJob::class);
});

it('refuses a Sentry project that another repository links', function () {
    Repository::factory()->create(['name' => 'Geocodio/website', 'sentry_projects' => ['yak-docs']]);
    $repository = Repository::factory()->create(['sentry_projects' => null]);

    $this->patch(route('repos.update', $repository), ['sentry_projects' => ['yak-docs']])
        ->assertSessionHasErrors(['sentry_projects.0' => '"yak-docs" is already linked to Geocodio/website.']);

    expect($repository->fresh()->sentry_projects)->toBeNull();
});

it('runs the sync again from the try again button', function () {
    $repository = Repository::factory()->create(['sentry_projects' => ['backend']]);

    $this->post(route('repos.sentry-alerts.retry', $repository))->assertRedirect();

    Queue::assertPushed(SyncSentryAlertsJob::class, fn (SyncSentryAlertsJob $job): bool => $job->repositoryId === $repository->id);
});

it('shows the global policy and the alert counts on the automations row', function () {
    config()->set('yak.channels.sentry.app_slug', 'yak-app');
    SentryAlert::factory()->create(['status' => 'active']);
    SentryAlert::factory()->create(['status' => 'failed']);

    $this->get(route('automations.index'))->assertInertia(fn (Assert $page) => $page->where('builtIns', function ($rows): bool {
        $rows = collect($rows)->keyBy('id');
        expect($rows['sentry']['sentryPolicy'])->toBe(SentryPolicy::DEFAULTS)
            ->and($rows['sentry']['sentryAlertSummary'])->toMatchArray(['activeCount' => 1, 'failedCount' => 1])
            ->and($rows['ci-failure']['sentryPolicy'])->toBeNull();

        return true;
    }));
});
