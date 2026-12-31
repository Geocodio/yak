<?php

use App\Channels\Sentry\SentryAlertSync;
use App\Channels\Sentry\SentryPolicy;
use App\Enums\BuiltInAutomation;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\SentryAlert;
use App\Services\Automations\BuiltInAutomations;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/helpers.php';

beforeEach(fn () => configureSentryAlerts());

/** Runs the sync on the repository as it is saved now. */
function syncSentryAlerts(Repository $repository): void
{
    app(SentryAlertSync::class)->sync($repository->fresh());
}

/** @return array<string, mixed> an alert in Sentry that calls the integration `$target` */
function sentryWebhookAlert(string $id, string $target): array
{
    return ['id' => $id, 'name' => "Alert {$id}", 'actionFilters' => [['actions' => [['type' => 'webhook', 'config' => ['targetIdentifier' => $target]]]]]];
}

it('resolves the policy from the defaults, the global values and the repository overrides', function () {
    $repository = linkedRepository();

    expect(SentryPolicy::for($repository)->values)->toBe(SentryPolicy::DEFAULTS);

    SentryPolicy::saveGlobal(['minimumLevel' => 'fatal', 'eventCount' => 10, 'window' => '1w', 'dailyLimit' => 3, 'includeBacklog' => false]);
    $repository->update(['sentry_policy' => ['eventCount' => 2, 'includeBacklog' => true]]);
    $repository = $repository->fresh();

    expect(SentryPolicy::for($repository)->values)->toBe(['minimumLevel' => 'fatal', 'eventCount' => 2, 'window' => '1w', 'dailyLimit' => 3, 'includeBacklog' => true])
        ->and(SentryPolicy::overridesOf($repository))->toBe(['minimumLevel' => null, 'eventCount' => 2, 'window' => null, 'dailyLimit' => null, 'includeBacklog' => true])
        ->and(SentryPolicy::for($repository)->levels())->toBe(['fatal']);
});

it('creates one alert per linked project with the exact body for the policy', function () {
    fakeSentryWorkflows();
    $repository = linkedRepository(['sentry_policy' => ['minimumLevel' => 'warning', 'eventCount' => 7, 'window' => '1w']]);

    syncSentryAlerts($repository);

    $sent = sentrySent('POST', '/workflows/');
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->data())->toBe([
            'name' => 'Yak: fix new issues',
            'enabled' => true,
            'detectorIds' => [4046664],
            'config' => ['frequency' => 1440],
            'environment' => null,
            'triggers' => ['logicType' => 'any-short', 'conditions' => [
                ['type' => 'first_seen_event', 'comparison' => true, 'conditionResult' => true],
                ['type' => 'reappeared_event', 'comparison' => true, 'conditionResult' => true],
                ['type' => 'regression_event', 'comparison' => true, 'conditionResult' => true],
            ]],
            'actionFilters' => [['logicType' => 'all', 'conditions' => [
                ['type' => 'level', 'comparison' => ['level' => 30, 'match' => 'gte'], 'conditionResult' => true],
                ['type' => 'event_frequency_count', 'comparison' => ['value' => 7, 'interval' => '1w'], 'conditionResult' => true],
            ], 'actions' => [[
                'type' => 'webhook', 'integrationId' => null, 'data' => [],
                'config' => ['targetType' => null, 'targetDisplay' => null, 'targetIdentifier' => 'yak-app'], 'status' => 'active',
            ]]]],
        ]);

    $alert = SentryAlert::sole();
    expect($alert->status)->toBe('active')->and($alert->workflow_id)->toBe('777')->and($alert->project_slug)->toBe('backend');
});

it('updates the alert only when the policy changed, and removes it when the project is unlinked', function () {
    fakeSentryWorkflows();
    $repository = linkedRepository();

    syncSentryAlerts($repository);
    syncSentryAlerts($repository);
    expect(sentrySent('PUT', '/workflows/'))->toHaveCount(0)->and(sentrySent('POST', '/workflows/'))->toHaveCount(1);

    $repository->update(['sentry_policy' => ['eventCount' => 20]]);
    syncSentryAlerts($repository);

    $updates = sentrySent('PUT', '/workflows/777/');
    expect($updates)->toHaveCount(1)
        ->and($updates[0]->data()['actionFilters'][0]['conditions'][1]['comparison']['value'])->toBe(20)
        ->and(SentryAlert::sole()->synced_policy['eventCount'])->toBe(20);

    $repository->update(['sentry_projects' => null]);
    syncSentryAlerts($repository);

    expect(sentrySent('DELETE', '/workflows/777/'))->toHaveCount(1)->and(SentryAlert::count())->toBe(0);
});

