<?php

use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Http::preventStrayRequests();
    Bus::fake();
});

function slackEventRequest(string $eventId = 'Ev1'): TestResponse
{
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => 'slack-secret']);
    (new ChannelServiceProvider(app()))->boot();
    $body = slackThreadReplyPayload('hello there', 'C1', '111.222', ['event_id' => $eventId]);
    $headers = signSlackPayload($body, 'slack-secret');

    return test()->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ]);
}

it('answers a Slack event at once and queues the sender lookup and the reply', function () {
    slackEventRequest()->assertOk()->assertJson(['queued' => true]);

    Http::assertNothingSent();
    Bus::assertDispatchedTimes(ProcessWebhookJob::class, 1);
    Bus::assertDispatched(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'processEvent' && $job->lockKey === 'slack-thread:C1:111.222');
});

it('queues a redelivered Slack event only once', function () {
    slackEventRequest('Ev9')->assertOk();
    slackEventRequest('Ev9')->assertOk()->assertJson(['skipped' => 'duplicate']);

    Bus::assertDispatchedTimes(ProcessWebhookJob::class, 1);
});

it('answers a Slack button click at once and queues the sender check and the follow-up post', function () {
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => 'slack-secret']);
    (new ChannelServiceProvider(app()))->boot();
    $body = 'payload=' . urlencode((string) json_encode(['type' => 'block_actions', 'user' => ['id' => 'U1'], 'response_url' => 'https://hooks.slack.test/r', 'actions' => [['action_id' => 'yak_clarify_0', 'value' => '1|acme/web']]]));

    test()->call('POST', '/webhooks/slack/interactive', content: $body, server: signSlackInteractivePayload($body, 'slack-secret'))
        ->assertOk()->assertExactJson(['ok' => true]);

    Http::assertNothingSent();
    Bus::assertDispatched(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'processPayload');
});

it('answers a Linear session event at once and queues the reply', function () {
    $secret = enableLinearChannel();
    linearConnection();

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertOk()->assertJson(['queued' => true]);

    Http::assertNothingSent();
    Bus::assertDispatched(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'processEvent');
});

it('answers a GitHub comment at once and queues the author check, the reaction and the reply', function () {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'gh-secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 99]);
    (new ChannelServiceProvider(app()))->boot();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    $payload = [
        'action' => 'created',
        'repository' => ['full_name' => 'acme/web'],
        'issue' => ['number' => 7, 'pull_request' => ['html_url' => 'https://github.com/acme/web/pull/7']],
        'comment' => ['id' => 5, 'body' => '/yak fix it', 'user' => ['login' => 'sam', 'id' => 99]],
    ];

    test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'issue_comment',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'gh-secret'),
    ])->assertOk()->assertJson(['queued' => true]);

    Http::assertNothingSent();
    Bus::assertDispatched(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'runFeedback'
        && $job->lockKey === 'github-pr:acme/web:7'
        && $job->telemetry['event'] === 'issue_comment.created');
});
