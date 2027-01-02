<?php

use App\Enums\PushTokenKind;
use App\Jobs\Push\SendApnsTestJob;
use App\Models\DevicePushToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

const PUSH_TEST_PATH = '/api/app/v1/push-tokens/alert/test';

beforeEach(function () {
    $this->apple = fn () => Http::response('', 200);
    fakeApns(['api.push.apple.com/*' => fn () => ($this->apple)()]);
    [$this->device, $this->headers] = phoneWithHeaders();
});

function testAlertToken(int $deviceId): DevicePushToken
{
    return DevicePushToken::factory()->create(['device_id' => $deviceId, 'kind' => PushTokenKind::Alert, 'token' => str_repeat('ab', 32), 'environment' => 'production']);
}

it('sends the test notification to the alert token of this device only', function () {
    alertTokenFor($this->device->user, str_repeat('cd', 32));
    testAlertToken($this->device->id);

    $response = $this->postJson(PUSH_TEST_PATH, [], $this->headers)->assertStatus(202);

    ContractFixture::assertMatches('app', 'push-test', $response->json());
    $requests = apnsRequests('/3/device/');
    expect($requests)->toHaveCount(1)
        ->and($requests[0]->url())->toEndWith('/3/device/' . str_repeat('ab', 32));
    $body = json_decode($requests[0]->body(), true);
    expect($body['aps']['alert'])->toBe(['title' => 'Yak test', 'body' => 'Notifications work on this device.'])
        ->and($body['aps']['interruption-level'])->toBe('active')
        ->and($body['aps']['thread-id'])->toBe('account')
        ->and($body['yak']['event'])->toBe('test')
        ->and($body['yak']['kind'])->toBe('account')
        ->and($body['yak']['id'])->toBeNull()
        ->and($body['yak']['path'])->toBe('/settings/notifications')
        ->and($requests[0]->header('apns-collapse-id')[0])->toBe(substr(hash('sha256', 'test-push'), 0, 32));
});

it('refuses without an alert token or a key', function () {
    alertTokenFor($this->device->user, str_repeat('cd', 32));

    $response = $this->postJson(PUSH_TEST_PATH, [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'no_push_token');
    ContractFixture::assertMatches('app', 'error-no-push-token', $response->json());

    testAlertToken($this->device->id);
    config(['yak.apns.key_path' => '']);
    $this->postJson(PUSH_TEST_PATH, [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'push_unavailable');
    Http::assertNothingSent();
});

it('sends nothing to a phone that was revoked while the test waited in the queue', function () {
    $token = testAlertToken($this->device->id);
    $this->device->forceFill(['revoked_at' => now()])->save();

    SendApnsTestJob::dispatchSync($token->id);

    Http::assertNothingSent();
});

it('answers at once without calling Apple, at most six times a minute', function () {
    $token = testAlertToken($this->device->id);
    Queue::fake();

    foreach (range(1, 6) as $attempt) {
        $this->postJson(PUSH_TEST_PATH, [], $this->headers)->assertStatus(202)->assertJsonPath('status', 'queued');
    }

    $this->postJson(PUSH_TEST_PATH, [], $this->headers)->assertStatus(429)->assertJsonPath('error', 'rate_limited')->assertHeader('Retry-After');
    Http::assertNothingSent();
    Queue::assertPushed(SendApnsTestJob::class, fn (SendApnsTestJob $job): bool => $job->pushTokenId === $token->id);
});

it('records a failed push when Apple is slow or down, and drops a token Apple refuses', function () {
    $token = testAlertToken($this->device->id);
    $failures = [
        'a timeout' => fn () => throw new ConnectionException('cURL error 28 for https://api.push.apple.com/3/device/' . str_repeat('ab', 32)),
        'a 503' => fn () => Http::response(['reason' => 'ServiceUnavailable'], 503),
    ];

    foreach ($failures as $case => $apple) {
        $this->apple = $apple;
        $token->update(['last_error' => null]);
        $this->postJson(PUSH_TEST_PATH, [], $this->headers)->assertStatus(202);

        expect($token->fresh()?->last_error)->not->toBeNull($case)
            ->and($token->fresh()->last_error)->not->toContain(str_repeat('ab', 32));
    }

    $this->apple = fn () => Http::response(['reason' => 'BadDeviceToken'], 400);
    $this->postJson(PUSH_TEST_PATH, [], $this->headers)->assertStatus(202);

    expect($token->fresh())->toBeNull();
});
