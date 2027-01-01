<?php

use App\Enums\DeviceKind;
use App\Models\Device;
use App\Models\DeviceAuthorization;
use App\Models\User;
use App\Services\Devices\DeviceFlow;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContractFixture;

const APP_SIGN_IN_REQUEST_ID = '4f1c2a7e-3b5d-4c8a-9e61-2d7f0a9b1c33';

beforeEach(function (): void {
    $this->headers = ['X-Yak-Protocol' => '1'];
    $this->phone = ['name' => 'Test phone 🌎', 'model' => 'iPhone19,4', 'os_version' => '27.2.1', 'app_version' => '1.0.0'];
});

/**
 * Starts a sign-in from the app and approves it in the service, ready to be polled.
 *
 * @param  array<string, string>  $facts
 * @return array{0: string, 1: User} the device code and the approver
 */
function approvedAppSignIn(array $facts): array
{
    $start = test()->postJson('/api/app/v1/device/code', $facts, test()->headers)->assertOk();
    $user = User::factory()->create();
    app(DeviceFlow::class)->approve(app(DeviceFlow::class)->find($start->json('user_code')), $user, null);

    return [$start->json('device_code'), $user];
}

/**
 * @param  array<string, string>  $extra
 */
function pollAppSignIn(string $deviceCode, array $extra = []): TestResponse
{
    return test()->postJson('/api/app/v1/device/token', ['device_code' => $deviceCode] + $extra, test()->headers);
}

it('pairs a phone through the device flow with the contract answers', function (): void {
    $start = $this->postJson('/api/app/v1/device/code', $this->phone + ['arch' => 'arm64', 'cli_version' => '9'], $this->headers)->assertOk();
    ContractFixture::assertMatches('app', 'device-code', $start->json(), ['device_code', 'user_code', 'verification_url', 'verification_url_complete']);
    expect(DeviceAuthorization::query()->sole())->kind->toBe(DeviceKind::Phone)->arch->toBeNull()->cli_version->toBeNull();

    pollAppSignIn($start->json('device_code'))->assertStatus(400)->assertJsonPath('error', 'authorization_pending');
    pollAppSignIn($start->json('device_code'))->assertStatus(400)->assertJsonPath('error', 'slow_down');

    $user = User::factory()->create(['name' => 'Test Person', 'email' => 'person@example.test']);
    app(DeviceFlow::class)->approve(app(DeviceFlow::class)->find($start->json('user_code')), $user, null);
    $this->travel(11)->seconds();

    $paired = pollAppSignIn($start->json('device_code'))->assertOk();
    ContractFixture::assertMatches('app', 'device-token', $paired->json(), ['token', 'device.id', 'user.id']);
    expect($paired->json('token'))->toStartWith('yakdev_')
        ->and(Device::query()->sole())->kind->toBe(DeviceKind::Phone)->user_id->toBe($user->id)->name->toBe('Test phone 🌎')->model->toBe('iPhone19,4')->os->toBe('27.2.1')->app_version->toBe('1.0.0');
    // A redeem without a request id keeps nothing to repeat.
    expect(DeviceAuthorization::query()->sole()->encrypted_token)->toBeNull();
    $this->travel(11)->seconds();
    pollAppSignIn($start->json('device_code'), ['request_id' => APP_SIGN_IN_REQUEST_ID])->assertStatus(400)->assertJsonPath('error', 'expired_token');
});

it('signs a Mac in as a Mac', function (): void {
    [$deviceCode] = approvedAppSignIn(['kind' => 'mac', 'model' => 'Mac16,1', 'os_version' => '27.2'] + $this->phone);

    pollAppSignIn($deviceCode)->assertOk()->assertJsonPath('device.kind', 'mac');
    expect(Device::query()->sole())->kind->toBe(DeviceKind::Mac)->model->toBe('Mac16,1')->os->toBe('27.2');
});

