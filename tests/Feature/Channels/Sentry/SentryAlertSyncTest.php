<?php

use App\Channels\Sentry\SentryAlertSync;
use App\Channels\Sentry\SentryPolicy;
use App\Enums\BuiltInAutomation;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\SentryAlert;
use App\Services\Automations\BuiltInAutomations;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/helpers.php';

beforeEach(fn () => configureSentryAlerts());

it('resolves the policy from the defaults, the global values and the repository overrides', function () {
    $repository = linkedRepository();

    expect(SentryPolicy::for($repository)->values)->toBe(SentryPolicy::DEFAULTS);

    SentryPolicy::saveGlobal(['minimumLevel' => 'fatal', 'eventCount' => 10, 'window' => '1w', 'dailyLimit' => 3, 'includeBacklog' => false]);
    $repository->update(['sentry_policy' => ['eventCount' => 2, 'includeBacklog' => true]]);

    expect(SentryPolicy::for($repository->fresh())->values)->toBe(['minimumLevel' => 'fatal', 'eventCount' => 2, 'window' => '1w', 'dailyLimit' => 3, 'includeBacklog' => true])
        ->and(SentryPolicy::overridesOf($repository->fresh()))->toBe(['minimumLevel' => null, 'eventCount' => 2, 'window' => null, 'dailyLimit' => null, 'includeBacklog' => true])
        ->and(SentryPolicy::for($repository->fresh())->levels())->toBe(['fatal']);
});

