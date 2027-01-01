<?php

use App\Models\Device;
use App\Models\DevicePairingCode;
use App\Models\User;
use App\Services\Devices\DeviceFlowException;
use App\Services\Devices\PairingCodes;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContractFixture;

const PAIRING_REQUEST_ID = '3f0b9e4a-6a53-4a0e-9a53-1c1b2d6c7f10';

beforeEach(function (): void {
    $this->headers = ['X-Yak-Protocol' => '1'];
    $this->phone = ['name' => 'Test phone 🌎', 'model' => 'iPhone19,4', 'os_version' => '27.2.1', 'app_version' => '1.0.0'];
});

/**
 * @return array{0: DevicePairingCode, 1: string}
 */
function newPairingCode(): array
{
    ['pairingCode' => $pairingCode, 'code' => $code] = app(PairingCodes::class)->create(User::factory()->create());

    return [$pairingCode, $code];
}

/**
 * @param  array<string, mixed>  $extra
 */
function pairPhone(string $code, array $extra = []): TestResponse
{
    return test()->postJson('/api/app/v1/device/pair', ['code' => $code] + $extra + test()->phone, test()->headers);
}

it('pairs a phone with a code that a signed-in person shows', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create(['name' => 'Test Person', 'email' => 'person@example.test']);
    $created = $this->actingAs($user)->postJson(route('settings.devices.pairing-codes.store'))->assertCreated();
    parse_str(parse_url($created->json('qrPayload'), PHP_URL_QUERY), $query);
    $state = fn () => $this->actingAs($user)->getJson(route('settings.devices.pairing-codes.show', $created->json('id')))->assertOk();

    expect($created->json('qrPayload'))->toStartWith('yak://pair?url=')
        ->and($query['url'])->toBe(config('app.url'))
        ->and(strlen($query['code']))->toBe(43)
        ->and($created->json('qrSvg'))->toContain('<svg')
        ->and($created->json('expiresInSeconds'))->toBe(120)
        ->and(DevicePairingCode::query()->sole()->code_hash)->toBe(hash('sha256', $query['code']))
        ->and(json_encode(DB::table('device_pairing_codes')->first()))->not->toContain($query['code']);
    $state()->assertJson(['state' => 'waiting', 'device' => null]);
    $this->app['auth']->forgetGuards();

    // The phone cannot choose its kind or its owner.
    $paired = pairPhone($query['code'], ['kind' => 'computer', 'user_id' => 99])->assertOk();
    ContractFixture::assertMatches('app', 'device-pair', $paired->json(), ['token', 'device.id', 'user.id']);
    $device = Device::query()->sole();

    expect($paired->json('token'))->toStartWith('yakdev_')
        ->and($paired->json('device.kind'))->toBe('phone')
        ->and($device->user_id)->toBe($user->id)
        ->and(DevicePairingCode::query()->sole()->device_id)->toBe($device->id);
    $state()->assertJson(['state' => 'paired', 'device' => ['id' => $device->id, 'kind' => 'phone']]);
});

it('refuses an unknown code, an old one and one whose person was deleted', function (): void {
    [$pairingCode, $orphaned] = newPairingCode();
    $pairingCode->user->delete();
    [, $old] = newPairingCode();

    pairPhone('nope')->assertStatus(400)->assertJsonPath('error', 'pairing_code_invalid');
    pairPhone($orphaned)->assertStatus(400)->assertJsonPath('error', 'pairing_code_invalid');
    $this->travel(121)->seconds();
    pairPhone($old)->assertStatus(400)->assertJsonPath('error', 'pairing_code_expired');

    expect(Device::query()->count())->toBe(0);
});

