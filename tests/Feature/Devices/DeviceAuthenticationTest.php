<?php

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

require_once __DIR__ . '/../../Support/DeviceHelpers.php';

it('refuses a missing, unknown, revoked or wrong-kind token', function (): void {
    $user = User::factory()->create();
    [$computer, $computerHeaders] = signedInDevice(attributes: ['user_id' => $user->id]);
    [, $phoneHeaders] = signedInDevice('phone', ['user_id' => $user->id]);
    [, $macHeaders] = signedInDevice('mac', ['user_id' => $user->id]);
    $cli = '/api/cli/v1/me';
    $app = '/api/app/v1/me';

    $this->getJson($cli, ['X-Yak-Protocol' => '1'])->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');
    $this->getJson($cli, ['X-Yak-Protocol' => '1', 'Authorization' => 'Bearer yakdev_' . str_repeat('z', 40)])
        ->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    $this->getJson($cli, $phoneHeaders)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    $this->getJson($cli, $macHeaders)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    $this->getJson($app, $computerHeaders)->assertUnauthorized()->assertJsonPath('error', 'invalid_token')
        ->assertJsonPath('message', 'This token does not belong to a phone or Mac. Pair this device with Yak again.');
    $this->getJson($app, ['X-Yak-Protocol' => '1'])->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');
    $this->getJson($app, $phoneHeaders)->assertOk();
    $this->getJson($app, $macHeaders)->assertOk();
    $this->getJson('/api/app/v1/threads', $macHeaders)->assertOk();
    $this->getJson('/api/app/v1/threads/new', $macHeaders)->assertOk();

    Device::query()->update(['revoked_at' => now()]);

    foreach ([[$cli, $computerHeaders], [$app, $phoneHeaders]] as [$path, $headers]) {
        $this->getJson($path, $headers)->assertUnauthorized()->assertJsonPath('error', 'device_revoked');
    }

    $this->getJson($app, $macHeaders)->assertUnauthorized()->assertJsonPath('error', 'device_revoked')
        ->assertJsonPath('message', 'This Mac was removed in Yak. Sign in again in the Yak app.');
});

it('refuses a Mac on the routes that only a phone has', function (): void {
    [$mac, $headers] = signedInDevice('mac');
    $thread = privateThreadOf($mac->user)->public_id;

    foreach ([
        ['POST', 'web-session'],
        ['PUT', 'push-tokens/alert'],
        ['DELETE', 'push-tokens/alert'],
        ['POST', 'push-tokens/alert/test'],
        ['PUT', 'live-activities'],
        ['POST', "threads/{$thread}/live-activity-channel"],
    ] as [$method, $path]) {
        $this->json($method, "/api/app/v1/{$path}", [], $headers)
            ->assertForbidden()
            ->assertJsonPath('error', 'wrong_device_kind')
            ->assertJsonPath('message', 'This is not available on a Mac.');
    }
});

it('signs the request in as the owner without a cookie, and records the use at most once a minute', function (): void {
    $this->freezeSecond();
    [$device, $headers] = signedInDevice();

    $response = $this->getJson('/api/cli/v1/me', $headers)->assertOk()->assertJsonPath('user.id', $device->user_id);

    expect($response->headers->getCookies())->toBeEmpty()
        ->and(auth('web')->id())->toBe($device->user_id);
    $first = $device->fresh()->last_seen_at;
    expect($first->equalTo(now()))->toBeTrue();

    $this->travel(30)->seconds();
    $this->getJson('/api/cli/v1/me', $headers)->assertOk();
    expect($device->fresh()->last_seen_at->equalTo($first))->toBeTrue();

    $this->travel(31)->seconds();
    $this->getJson('/api/cli/v1/me', $headers)->assertOk();
    expect($device->fresh()->last_seen_at->equalTo($first->addSeconds(61)))->toBeTrue();
});