it('deletes the alerts when they are no longer wanted', function (Closure $stop) {
    fakeSentryWorkflows();
    $repository = linkedRepository();
    syncSentryAlerts($repository);

    $stop($repository);

    expect(sentrySent('DELETE', '/workflows/777/'))->toHaveCount(1)->and(SentryAlert::count())->toBe(0);
})->with([
    'the job is off' => [function (Repository $repository) {
        app(BuiltInAutomations::class)->switch(BuiltInAutomation::SentryIssues, false);
        syncSentryAlerts($repository);
    }],
    'the repository is inactive' => [function (Repository $repository) {
        $repository->update(['is_active' => false]);
        syncSentryAlerts($repository);
    }],
    'the repository is deleted' => [fn (Repository $repository) => $repository->delete()],
]);

it('makes the alert again when someone deleted it in Sentry', function () {
    Http::fake([
        SENTRY_API . '/detectors/*' => Http::response([['id' => '4046664', 'type' => 'issue_stream']]),
        SENTRY_API . '/workflows/*/' => Http::response(['detail' => 'Not found'], 404),
        SENTRY_API . '/workflows/' => fn (Request $request) => $request->method() === 'POST' ? Http::response(['id' => '888'], 201) : Http::response([]),
    ]);
    $repository = linkedRepository();
    SentryAlert::factory()->create(['repository_id' => $repository->id, 'project_slug' => 'backend', 'workflow_id' => '777', 'synced_policy' => []]);

    syncSentryAlerts($repository);

    expect(SentryAlert::sole()->workflow_id)->toBe('888')->and(SentryAlert::sole()->status)->toBe('active');
});

it('keeps the text Sentry gives when it refuses, and deletes no hand-made alert', function () {
    Http::fake([SENTRY_API . '/detectors/*' => Http::response(['detail' => 'You do not have permission to perform this action.'], 403)]);
    $repository = linkedRepository();
    SentryAlert::factory()->create(['project_slug' => 'other', 'status' => 'active']);

    syncSentryAlerts($repository);

    $alert = SentryAlert::where('project_slug', 'backend')->sole();
    expect($alert->status)->toBe('failed')->and($alert->error)->toBe('You do not have permission to perform this action.')
        ->and(sentrySent('GET', '/workflows/'))->toHaveCount(0);
});

it('sets nothing up in Sentry without the app slug and says so', function () {
    configureSentryAlerts(null);
    Http::fake();

    syncSentryAlerts(linkedRepository());

    Http::assertNothingSent();
    expect(SentryAlert::sole()->status)->toBe('disabled')->and(SentryAlert::sole()->error)->toContain('YAK_SENTRY_APP_SLUG');
});

it('replaces a hand-made alert that calls Yak but not an alert that calls another service', function () {
    fakeSentryWorkflows([sentryWebhookAlert('55', 'yak-app'), sentryWebhookAlert('56', 'incident-io'), sentryWebhookAlert('777', 'yak-app')]);

    syncSentryAlerts(linkedRepository());

    expect(sentrySent('DELETE', '/workflows/55/'))->toHaveCount(1)
        ->and(sentrySent('DELETE', '/workflows/'))->toHaveCount(1)
        ->and(Observation::where('kind', 'sentry.alert_replaced')->sole()->subject)->toBe('55');
});

it('leaves hand-made alerts alone when Yak has no alert of its own to put in their place', function () {
    fakeSentryWorkflows([sentryWebhookAlert('55', 'yak-app')]);
    app(BuiltInAutomations::class)->switch(BuiltInAutomation::SentryIssues, false);

    syncSentryAlerts(linkedRepository());

    expect(sentrySent('DELETE', '/workflows/'))->toHaveCount(0);
});

it('keeps one alert for a project that moves to another repository, whichever repository syncs first', function (bool $oldRepositoryFirst) {
    fakeSentryWorkflows();
    $old = linkedRepository();
    syncSentryAlerts($old);
    $new = Repository::factory()->create();

    $old->update(['sentry_projects' => null]);
    $new->update(['sentry_projects' => ['backend']]);

    foreach ($oldRepositoryFirst ? [$old, $new] : [$new, $old] as $repository) {
        syncSentryAlerts($repository);
    }

    $alert = SentryAlert::sole();
    expect($alert->repository_id)->toBe($new->id)->and($alert->status)->toBe('active')
        // Re-pointed or replaced, never two alive.
        ->and(count(sentrySent('POST', '/workflows/')) - count(sentrySent('DELETE', '/workflows/')))->toBe(1);
})->with([true, false]);

it('lets a save queue another sync while one is running, and waits for the shared lock instead of counting tries', function () {
    $job = new SyncSentryAlertsJob(1);

    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job->tries)->toBe(0)
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addMinutes(5)->getTimestamp());
});
