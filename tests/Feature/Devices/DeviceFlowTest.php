<?php

use App\Models\DeviceAuthorization;
use App\Models\User;
use App\Services\Devices\DeviceFlow;
use App\Services\Devices\DeviceFlowException;
use App\Services\Devices\DeviceTokens;
use App\Services\Devices\ShortLockWait;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function (): void {
    $this->headers = ['X-Yak-Protocol' => '1'];
    $this->reported = ['name' => 'work-mac', 'os' => 'darwin', 'arch' => 'arm64', 'cli_version' => '0.1.0'];
});

it('signs a computer in once: pending, too fast, approved, redeemed, gone', function (): void {
    $started = $this->postJson('/api/cli/v1/device/code', $this->reported, $this->headers)
        ->assertOk()->assertJson(['expires_in' => 600, 'interval' => 5])->json();
    $authorization = DeviceAuthorization::query()->sole();
    $poll = fn () => $this->postJson('/api/cli/v1/device/token', ['device_code' => $started['device_code']], $this->headers);

    expect($started['verification_url_complete'])->toBe(route('device.show') . '?code=' . $started['user_code'])
        ->and($authorization->device_code_hash)->toBe(hash('sha256', $started['device_code']))
        ->and($authorization->user_code)->toBe($started['user_code'])
        ->and($authorization->encrypted_token)->toBeNull();

    $poll()->assertStatus(400)->assertJsonPath('error', 'authorization_pending');
    $poll()->assertStatus(400)->assertJsonPath('error', 'slow_down');
    expect($authorization->fresh()->poll_interval)->toBe(10);

    $user = User::factory()->create();
    app(DeviceFlow::class)->approve($authorization, $user, null);
    $this->travel(11)->seconds();

    $body = $poll()->assertOk()->json();
    expect($body['token'])->toStartWith('yakdev_')
        ->and($body['device'])->toMatchArray(['name' => 'work-mac', 'os' => 'darwin', 'arch' => 'arm64'])
        ->and($body['user'])->toBe(['id' => $user->id, 'name' => $user->name, 'email' => $user->email]);

    $this->travel(11)->seconds();
    $poll()->assertStatus(400)->assertJsonPath('error', 'expired_token');
    $this->getJson('/api/cli/v1/me', $this->headers + ['Authorization' => "Bearer {$body['token']}"])->assertOk()->assertJsonPath('device.id', $body['device']['id']);
});

it('answers access_denied, or expired_token for an unknown or old device code', function (): void {
    $flow = app(DeviceFlow::class);
    ['device_code' => $denied, 'authorization' => $authorization] = $flow->start($this->reported, null);
    ['device_code' => $old] = $flow->start($this->reported, null);
    $flow->deny($authorization);
    $poll = fn (string $deviceCode) => $this->postJson('/api/cli/v1/device/token', ['device_code' => $deviceCode], $this->headers)->assertStatus(400);

    $poll($denied)->assertJsonPath('error', 'access_denied');
    $poll('nope')->assertJsonPath('error', 'expired_token');
    $this->travel(601)->seconds();
    $poll($old)->assertJsonPath('error', 'expired_token')->assertJsonPath('message', 'This sign-in code expired. Run yak login again.');
});

it('finds a pending code however it is typed, and no expired or decided one', function (): void {
    $flow = app(DeviceFlow::class);
    $pending = DeviceAuthorization::factory()->create(['user_code' => 'WDJB-MJHT']);
    DeviceAuthorization::factory()->create(['user_code' => 'AAAA-BBBB', 'expires_at' => now()->subSecond()]);
    DeviceAuthorization::factory()->create(['user_code' => 'CCCC-DDDD', 'status' => 'denied']);

    foreach (['wdjb mjht', 'wdjbmjht', ' WDJB-MJHT '] as $typed) {
        expect($flow->find($typed)?->id)->toBe($pending->id);
    }

    expect($flow->find('AAAA-BBBB'))->toBeNull()
        ->and($flow->find('CCCC-DDDD'))->toBeNull()
        ->and($flow->find('WDJB'))->toBeNull();
});

it('approves a code once, keeping the reported name for a blank one, and only while it is valid', function (): void {
    $flow = app(DeviceFlow::class);
    $user = User::factory()->create();
    ['authorization' => $authorization] = $flow->start($this->reported, null);

    $device = $flow->approve($authorization, $user, '  ');
    $authorization->refresh();

    expect($device->name)->toBe('work-mac')
        ->and($device->user_id)->toBe($user->id)
        ->and($authorization->status)->toBe('approved')
        ->and($authorization->device_id)->toBe($device->id)
        ->and(app(DeviceTokens::class)->resolve(Crypt::decryptString($authorization->encrypted_token))?->id)->toBe($device->id)
        ->and(fn () => $flow->approve($authorization, $user, null))->toThrow(DeviceFlowException::class);

    ['authorization' => $late] = $flow->start($this->reported, null);
    $this->travel(601)->seconds();
    expect(fn () => $flow->approve($late, $user, null))->toThrow(DeviceFlowException::class)
        ->and($user->devices()->count())->toBe(1);
});

it('clears kept tokens once the repeat window has passed', function (): void {
    $redeemed = fn (int $secondsAgo) => DeviceAuthorization::factory()->create(['status' => 'redeemed', 'redeemed_at' => now()->subSeconds($secondsAgo), 'encrypted_token' => 'kept', 'request_id_hash' => 'hash']);
    $fresh = $redeemed(10);
    $old = $redeemed(DeviceFlow::REPEAT_WINDOW_SECONDS + 1);

    app(DeviceFlow::class)->clearRepeatableTokens();

    expect($fresh->fresh()->encrypted_token)->toBe('kept')
        ->and($old->fresh()->encrypted_token)->toBeNull()
        ->and($old->fresh()->request_id_hash)->toBeNull();
});

it('refuses invalid reported facts from a computer', function (): void {
    foreach ([['name' => "bad\x07name"], ['name' => str_repeat('a', 101)], ['os' => 'windows'], ['arch' => 'mips']] as $override) {
        $this->postJson('/api/cli/v1/device/code', $override + $this->reported, $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed');
    }

    expect(DeviceAuthorization::query()->count())->toBe(0);
});

it('limits new sign-ins to 10 a minute per address', function (string $limiter, string $path): void {
    RateLimiter::increment(md5($limiter . 'ip:127.0.0.1'), 60, 9);

    $this->postJson($path, ['name' => 'n'], $this->headers)->assertStatus(422);
    $this->postJson($path, ['name' => 'n'], $this->headers)->assertStatus(429)->assertJsonPath('error', 'rate_limited')->assertHeader('Retry-After');
})->with([
    ['cli-device-code', '/api/cli/v1/device/code'],
    ['app-device-code', '/api/app/v1/device/code'],
    ['app-device-code', '/api/app/v1/device/pair'],
]);

it('turns a lock wait timeout into a 503 and lets everything else through', function (): void {
    $databaseError = function (int $code): QueryException {
        $driverError = new PDOException('database error');
        $driverError->errorInfo = ['HY000', $code, 'database error'];

        return new QueryException('mysql', 'select 1', [], $driverError);
    };

    expect(fn () => ShortLockWait::transaction(fn () => throw $databaseError(1205)))
        ->toThrow(fn (DeviceFlowException $exception) => expect($exception->errorCode)->toBe('unavailable')->and($exception->status)->toBe(503))
        ->and(fn () => ShortLockWait::transaction(fn () => throw $databaseError(1062)))->toThrow(QueryException::class)
        ->and(ShortLockWait::transaction(fn () => 'done'))->toBe('done');
});
