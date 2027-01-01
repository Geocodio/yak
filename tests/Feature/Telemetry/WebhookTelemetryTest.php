<?php

use App\Http\Concerns\RecordsWebhookTelemetry;
use App\Models\TelemetryEvent;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Http;

/** The one `webhook.received` event of the delivery. */
function webhookReceived(): TelemetryEvent
{
    return TelemetryEvent::where('name', 'webhook.received')->sole();
}

it('records an unhandled GitHub event as skipped, with its reason', function () {
    config(['yak.channels.github' => array_merge((array) config('yak.channels.github'), ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'installation_id' => 99])]);
    (new ChannelServiceProvider(app()))->boot();
    $body = (string) json_encode(['action' => 'labeled', 'repository' => ['full_name' => 'acme/widgets']]);

    $this->call('POST', '/webhooks/github', content: $body, server: [
        'HTTP_X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $body, 'secret'),
        'HTTP_X-GitHub-Event' => 'star',
        'CONTENT_TYPE' => 'application/json',
    ])->assertOk();

    $event = webhookReceived();
    expect($event->source)->toBe('github')
        ->and($event->properties)->toMatchArray(['channel' => 'github', 'event' => 'star.labeled', 'outcome' => 'skipped', 'repo' => 'acme/widgets'])
        ->and($event->properties['reason'])->toContain('unhandled event')
        ->and($event->duration_ms)->toBeInt();
});

it('records a filtered Sentry alert as rejected, with the reason of the filter', function () {
    config(['yak.channels.sentry' => ['driver' => 'sentry', 'auth_token' => 't', 'webhook_secret' => 'sentry-secret', 'org_slug' => 'org', 'region_url' => 'https://us.sentry.io']]);
    (new ChannelServiceProvider(app()))->boot();
    $body = (string) json_encode(['action' => 'triggered', 'data' => ['event' => ['issue_id' => '1', 'title' => 'RedisException: Connection lost', 'culprit' => 'app.js', 'tags' => [], 'url' => 'https://sentry.io/api/0/projects/org/proj/events/abc/']]]);

    $this->call('POST', '/webhooks/sentry', content: $body, server: ['HTTP_Sentry-Hook-Signature' => hash_hmac('sha256', $body, 'sentry-secret'), 'CONTENT_TYPE' => 'application/json'])->assertOk();

    $event = webhookReceived();
    expect($event->properties)->toMatchArray(['channel' => 'sentry', 'event' => 'issue_alert.triggered', 'outcome' => 'rejected', 'project' => 'proj'])
        ->and($event->properties['reason'])->toBeString()->not->toBe('');
});

it('records a Slack help question as accepted, and the help card as used', function () {
    config(['yak.channels.slack' => ['driver' => 'slack', 'bot_token' => 'xoxb', 'signing_secret' => 'slack-secret']]);
    (new ChannelServiceProvider(app()))->boot();
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    $body = (string) json_encode(['type' => 'event_callback', 'event_id' => 'Ev1', 'event' => ['type' => 'app_mention', 'text' => '<@U_BOT> help', 'channel' => 'C1', 'ts' => '1.1', 'user' => 'U1']]);
    $timestamp = (string) now()->getTimestamp();

    $this->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $timestamp,
        'HTTP_X-Slack-Signature' => 'v0=' . hash_hmac('sha256', "v0:{$timestamp}:{$body}", 'slack-secret'),
        'CONTENT_TYPE' => 'application/json',
    ])->assertOk();

    expect(webhookReceived()->properties)->toMatchArray(['channel' => 'slack', 'event' => 'app_mention', 'outcome' => 'accepted', 'reason' => 'help_card'])
        ->and(TelemetryEvent::where('name', 'feature.used')->sole()->properties)->toBe(['feature' => 'help_card']);
});

it('records a stale Linear delivery as skipped', function () {
    config(['yak.channels.linear' => ['driver' => 'linear', 'webhook_secret' => 'linear-secret']]);
    (new ChannelServiceProvider(app()))->boot();
    $body = (string) json_encode(['type' => 'AgentSessionEvent', 'action' => 'created', 'webhookTimestamp' => 1]);

    $this->call('POST', '/webhooks/linear', content: $body, server: [
        'HTTP_Linear-Signature' => hash_hmac('sha256', $body, 'linear-secret'),
        'HTTP_Linear-Event' => 'AgentSessionEvent',
        'CONTENT_TYPE' => 'application/json',
    ])->assertOk();

    expect(webhookReceived()->properties)->toMatchArray(['channel' => 'linear', 'event' => 'AgentSessionEvent.created', 'outcome' => 'skipped', 'reason' => 'stale webhook']);
});

it('reads the outcome of a delivery from the answer', function () {
    $recorder = new class
    {
        use RecordsWebhookTelemetry;
    };
    $answers = [
        [['ok' => true], 409, 'duplicate', 'duplicate'],
        [['filtered' => 'noise'], 200, 'rejected', 'noise'],
        [['skipped' => 'not ours'], 200, 'skipped', 'not ours'],
        [['handled' => 'reply'], 200, 'accepted', 'reply'],
        [['task_id' => 5], 201, 'accepted', null],
        [['dispatched' => true], 200, 'accepted', null],
        [['updated' => true], 200, 'accepted', null],
        [['error' => 'bad payload'], 422, 'error', 'bad payload'],
        [[], 400, 'error', '400'],
        [['ok' => true], 200, 'ignored', null],
    ];

    foreach ($answers as [$payload, $status]) {
        $response = response()->json($payload, $status);
        expect($recorder->recordWebhook('github', 'push', fn () => $response, ['repo' => 'acme/widgets']))->toBe($response);
    }
    $recorder->recordWebhook('github', 'push', fn () => response()->json(['queued' => true]));
    expect(fn () => $recorder->recordWebhook('github', 'push', fn () => throw new LogicException('broke')))->toThrow(LogicException::class, 'broke');

    $events = TelemetryEvent::orderBy('id')->get();
    expect($events->map(fn (TelemetryEvent $event): array => [$event->properties['outcome'], $event->properties['reason'] ?? null])->all())
        ->toBe([...array_map(fn (array $answer): array => [$answer[2], $answer[3]], $answers), ['error', 'LogicException']])
        ->and($events[0]->properties)->toMatchArray(['channel' => 'github', 'event' => 'push', 'status' => 409, 'repo' => 'acme/widgets'])
        ->and($events[0]->source)->toBe('github');
});
