<?php

use App\Channels\Sentry\SentryIssueIntake;
use App\Enums\BuiltInAutomation;
use App\Enums\TaskStatus;
use App\Enums\ThreadSource;
use App\Jobs\RunYakJob;
use App\Models\ClaudeAccount;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\Automations\BuiltInAutomations;
use App\Support\ObservationKind;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

const SENTRY_ISSUE_PAGE = 'https://sentry.io/organizations/test-org/issues/99001/';

beforeEach(function () {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    config()->set('yak.channels.sentry', [
        'driver' => 'sentry',
        'auth_token' => 'token',
        'webhook_secret' => 'webhook-secret',
        'org_slug' => 'test-org',
        'region_url' => 'https://us.sentry.io',
    ]);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake();
});

/**
 * A Sentry issue alert (`event_alert`) as Sentry documents it: the project is a numeric ID and its slug only
 * appears in the event's API URL.
 *
 * @param  array<string, mixed>  $event
 */
function sentryAlertPayload(array $event = [], string $project = 'my-sentry-project', string $action = 'triggered'): string
{
    return (string) json_encode([
        'action' => $action,
        'data' => [
            'event' => [
                'event_id' => 'e4874d664c3540c1a32eab185f12c5ab',
                'issue_id' => '99001',
                'project' => 1,
                'title' => 'TypeError: Cannot read property of undefined',
                'culprit' => 'app/utils/auth.js',
                'tags' => [['key' => 'environment', 'value' => 'production']],
                'exception' => ['values' => [['type' => 'TypeError', 'stacktrace' => ['frames' => [
                    ['filename' => 'app/utils/auth.js', 'function' => 'validateToken', 'lineno' => 42],
                    ['filename' => 'app/middleware/auth.js', 'function' => 'checkAuth', 'lineno' => 15],
                ]]]]],
                'url' => "https://sentry.io/api/0/projects/test-org/{$project}/events/e4874d664c3540c1a32eab185f12c5ab/",
                'web_url' => SENTRY_ISSUE_PAGE . 'events/e4874d664c3540c1a32eab185f12c5ab/',
                ...$event,
            ],
        ],
    ]);
}

function deliverSentryWebhook(string $body, ?string $signature = null): TestResponse
{
    return test()->call('POST', '/webhooks/sentry', content: $body, server: [
        'HTTP_Sentry-Hook-Signature' => $signature ?? hash_hmac('sha256', $body, 'webhook-secret'),
        'CONTENT_TYPE' => 'application/json',
    ]);
}

/** @param array<string, mixed> $attributes */
function sentryAppRepository(array $attributes = []): Repository
{
    return Repository::factory()->withSentry()->create(['slug' => 'my-app', 'sentry_projects' => ['my-sentry-project'], ...$attributes]);
}