it('records the app version from the User-Agent of the Yak app only', function (): void {
    [$device, $headers] = signedInDevice('phone', ['app_version' => '1.0.0']);

    foreach (['YakApp/(garbage)' => '1.0.0', 'YakApp/1.2.0 (27.2.1; iPhone19,4)' => '1.2.0', 'curl/8' => '1.2.0'] as $userAgent => $version) {
        $this->travel(2)->minutes();
        $this->getJson('/api/app/v1/me', $headers + ['User-Agent' => $userAgent])->assertOk();

        expect($device->fresh()->app_version)->toBe($version);
    }
});

it('limits a computer to 120 calls a minute', function (): void {
    [$device, $headers] = signedInDevice();
    RateLimiter::increment(md5('cli-device' . "device:{$device->id}"), 60, 119);

    $this->getJson('/api/cli/v1/me', $headers)->assertOk();
    $this->getJson('/api/cli/v1/me', $headers)->assertStatus(429)->assertJsonPath('error', 'rate_limited')->assertHeader('Retry-After');
});

it('limits failed token checks per address without refusing a valid token', function (): void {
    [, $headers] = signedInDevice();
    $wrong = ['X-Yak-Protocol' => '1', 'Authorization' => 'Bearer yakdev_wrong'];
    RateLimiter::increment('device-token-failures:127.0.0.1', 60, 59);

    $this->getJson('/api/cli/v1/me', $wrong)->assertUnauthorized();
    $this->getJson('/api/cli/v1/me', $wrong)->assertStatus(429);
    $this->getJson('/api/cli/v1/me', $headers)->assertOk();
});

it('asks a client below the minimum protocol to update and reads a hostile header as 0', function (): void {
    config(['yak.app.protocol' => 3, 'yak.app.min_protocol' => 2, 'yak.cli.protocol' => 2, 'yak.cli.min_protocol' => 1]);

    $this->getJson('/api/app/v1/me', ['X-Yak-Protocol' => '1'])
        ->assertStatus(426)
        ->assertHeader('X-Yak-Protocol', '3')
        ->assertHeader('X-Yak-Min-Protocol', '2')
        ->assertExactJson(['error' => 'protocol_too_old', 'message' => 'This build of the Yak app is too old for this Yak. Install the latest build.', 'details' => ['min_protocol' => 2, 'current_protocol' => 3, 'client_protocol' => 1]]);
    // At the minimum and newer than the server: the check passes and the missing token is what remains.
    $this->getJson('/api/app/v1/me', ['X-Yak-Protocol' => '2'])->assertUnauthorized();
    $this->getJson('/api/app/v1/me', ['X-Yak-Protocol' => '9'])->assertUnauthorized();
    expect(request()->attributes->get('client_protocol'))->toBe(9);

    $this->getJson('/api/cli/v1/me')->assertStatus(426)->assertJsonPath('details.client_protocol', 0)->assertJsonPath('details.current_protocol', 2);

    foreach (['', '0', 'abc', '-1', '1.5', str_repeat('9', 400), '1, 1'] as $hostile) {
        $this->getJson('/api/cli/v1/me', ['X-Yak-Protocol' => $hostile])->assertStatus(426)->assertJsonPath('details.client_protocol', 0);
    }
});

it('stamps the protocol range on successful and failed answers and words the errors for a client', function (): void {
    [, $headers] = signedInDevice();
    $current = (string) config('yak.cli.protocol');

    $this->getJson('/api/cli/v1/me', $headers)->assertOk()->assertHeader('X-Yak-Protocol', $current)->assertHeader('X-Yak-Min-Protocol', '1');
    $this->getJson('/api/cli/v1/nowhere', $headers)->assertNotFound()->assertHeader('X-Yak-Protocol', $current)->assertJsonPath('error', 'not_found');
    $this->postJson('/api/cli/v1/repos/resolve', [], $headers)
        ->assertStatus(422)->assertHeader('X-Yak-Protocol', $current)->assertJsonPath('error', 'validation_failed')->assertJsonStructure(['message', 'details' => ['errors' => ['remotes']]]);
});
