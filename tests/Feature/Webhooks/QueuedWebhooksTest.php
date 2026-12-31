<?php

use App\Jobs\DismissYakApprovalJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Jobs\WithdrawApprovalsOnPushJob;
use App\Models\PrReview;
use App\Models\Repository;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Bus::fake();
});

function postSlackEvent(string $eventId): TestResponse
{
    $body = slackThreadReplyPayload('hello there', 'C1', '111.222', ['event_id' => $eventId]);
    $headers = signSlackPayload($body, 'slack-secret');

    return test()->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => $headers['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => $headers['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ]);
}

it('answers Slack events and button clicks at once, and queues each event only once', function (): void {
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => 'slack-secret']);
    (new ChannelServiceProvider(app()))->boot();

    postSlackEvent('Ev1')->assertOk()->assertJson(['queued' => true]);
    postSlackEvent('Ev1')->assertOk()->assertJson(['skipped' => 'duplicate']);
    postSlackEvent('Ev2')->assertOk()->assertJson(['queued' => true]);

    Bus::assertDispatchedTimes(ProcessWebhookJob::class, 2);
    Bus::assertDispatched(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'processEvent' && $job->lockKey === 'slack-thread:C1:111.222');

    $body = 'payload=' . urlencode((string) json_encode(['type' => 'block_actions', 'user' => ['id' => 'U1'], 'response_url' => 'https://hooks.slack.test/r', 'actions' => [['action_id' => 'yak_clarify_0', 'value' => '1|acme/web']]]));
    $this->call('POST', '/webhooks/slack/interactive', content: $body, server: signSlackInteractivePayload($body, 'slack-secret'))
        ->assertOk()->assertExactJson(['ok' => true]);

    Bus::assertDispatched(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'processPayload');
});

it('answers a Linear session event at once and queues the reply', function () {
    $secret = enableLinearChannel();
    linearConnection();

    postLinearWebhook(agentSessionCreatedPayload(), $secret)->assertOk()->assertJson(['queued' => true]);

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

    Bus::assertDispatched(WithdrawApprovalsOnPushJob::class, fn (WithdrawApprovalsOnPushJob $job): bool => $job->repositoryId === $repository->id);
    Bus::assertNotDispatched(ProcessWebhookJob::class, fn (ProcessWebhookJob $job): bool => $job->method === 'withdrawApprovals');
});

it('retries a withdrawal without a deadline, and dismisses every open Yak approval when it runs out of attempts', function () {
    $url = 'https://github.com/acme/web/pull/7';
    $approval = PrReview::factory()->create(['pr_url' => $url, 'dismissed_at' => null, 'risk_assessment' => ['event' => 'APPROVE']]);
    $comment = PrReview::factory()->create(['pr_url' => $url, 'dismissed_at' => null, 'risk_assessment' => ['event' => 'COMMENT']]);

    (new WithdrawApprovalsOnPushJob(1, ['html_url' => $url, 'number' => 7]))->failed(new RuntimeException('GitHub is down'));

    Bus::assertDispatched(DismissYakApprovalJob::class, fn (DismissYakApprovalJob $job): bool => $job->prReviewId === $approval->id);
    Bus::assertNotDispatched(DismissYakApprovalJob::class, fn (DismissYakApprovalJob $job): bool => $job->prReviewId === $comment->id);

    $job = new WithdrawApprovalsOnPushJob(1, []);
    expect($job->tries)->toBeGreaterThan(1)->and($job->backoff())->not->toBeEmpty()->and(method_exists($job, 'retryUntil'))->toBeFalse();
});

it('reports a webhook delivery that ends without running and has no deadline', function () {
    $job = new ProcessWebhookJob('handler', 'method', lockKey: 'k', telemetry: ['channel' => 'github', 'event' => 'check_suite.completed']);

    expect($job->tries)->toBe(0)->and(method_exists($job, 'retryUntil'))->toBeFalse();

    Log::spy();
    $job->failed(new RuntimeException('lost'));

    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'A webhook delivery was not processed' && $context['event'] === 'check_suite.completed')->once();
});