it('refuses a delivery that is not signed with the webhook secret', function (Closure $signature) {
    sentryAppRepository();
    $body = sentryAlertPayload();

    deliverSentryWebhook($body, $signature($body))->assertForbidden();

    expect(YakTask::count())->toBe(0)->and(Observation::count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'no signature' => [fn (string $body) => ''],
    'garbage' => [fn (string $body) => 'invalid_signature'],
    'another secret' => [fn (string $body) => hash_hmac('sha256', $body, 'other-secret')],
    'signature of another body' => [fn (string $body) => hash_hmac('sha256', sentryAlertPayload(['issue_id' => '1']), 'webhook-secret')],
]);

it('opens a task for a triggered alert of a linked project', function () {
    $owner = User::factory()->create(['name' => 'Repo Owner']);
    sentryAppRepository(['sentry_projects' => ['other-project', 'my-sentry-project'], 'default_responsible_user_id' => $owner->id]);

    deliverSentryWebhook(sentryAlertPayload())->assertCreated();

    $task = YakTask::sole();
    expect($task->source)->toBe('sentry')
        ->and($task->external_id)->toBe('99001')
        ->and($task->external_url)->toBe(SENTRY_ISSUE_PAGE)
        ->and($task->repo)->toBe('my-app')
        ->and($task->status)->toBe(TaskStatus::Pending)
        ->and($task->thread->source)->toBe(ThreadSource::Sentry)
        ->and($task->description)->toContain('TypeError: Cannot read property of undefined', 'app/utils/auth.js', SENTRY_ISSUE_PAGE, 'app/utils/auth.js:42 in validateToken', 'app/middleware/auth.js:15 in checkAuth')
        ->and($task->author_name)->toBeNull()
        ->and($task->started_by_user_id)->toBeNull()
        ->and($task->responsible_name)->toBe('Repo Owner')
        ->and($task->responsible_user_id)->toBe($owner->id);

    $context = json_decode($task->context, true);
    expect($context['error'])->toBe('TypeError: Cannot read property of undefined')
        ->and($context['culprit'])->toBe('app/utils/auth.js')
        ->and($context['stacktrace'])->toContain('app/utils/auth.js:42 in validateToken');

    $observation = Observation::sole();
    expect($observation->source)->toBe('sentry')
        ->and($observation->kind)->toBe('sentry.task_created')
        ->and($observation->outcome)->toBe(Observation::OUTCOME_ACTED)
        ->and($observation->repo)->toBe('my-app')
        ->and($observation->subject)->toBe('99001')
        ->and($observation->yak_task_id)->toBe($task->id);

    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job) => $job->task->id === $task->id);
});

// The daily limit is used up by the first delivery, so the repeat must be seen as a repeat before the limit.
it('answers a repeated delivery with 409 and keeps the one task', function () {
    sentryAppRepository(['sentry_policy' => ['dailyLimit' => 1]]);
    $body = sentryAlertPayload();

    deliverSentryWebhook($body)->assertCreated();
    deliverSentryWebhook($body)->assertStatus(409);

    $duplicate = Observation::where('kind', 'sentry.duplicate')->sole();
    expect(YakTask::count())->toBe(1)
        ->and($duplicate->yak_task_id)->toBe(YakTask::sole()->id);
    Queue::assertPushed(RunYakJob::class, 1);
});

it('counts neither another repository nor another source as a repeat or against the daily limit', function () {
    sentryAppRepository(['sentry_policy' => ['dailyLimit' => 1]]);
    YakTask::factory()->create(['source' => 'sentry', 'external_id' => '99001', 'repo' => 'elsewhere']);
    YakTask::factory()->create(['source' => 'slack', 'external_id' => 'manual', 'repo' => 'my-app']);

    deliverSentryWebhook(sentryAlertPayload())->assertCreated();
});

// Two deliveries at once must not both pass the check for an earlier task and the daily limit.
it('admits one issue of a repository at a time', function () {
    $repository = sentryAppRepository();
    Cache::lock("sentry-intake:{$repository->id}", 60)->get();

    $body = sentryAlertPayload();
    $this->withoutExceptionHandling();

    expect(fn () => deliverSentryWebhook($body))->toThrow(LockTimeoutException::class)
        ->and(app(SentryIssueIntake::class)->startedToday($repository))->toBe(0);
});

it('answers 200 and records why it dropped an alert', function (array $event, string $kind, string $reason) {
    sentryAppRepository();

    deliverSentryWebhook(sentryAlertPayload($event))->assertOk()->assertWebhookJson(['filtered' => $reason]);

    $observation = Observation::sole();
    expect($observation->kind)->toBe($kind)
        ->and($observation->outcome)->toBe(Observation::OUTCOME_DECLINED)
        ->and($observation->repo)->toBe('my-app')
        ->and($observation->subject)->toBe('99001')
        ->and($observation->reference_url)->toBe(SENTRY_ISSUE_PAGE)
        ->and(YakTask::count())->toBe(0);
    Queue::assertNotPushed(RunYakJob::class);
})->with([
    'csp violation' => [['culprit' => 'font-src'], 'sentry.csp_violation', 'csp_violation'],
    'blocked resource' => [['title' => 'Blocked inline script execution'], 'sentry.csp_violation', 'csp_violation'],
    'transient error' => [['title' => 'RedisException: went away'], 'sentry.transient_error', 'transient_error'],
]);