it('repeats the answer only for the same request id inside the window', function (): void {
    [$deviceCode] = approvedAppSignIn($this->phone);
    $same = ['request_id' => APP_SIGN_IN_REQUEST_ID];
    $first = pollAppSignIn($deviceCode, $same)->assertOk();

    pollAppSignIn($deviceCode, $same)->assertStatus(400)->assertJsonPath('error', 'slow_down');

    $this->travel(11)->seconds();
    pollAppSignIn($deviceCode, $same)->assertOk()->assertExactJson($first->json());
    pollAppSignIn($deviceCode, ['request_id' => '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d'])->assertStatus(400)->assertJsonPath('error', 'expired_token');
    pollAppSignIn($deviceCode)->assertStatus(400)->assertJsonPath('error', 'expired_token');

    $this->travel(50)->seconds();
    pollAppSignIn($deviceCode, $same)->assertStatus(400)->assertJsonPath('error', 'expired_token');
    expect(DeviceAuthorization::query()->sole()->encrypted_token)->toBeNull()
        ->and(Device::query()->count())->toBe(1);
});

it('words a turned down and an expired sign-in for the device that asked', function (string $kind, string $denied, string $expired): void {
    $start = fn () => $this->postJson('/api/app/v1/device/code', ['kind' => $kind] + $this->phone, $this->headers)->assertOk();
    $turnedDown = $start();
    $late = $start();
    app(DeviceFlow::class)->deny(app(DeviceFlow::class)->find($turnedDown->json('user_code')));

    pollAppSignIn($turnedDown->json('device_code'))->assertStatus(400)->assertJsonPath('error', 'access_denied')->assertJsonPath('message', $denied);

    $this->travel(601)->seconds();
    pollAppSignIn($late->json('device_code'))->assertStatus(400)->assertJsonPath('error', 'expired_token')->assertJsonPath('message', $expired);
})->with([
    ['mac', 'The sign-in was turned down in the browser. Start signing in again in the app.', 'This sign-in code expired. Start signing in again in the app.'],
    ['phone', 'The sign-in was turned down in the browser. Start pairing again in the app.', 'This sign-in code expired. Start pairing again in the app.'],
]);

it('answers expired_token when the approver was deleted before the poll', function (): void {
    [$deviceCode, $user] = approvedAppSignIn($this->phone);
    $user->delete();

    pollAppSignIn($deviceCode)->assertStatus(400)->assertJsonPath('error', 'expired_token');
    expect(Device::query()->count())->toBe(0);
});

it('redeems a code only on the API that started it and leaves it untouched on the other', function (): void {
    [$appCode] = approvedAppSignIn(['kind' => 'mac'] + $this->phone);
    $flow = app(DeviceFlow::class);
    ['device_code' => $cliCode, 'authorization' => $authorization] = $flow->start(['name' => 'laptop', 'os' => 'darwin', 'arch' => 'arm64'], null);
    $flow->approve($authorization, User::factory()->create(), null);
    $rows = fn () => DeviceAuthorization::query()->orderBy('id')->get()->map->only(['status', 'redeemed_at', 'encrypted_token'])->all();
    $before = $rows();

    $this->postJson('/api/cli/v1/device/token', ['device_code' => $appCode], $this->headers)->assertStatus(400)->assertJsonPath('error', 'expired_token');
    pollAppSignIn($cliCode)->assertStatus(400)->assertJsonPath('error', 'expired_token');

    expect($rows())->toBe($before);
});

it('refuses a computer kind, oversized or missing facts and a malformed poll', function (): void {
    $this->postJson('/api/app/v1/device/code', ['name' => str_repeat('é', 100)] + $this->phone, $this->headers)->assertOk();
    expect(DeviceAuthorization::query()->sole()->name)->toBe(str_repeat('é', 100));

    foreach ([['kind', 'computer'], ['name', str_repeat('a', 101)], ['name', ['array']], ['model', str_repeat('a', 65)], ['model', ''], ['os_version', str_repeat('1', 33)], ['app_version', str_repeat('1', 33)]] as [$field, $value]) {
        $this->postJson('/api/app/v1/device/code', [$field => $value] + $this->phone, $this->headers)
            ->assertStatus(422)->assertJsonPath('error', 'validation_failed')->assertJsonStructure(['details' => ['errors' => [$field]]]);
    }

    pollAppSignIn('x', ['request_id' => 'nope'])->assertStatus(422);
    $this->postJson('/api/app/v1/device/token', [], $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed');
    $this->postJson('/api/app/v1/device/code', $this->phone, ['X-Yak-Protocol' => '0'])->assertStatus(426);
    expect(DeviceAuthorization::query()->count())->toBe(1);
});
