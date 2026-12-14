<?php

use App\Enums\DeviceKind;
use App\Models\Device;
use App\Models\DeviceAuthorization;
use App\Models\User;
use App\Services\Devices\DeviceFlow;
use App\Services\Devices\DeviceTokens;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->headers = ['X-Yak-Protocol' => '1'];
    $this->mac = ['kind' => 'mac', 'name' => 'Test Mac', 'model' => 'Mac16,1', 'os_version' => '27.2', 'app_version' => '1.0.0'];
});

it('signs a Mac in through the device flow', function () {
    $start = $this->postJson('/api/app/v1/device/code', $this->mac, $this->headers)->assertSuccessful();
    $user = User::factory()->create();
    $deviceFlow = app(DeviceFlow::class);
    $deviceFlow->approve($deviceFlow->find($start->json('user_code')), $user, null);

    $this->postJson('/api/app/v1/device/token', ['device_code' => $start->json('device_code'), 'request_id' => (string) Str::uuid()], $this->headers)
        ->assertSuccessful()
        ->assertJsonPath('device.kind', 'mac');

    expect(Device::query()->sole())->kind->toBe(DeviceKind::Mac)->model->toBe('Mac16,1')->os->toBe('27.2');
});

it('treats a sign-in without a kind as a phone', function () {
    $this->postJson('/api/app/v1/device/code', array_diff_key($this->mac, ['kind' => 1]), $this->headers)->assertSuccessful();

    expect(DeviceAuthorization::query()->sole()->kind)->toBe(DeviceKind::Phone);
});

it('refuses a computer as a kind', function () {
    $this->postJson('/api/app/v1/device/code', ['kind' => 'computer'] + $this->mac, $this->headers)
        ->assertUnprocessable();
});

it('words a Mac sign-in that expired for the Mac', function () {
    $start = $this->postJson('/api/app/v1/device/code', $this->mac, $this->headers)->assertSuccessful();
    $this->travel(11)->minutes();

    $this->postJson('/api/app/v1/device/token', ['device_code' => $start->json('device_code')], $this->headers)
        ->assertStatus(400)
        ->assertJsonPath('error', 'expired_token')
        ->assertJsonPath('message', 'This sign-in code expired. Start signing in again in the app.');
});

it('lets a Mac read the thread list and the start options', function () {
    [, $headers] = macWithHeaders();

    $this->getJson('/api/app/v1/threads', $headers)->assertSuccessful();
    $this->getJson('/api/app/v1/threads/new', $headers)->assertSuccessful();
});

it('refuses phone-only routes for a Mac', function (string $method, string $path) {
    [$device, $headers] = macWithHeaders();
    $path = str_replace('{thread}', privateThreadOf($device->user)->public_id, $path);

    $this->json($method, "/api/app/v1/{$path}", [], $headers)
        ->assertForbidden()
        ->assertJsonPath('error', 'wrong_device_kind')
        ->assertJsonPath('message', 'This is not available on a Mac.');
})->with([
    ['POST', 'web-session'],
    ['PUT', 'push-tokens/alert'],
    ['DELETE', 'push-tokens/alert'],
    ['POST', 'push-tokens/alert/test'],
    ['PUT', 'live-activities'],
    ['POST', 'threads/{thread}/live-activity-channel'],
]);

it('refuses a computer token on the app API', function () {
    $token = app(DeviceTokens::class)->generate();
    Device::factory()->create(['token_hash' => app(DeviceTokens::class)->hash($token)]);

    $this->getJson('/api/app/v1/threads', $this->headers + ['Authorization' => "Bearer {$token}"])
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_token')
        ->assertJsonPath('message', 'This token does not belong to a phone or Mac. Pair this device with Yak again.');
});

it('names the Mac when it was removed', function () {
    [, $headers] = macWithHeaders(['revoked_at' => now()]);

    $this->getJson('/api/app/v1/threads', $headers)
        ->assertUnauthorized()
        ->assertJsonPath('error', 'device_revoked')
        ->assertJsonPath('message', 'This Mac was removed in Yak. Sign in again in the Yak app.');
});

it('words a turned down Mac sign-in for the Mac', function () {
    $start = $this->postJson('/api/app/v1/device/code', $this->mac, $this->headers)->assertSuccessful();
    app(DeviceFlow::class)->deny(app(DeviceFlow::class)->find($start->json('user_code')));

    $this->postJson('/api/app/v1/device/token', ['device_code' => $start->json('device_code')], $this->headers)
        ->assertStatus(400)
        ->assertJsonPath('error', 'access_denied')
        ->assertJsonPath('message', 'The sign-in was turned down in the browser. Start signing in again in the app.');
});

it('refuses a Mac token on a CLI route', function () {
    [, $headers] = macWithHeaders();

    $this->getJson('/api/cli/v1/me', $headers)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
});

it('does not redeem a Mac code at the CLI token route', function () {
    $start = $this->postJson('/api/app/v1/device/code', $this->mac, $this->headers)->assertSuccessful();
    $deviceFlow = app(DeviceFlow::class);
    $deviceFlow->approve($deviceFlow->find($start->json('user_code')), User::factory()->create(), null);
    $before = DeviceAuthorization::query()->sole()->only(['status', 'redeemed_at', 'encrypted_token']);

    $this->postJson('/api/cli/v1/device/token', ['device_code' => $start->json('device_code')], $this->headers)->assertStatus(400)->assertJsonPath('error', 'expired_token');

    expect(DeviceAuthorization::query()->sole()->only(['status', 'redeemed_at', 'encrypted_token']))->toBe($before);
});

it('does not redeem a CLI code at the app token route', function () {
    $deviceFlow = app(DeviceFlow::class);
    ['device_code' => $deviceCode, 'authorization' => $authorization] = $deviceFlow->start(['name' => 'laptop', 'os' => 'darwin', 'arch' => 'arm64'], null);
    $deviceFlow->approve($authorization, User::factory()->create(), null);
    $before = DeviceAuthorization::query()->sole()->only(['status', 'redeemed_at', 'encrypted_token']);

    $this->postJson('/api/app/v1/device/token', ['device_code' => $deviceCode], $this->headers)->assertStatus(400)->assertJsonPath('error', 'expired_token');

    expect(DeviceAuthorization::query()->sole()->only(['status', 'redeemed_at', 'encrypted_token']))->toBe($before);
});
