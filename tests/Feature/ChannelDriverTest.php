<?php

use App\Channels\GitHub\WebhookController as GitHubWebhookController;
use App\Channels\Slack\WebhookController as SlackWebhookController;
use App\Providers\ChannelServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

function verifyDriverSignature(object $controller, ?string $signature, string ...$prefix): void
{
    $request = Request::create('/webhooks', 'POST', content: '{"action":"opened"}');

    if ($signature !== null) {
        $request->headers->set('X-Test-Signature', $signature);
    }

    (new ReflectionMethod($controller, 'verifyWebhookSignature'))->invoke($controller, $request, 'test-secret', 'X-Test-Signature', 'sha256', ...$prefix);
}

test('a webhook signature over the body passes, with the prefix of the channel', function () {
    $hash = hash_hmac('sha256', '{"action":"opened"}', 'test-secret');

    verifyDriverSignature(new GitHubWebhookController, "sha256={$hash}");
    verifyDriverSignature(new SlackWebhookController, "v0={$hash}", 'v0=');

    expect(Cache::get('webhook-signature-failures:github'))->toBeNull()
        ->and(Cache::get('webhook-signature-failures:slack'))->toBeNull();
});

test('a wrong or missing webhook signature is refused and counted for its channel', function () {
    foreach (['sha256=invalid', null] as $signature) {
        expect(fn () => verifyDriverSignature(new GitHubWebhookController, $signature))->toThrow(AccessDeniedHttpException::class, 'Invalid webhook signature.');
    }

    expect(Cache::get('webhook-signature-failures:github'))->toBe(2);
});

test('a channel has a webhook route only with credentials', function () {
    foreach (['slack', 'linear', 'sentry'] as $channel) {
        $this->post("/webhooks/{$channel}")->assertNotFound();
    }

    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret']);
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => 'test-secret']);
    // Drone is polled, so it has no inbound webhook even when configured.
    config()->set('yak.channels.drone', ['driver' => 'drone', 'url' => 'https://drone.example.com', 'token' => 'drone-token']);

    (new ChannelServiceProvider($this->app))->boot();

    $this->post('/webhooks/github')->assertForbidden();
    $this->post('/webhooks/slack')->assertForbidden();
    $this->post('/webhooks/drone')->assertNotFound();
    $this->post('/webhooks/ci/drone')->assertNotFound();
});