it('opens no task for a project without an active repository', function (bool $isLinkedToInactive) {
    if ($isLinkedToInactive) {
        sentryAppRepository(['is_active' => false]);
    }

    deliverSentryWebhook(sentryAlertPayload())->assertOk()->assertWebhookJson(['filtered' => 'unknown_project']);

    $observation = Observation::sole();
    expect($observation->kind)->toBe('sentry.unknown_project')
        ->and($observation->repo)->toBeNull()
        ->and($observation->summary)->toContain('"my-sentry-project"')
        ->and(YakTask::count())->toBe(0);
    Queue::assertNotPushed(RunYakJob::class);
})->with(['not linked' => false, 'inactive repository' => true]);

it('acts on triggered alerts only', function () {
    sentryAppRepository();

    deliverSentryWebhook(sentryAlertPayload(action: 'resolved'))->assertOk();

    expect(YakTask::count())->toBe(0);
    Queue::assertNotPushed(RunYakJob::class);
});

it('drops an event that lacks the configured tag', function (mixed $tags) {
    config(['yak.channels.sentry.required_tag' => 'yak-eligible']);
    sentryAppRepository();

    deliverSentryWebhook(sentryAlertPayload(['tags' => $tags]))->assertOk()->assertWebhookJson(['filtered' => 'missing_tag:yak-eligible']);

    expect(Observation::sole()->kind)->toBe('sentry.missing_tag')->and(YakTask::count())->toBe(0);
    Queue::assertNotPushed(RunYakJob::class);
})->with([
    'other tags' => [[['key' => 'environment', 'value' => 'yak-eligible']]],
    'malformed tags' => ['yak-eligible'],
    'bare strings' => [['yak-eligible']],
]);

it('takes an event with the configured tag in either shape Sentry sends', function (array $tag) {
    config(['yak.channels.sentry.required_tag' => 'yak-eligible']);
    sentryAppRepository();

    deliverSentryWebhook(sentryAlertPayload(['tags' => [['environment', 'production'], $tag]]))->assertCreated();
})->with([
    'pair' => [['yak-eligible', 'yes']],
    'object' => [['key' => 'yak-eligible', 'value' => 'yes']],
]);

it('answers an alert but opens no task while the job is turned off', function () {
    sentryAppRepository();
    app(BuiltInAutomations::class)->switch(BuiltInAutomation::SentryIssues, false);

    deliverSentryWebhook(sentryAlertPayload())->assertOk()->assertWebhookJson(['skipped' => 'turned off']);

    expect(YakTask::count())->toBe(0)
        ->and(ObservationKind::of(Observation::where('kind', 'sentry.turned_off')->where('subject', '99001')->sole())->label)->toBe('Turned off');
    Queue::assertNothingPushed();
});

it('leaves an alert over the daily limit for the next day', function () {
    sentryAppRepository(['sentry_policy' => ['dailyLimit' => 1]]);
    YakTask::factory()->create(['source' => 'sentry', 'repo' => 'my-app', 'external_id' => 'earlier']);
    $body = sentryAlertPayload();

    deliverSentryWebhook($body)->assertOk()->assertJson(['skipped' => 'daily limit']);

    expect(YakTask::count())->toBe(1)
        ->and(Observation::where('kind', 'sentry.over_daily_limit')->where('subject', '99001')->sole()->summary)->toContain('next day');

    $this->travel(1)->days();
    deliverSentryWebhook($body)->assertCreated();
});
