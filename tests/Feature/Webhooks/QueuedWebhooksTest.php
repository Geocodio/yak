<?php

use App\Jobs\DismissYakApprovalJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Jobs\WithdrawApprovalsOnPushJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

it('queues the withdrawal of an approval on a push without a shared lock', function () {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'gh-secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 99]);
    (new ChannelServiceProvider(app()))->boot();
    $repository = Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    $payload = ['action' => 'synchronize', 'repository' => ['id' => 1, 'full_name' => 'acme/web'], 'pull_request' => ['number' => 7, 'html_url' => 'https://github.com/acme/web/pull/7', 'head' => ['sha' => 'abc']]];

    test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'gh-secret'),
    ])->assertOk();

    Http::assertNothingSent();
    Bus::assertDispatched(WithdrawApprovalsOnPushJob::class, fn (WithdrawApprovalsOnPushJob $job): bool => $job->repositoryId === $repository->id);
    Bus::assertNotDispatched(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'withdrawApprovals');
});

it('dismisses every open Yak approval of the pull request when the withdrawal runs out of attempts', function () {
    $url = 'https://github.com/acme/web/pull/7';
    $approval = PrReview::factory()->create(['pr_url' => $url, 'dismissed_at' => null, 'risk_assessment' => ['event' => 'APPROVE']]);
    $comment = PrReview::factory()->create(['pr_url' => $url, 'dismissed_at' => null, 'risk_assessment' => ['event' => 'COMMENT']]);

    (new WithdrawApprovalsOnPushJob(1, ['html_url' => $url, 'number' => 7]))->failed(new RuntimeException('GitHub is down'));

    Bus::assertDispatched(DismissYakApprovalJob::class, fn (DismissYakApprovalJob $job): bool => $job->prReviewId === $approval->id);
    Bus::assertNotDispatched(DismissYakApprovalJob::class, fn (DismissYakApprovalJob $job): bool => $job->prReviewId === $comment->id);
});

it('retries a failing withdrawal with backoff and never stops at a deadline', function () {
    $job = new WithdrawApprovalsOnPushJob(1, []);

    expect($job->tries)->toBeGreaterThan(1)->and($job->backoff())->not->toBeEmpty()->and(method_exists($job, 'retryUntil'))->toBeFalse();
});

it('reports a webhook delivery that ends without running and has no deadline', function () {
    $job = new ProcessWebhookJob('handler', 'method', lockKey: 'k', telemetry: ['channel' => 'github', 'event' => 'check_suite.completed']);

    expect($job->tries)->toBe(0)->and(method_exists($job, 'retryUntil'))->toBeFalse();

    Log::spy();
    $job->failed(new RuntimeException('lost'));

    Log::shouldHaveReceived('error')->atLeast()->once();
});