it('pairs one phone per code and repeats the answer only for the same request id', function (): void {
    [, $code] = newPairingCode();
    $first = pairPhone($code, ['request_id' => PAIRING_REQUEST_ID])->assertOk();

    $this->travel(30)->seconds();
    pairPhone($code, ['request_id' => PAIRING_REQUEST_ID])->assertOk()->assertExactJson($first->json());
    pairPhone($code)->assertStatus(400)->assertJsonPath('error', 'pairing_code_invalid');
    pairPhone($code, ['request_id' => '9c1d7a52-0b1e-4f6e-8f43-2f6d7c3e9a11'])->assertStatus(400)->assertJsonPath('error', 'pairing_code_invalid');
    expect(DevicePairingCode::query()->sole()->encrypted_token)->not->toBeNull();

    $this->travel(91)->seconds();
    pairPhone($code, ['request_id' => PAIRING_REQUEST_ID])->assertStatus(400)->assertJsonPath('error', 'pairing_code_invalid');
    expect(DevicePairingCode::query()->sole()->encrypted_token)->toBeNull()
        ->and(Device::query()->count())->toBe(1);
});

it('keeps no device when another scan claims the code between the read and the write', function (): void {
    [$pairingCode, $code] = newPairingCode();
    DevicePairingCode::retrieved(fn () => DevicePairingCode::query()->whereKey($pairingCode->id)->update(['redeemed_at' => now()]));

    try {
        expect(fn () => app(PairingCodes::class)->redeem($code, ['name' => 'n', 'os' => '1', 'model' => 'm', 'app_version' => '1']))
            ->toThrow(DeviceFlowException::class, 'pairing code is not valid');
    } finally {
        DevicePairingCode::flushEventListeners();
    }

    expect(Device::query()->count())->toBe(0);
});

it('clears the kept token once the code is over and prunes codes a day later', function (): void {
    [, $code] = newPairingCode();
    pairPhone($code, ['request_id' => PAIRING_REQUEST_ID])->assertOk();
    $old = DevicePairingCode::factory()->create(['expires_at' => now()->subDays(2)]);

    app(PairingCodes::class)->clearRepeatableTokens();
    expect(DevicePairingCode::query()->whereNotNull('encrypted_token')->count())->toBe(1);

    $this->travel(121)->seconds();
    app(PairingCodes::class)->clearRepeatableTokens();
    expect(DevicePairingCode::query()->whereNotNull('encrypted_token')->count())->toBe(0)
        ->and(DevicePairingCode::query()->whereNotNull('request_id_hash')->count())->toBe(0);

    $this->artisan('model:prune', ['--model' => [DevicePairingCode::class]]);
    expect(DevicePairingCode::query()->count())->toBe(1)
        ->and(DevicePairingCode::query()->find($old->id))->toBeNull();
});

it('shows a code state only to its person, and creating or reading needs a session', function (): void {
    $pairingCode = DevicePairingCode::factory()->create(['redeemed_at' => now(), 'device_id' => null]);
    $show = route('settings.devices.pairing-codes.show', $pairingCode);

    $this->getJson($show)->assertUnauthorized()->assertJsonMissingPath('state');
    $this->postJson(route('settings.devices.pairing-codes.store'))->assertUnauthorized();
    $this->post(route('settings.devices.pairing-codes.store'))->assertRedirect();
    expect(DevicePairingCode::query()->count())->toBe(1);

    $this->actingAs(User::factory()->create())->getJson($show)->assertNotFound();
    // A redeemed code stays paired after its device is gone.
    $this->actingAs($pairingCode->user)->getJson($show)->assertOk()->assertJson(['state' => 'paired', 'device' => null]);

    $this->travel(121)->seconds();
    $pairingCode->update(['redeemed_at' => null]);
    $this->getJson($show)->assertJson(['state' => 'expired']);
});

it('limits a person to 10 pairing codes a minute', function (): void {
    $user = User::factory()->create();
    RateLimiter::increment(sha1((string) $user->id), 60, 9);

    $this->actingAs($user)->postJson(route('settings.devices.pairing-codes.store'))->assertCreated();
    $this->postJson(route('settings.devices.pairing-codes.store'))->assertStatus(429);
});

it('refuses a malformed pair request', function (): void {
    [, $code] = newPairingCode();

    pairPhone($code, ['name' => str_repeat('a', 101)])->assertStatus(422)->assertJsonPath('error', 'validation_failed');
    pairPhone($code, ['request_id' => 'nope'])->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['request_id']]]);
    $this->postJson('/api/app/v1/device/pair', ['code' => $code] + $this->phone)->assertStatus(426);
    expect(Device::query()->count())->toBe(0);
});