it('creates one alert per linked project with the exact body for the policy', function () {
    fakeSentryWorkflows();
    $repository = linkedRepository(['sentry_policy' => ['minimumLevel' => 'warning', 'eventCount' => 7, 'window' => '1w']]);

    app(SentryAlertSync::class)->sync($repository);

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

it('updates the alert when the policy changes and leaves it alone when nothing changed', function () {
    fakeSentryWorkflows();
    $repository = linkedRepository();
    $sync = app(SentryAlertSync::class);

    $sync->sync($repository);
    $sync->sync($repository);
    expect(sentrySent('PUT', '/workflows/'))->toHaveCount(0)->and(sentrySent('POST', '/workflows/'))->toHaveCount(1);

    $repository->update(['sentry_policy' => ['eventCount' => 20]]);
    $sync->sync($repository->fresh());

    $updates = sentrySent('PUT', '/workflows/777/');
    expect($updates)->toHaveCount(1)
        ->and($updates[0]->data()['actionFilters'][0]['conditions'][1]['comparison']['value'])->toBe(20)
        ->and(SentryAlert::sole()->synced_policy['eventCount'])->toBe(20);
});

it('deletes the alert of a project that is no longer linked', function () {
    fakeSentryWorkflows();
    $repository = linkedRepository();
    app(SentryAlertSync::class)->sync($repository);

    $repository->update(['sentry_projects' => null]);
    app(SentryAlertSync::class)->sync($repository->fresh());

    expect(sentrySent('DELETE', '/workflows/777/'))->toHaveCount(1)->and(SentryAlert::count())->toBe(0);
});

it('deletes every alert of a repository while the job is off', function () {
    fakeSentryWorkflows();
    $repository = linkedRepository();
    app(SentryAlertSync::class)->sync($repository);

    app(BuiltInAutomations::class)->switch(BuiltInAutomation::SentryIssues, false);
    app(SentryAlertSync::class)->sync($repository->fresh());

    expect(sentrySent('DELETE', '/workflows/777/'))->toHaveCount(1)->and(SentryAlert::count())->toBe(0);
});

it('keeps the text Sentry gives when it refuses', function () {
    Http::fake([SENTRY_API . '/detectors/*' => Http::response(['detail' => 'You do not have permission to perform this action.'], 403)]);
    $repository = linkedRepository();

    app(SentryAlertSync::class)->sync($repository);

    $alert = SentryAlert::sole();
    expect($alert->status)->toBe('failed')->and($alert->error)->toBe('You do not have permission to perform this action.');
});

it('sets nothing up in Sentry without the app slug and says so', function () {
    configureSentryAlerts(null);
    Http::fake();
    $repository = linkedRepository();

    app(SentryAlertSync::class)->sync($repository);

    Http::assertNothingSent();
    expect(SentryAlert::sole()->status)->toBe('disabled')->and(SentryAlert::sole()->error)->toContain('YAK_SENTRY_APP_SLUG');
});

it('replaces a hand-made alert that calls Yak but not an alert that calls another service', function () {
    $webhook = fn (string $id, string $name, string $target) => ['id' => $id, 'name' => $name, 'actionFilters' => [['actions' => [['type' => 'webhook', 'config' => ['targetIdentifier' => $target]]]]]];
    fakeSentryWorkflows([$webhook('55', 'Send to Yak', 'yak-app'), $webhook('56', 'Page the team', 'incident-io'), $webhook('777', 'Yak: fix new issues', 'yak-app')]);
    $repository = linkedRepository();

    app(SentryAlertSync::class)->sync($repository);

    expect(sentrySent('DELETE', '/workflows/55/'))->toHaveCount(1)
        ->and(sentrySent('DELETE', '/workflows/56/'))->toHaveCount(0)
        ->and(sentrySent('DELETE', '/workflows/777/'))->toHaveCount(0)
        ->and(Observation::where('kind', 'sentry.alert_replaced')->sole()->subject)->toBe('55');
});

it('leaves hand-made alerts alone when Yak has no alert of its own to put in their place', function () {
    fakeSentryWorkflows([['id' => '55', 'name' => 'Send to Yak', 'actionFilters' => [['actions' => [['type' => 'webhook', 'config' => ['targetIdentifier' => 'yak-app']]]]]]]);
    app(BuiltInAutomations::class)->switch(BuiltInAutomation::SentryIssues, false);

    app(SentryAlertSync::class)->sync(linkedRepository());

    expect(sentrySent('DELETE', '/workflows/'))->toHaveCount(0);
});

it('deletes the alerts in Sentry when a repository is deleted', function () {
    fakeSentryWorkflows();
    $repository = linkedRepository();
    app(SentryAlertSync::class)->sync($repository);

    $repository->delete();

    expect(sentrySent('DELETE', '/workflows/777/'))->toHaveCount(1)->and(SentryAlert::count())->toBe(0);
});

it('keeps one alert for a project that moves to another repository, whichever repository syncs first', function (bool $oldRepositoryFirst) {
    fakeSentryWorkflows();
    $old = linkedRepository();
    app(SentryAlertSync::class)->sync($old);
    $new = Repository::factory()->create();

    $old->update(['sentry_projects' => null]);
    $new->update(['sentry_projects' => ['backend']]);

    foreach ($oldRepositoryFirst ? [$old, $new] : [$new, $old] as $repository) {
        app(SentryAlertSync::class)->sync($repository->fresh());
    }

    $alert = SentryAlert::sole();
    expect($alert->repository_id)->toBe($new->id)->and($alert->status)->toBe('active')
        // Either the alert was re-pointed (one create in all) or replaced (one delete, one more create); never two alive.
        ->and(count(sentrySent('POST', '/workflows/')) - count(sentrySent('DELETE', '/workflows/')))->toBe(1);
})->with([true, false]);

it('lets a save queue another sync while one is running, and waits instead of failing on the shared lock', function () {
    $job = new SyncSentryAlertsJob(1);

    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job->tries)->toBe(0)
        ->and($job->retryUntil()->getTimestamp())->toBeGreaterThan(now()->addMinutes(5)->getTimestamp());

    $lock = Cache::lock('laravel-queue-overlap:' . SyncSentryAlertsJob::class . ':sentry-alerts', 60);
    expect($lock->get())->toBeTrue();

    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('release')->once()->with(15);
    $queueJob->shouldReceive('hasFailed')->andReturn(false);
    $queueJob->shouldNotReceive('fail');
    $job->setJob($queueJob);

    $ran = false;
    $job->middleware()[0]->handle($job, function () use (&$ran) {
        $ran = true;
    });

    expect($ran)->toBeFalse();
    $lock->release();
});
