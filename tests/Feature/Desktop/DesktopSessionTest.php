<?php

use App\Models\User;
use App\Services\Devices\DeviceRevoker;
use Illuminate\Testing\TestResponse;

const DESKTOP_USER_AGENT = 'Mozilla/5.0 YakDesktop/1.0 (Electron)';

/**
 * @param  array<string, string>  $headers
 */
function mintDesktopCode(array $headers, string $path = '/threads/new'): string
{
    return (string) test()->postJson('/api/app/v1/desktop-session', ['path' => $path], $headers)->assertCreated()->json('code');
}

/**
 * @param  array<string, string>  $headers
 */
function redeemDesktopCode(string $code, array $headers = [], string $uri = 'http://localhost/desktop/session'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders(['User-Agent' => DESKTOP_USER_AGENT, ...$headers])->post($uri, ['code' => $code]);
}

/** The next request is a browser request on the session that the redeem started. */
function asDesktopWebView(): void
{
    app('auth')->forgetGuards();
    test()->flushHeaders()->withHeader('User-Agent', DESKTOP_USER_AGENT);
}

beforeEach(fn () => $this->withoutVite());

it('trades a code for a full web session', function () {
    [$device, $headers] = macWithHeaders();
    $code = mintDesktopCode($headers, '/threads/new');

    redeemDesktopCode($code)->assertStatus(303)->assertRedirect('/threads/new')->assertHeader('Cache-Control', 'no-store, private');

    asDesktopWebView();
    $this->get('/settings/devices')->assertOk();
    $this->assertAuthenticatedAs($device->user);
    expect(session('desktop_session'))->toBe(['device_id' => $device->id]);
});

it('answers the mint with a redeem address, the code and its expiry', function () {
    [, $headers] = macWithHeaders();

    $this->postJson('/api/app/v1/desktop-session', ['path' => '/'], $headers)
        ->assertCreated()
        ->assertJsonPath('redeemUrl', 'http://localhost/desktop/session')
        ->assertJsonStructure(['redeemUrl', 'code', 'expiresAt']);
});

it('refuses', function (string $case) {
    [$device, $headers] = macWithHeaders();
    $code = mintDesktopCode($headers);
    $extra = [];
    $uri = 'http://localhost/desktop/session';

    switch ($case) {
        case 'used code':
            redeemDesktopCode($code)->assertStatus(303);
            break;
        case 'code after 61 seconds':
            $this->travel(61)->seconds();
            break;
        case 'other host':
            $uri = 'http://other.example.test/desktop/session';
            break;
        case 'removed Mac':
            app(DeviceRevoker::class)->revoke($device);
            break;
        case 'embed code':
            [, $phoneHeaders] = phoneWithHeaders(['user_id' => User::factory()->create()->id]);
            $code = (string) $this->postJson('/api/app/v1/web-session', ['path' => '/app/embed/threads/d0e515ef'], $phoneHeaders)->assertCreated()->json('code');
            break;
        case 'browser user agent':
            $extra = ['User-Agent' => 'Mozilla/5.0 Safari'];
            break;
        case 'cross-site request':
            $extra = ['Sec-Fetch-Site' => 'cross-site'];
            break;
        case 'code in the query string':
            app('auth')->forgetGuards();
            $this->flushHeaders()->withHeader('User-Agent', DESKTOP_USER_AGENT)->post("http://localhost/desktop/session?code={$code}")->assertForbidden();
            expect(auth('web')->check())->toBeFalse();

            return;
    }

    redeemDesktopCode($code, $extra, $uri)->assertForbidden()->assertSee('Forbidden.');

    if ($case !== 'used code') {
        expect(auth('web')->check())->toBeFalse();
    }
})->with(['used code', 'code after 61 seconds', 'other host', 'removed Mac', 'embed code', 'browser user agent', 'cross-site request', 'code in the query string']);

it('does not burn a code that the other endpoint refused', function () {
    [, $headers] = macWithHeaders();
    $code = mintDesktopCode($headers);

    app('auth')->forgetGuards();
    $this->flushHeaders()->withHeader('User-Agent', 'Mozilla/5.0 YakApp/1.0 (embed)')->post('http://localhost/app/embed/session', ['code' => $code])->assertForbidden();

    redeemDesktopCode($code)->assertStatus(303);
});

it('refuses a phone token', function () {
    [, $headers] = phoneWithHeaders(['user_id' => User::factory()->create()->id]);

    $this->postJson('/api/app/v1/desktop-session', ['path' => '/'], $headers)->assertForbidden()->assertJsonPath('error', 'wrong_device_kind');
});

it('refuses a path that leaves this Yak', function (string $path) {
    [, $headers] = macWithHeaders();

    $this->postJson('/api/app/v1/desktop-session', ['path' => $path], $headers)->assertUnprocessable();
})->with(['//evil.example', '/\\evil.example', 'https://evil.example', "/a\r\nb", 'threads', '/desktop/session', '/desktop', '/login', '/login?next=/', '/logout', '/%64esktop/session', '']);

it('refuses a path longer than 2048 characters', function () {
    [, $headers] = macWithHeaders();

    $this->postJson('/api/app/v1/desktop-session', ['path' => '/' . str_repeat('a', 2048)], $headers)->assertUnprocessable();
    $this->postJson('/api/app/v1/desktop-session', ['path' => '/' . str_repeat('a', 2047)], $headers)->assertCreated();
});

it('accepts an ordinary page with a query string', function (string $path) {
    [, $headers] = macWithHeaders();

    $this->postJson('/api/app/v1/desktop-session', ['path' => $path], $headers)->assertCreated();
})->with(['/', '/threads/new', '/threads/abcd1234?tab=files', '/settings/devices#top']);

it('ends the session at the next request after the Mac is removed', function () {
    [$device, $headers] = macWithHeaders();
    $rememberTokenBefore = $device->user->fresh()->getRememberToken();
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);
    asDesktopWebView();
    $this->get('/settings/devices')->assertOk();

    app(DeviceRevoker::class)->revoke($device);

    asDesktopWebView();
    $this->get('/settings/devices')->assertRedirect('/login');
    expect($device->user->fresh()->getRememberToken())->toBe($rememberTokenBefore)
        ->and(session()->has('desktop_session'))->toBeFalse();
});

it('is already a guest on the first request after removal, on every kind of request', function (string $method, string $uri, bool $isInertia) {
    [$device, $headers] = macWithHeaders();
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);
    app(DeviceRevoker::class)->revoke($device);

    asDesktopWebView();
    $isInertia ? $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => 'x']) : null;
    $response = $this->{$method}($uri);

    expect($response->status())->toBeIn([302, 401, 403, 409])
        ->and(auth('web')->check())->toBeFalse();
    if ($response->isRedirect()) {
        expect($response->headers->get('Location'))->toEndWith('/login');
    }
})->with([
    'page' => ['get', '/settings/devices', false],
    'inertia page' => ['get', '/settings/devices', true],
    'broadcasting auth' => ['post', '/broadcasting/auth', false],
]);

it('ends the session when the Mac belongs to another person', function () {
    [$device, $headers] = macWithHeaders();
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);
    $device->forceFill(['user_id' => User::factory()->create()->id])->save();

    asDesktopWebView();
    $this->get('/settings/devices')->assertRedirect('/login');
});

it('ends the session when the device is no longer a Mac', function () {
    [$device, $headers] = macWithHeaders();
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);
    $device->forceFill(['kind' => 'phone'])->save();

    asDesktopWebView();
    $this->get('/settings/devices')->assertRedirect('/login');
});

it('leaves a normal browser session alone', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/settings/devices')->assertOk();
});

it('replaces the session the jar held', function () {
    [$device, $headers] = macWithHeaders();
    $code = mintDesktopCode($headers);
    $stranger = User::factory()->create();
    $this->withSession(['leftover' => 'x', auth('web')->getName() => $stranger->id]);

    redeemDesktopCode($code)->assertStatus(303);

    expect(session('leftover'))->toBeNull()
        ->and(auth('web')->id())->toBe($device->user_id);
});

it('sets no remember cookie', function () {
    [, $headers] = macWithHeaders();

    $response = redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);

    expect(collect($response->headers->getCookies())->map(fn ($cookie) => $cookie->getName())->filter(fn (string $name) => str_starts_with($name, 'remember_')))->toBeEmpty();
});

it('stores only a hash of the code', function () {
    [, $headers] = macWithHeaders();
    $code = mintDesktopCode($headers);

    expect(Cache::has('desktop-code:' . hash('sha256', $code)))->toBeTrue()
        ->and(Cache::has('desktop-code:' . $code))->toBeFalse();
});

it('counts failed redeems and answers 429 past ten a minute', function () {
    foreach (range(1, 10) as $attempt) {
        redeemDesktopCode('yakmac_' . str_repeat('a', 48))->assertForbidden();
    }

    redeemDesktopCode('yakmac_' . str_repeat('a', 48))->assertStatus(429);
});

it('never logs the code', function () {
    $file = captureYakLog();
    [, $headers] = macWithHeaders();
    $code = mintDesktopCode($headers);
    redeemDesktopCode($code)->assertStatus(303);
    redeemDesktopCode($code)->assertForbidden();
    $second = mintDesktopCode($headers);
    redeemDesktopCode($second, ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden();

    $logged = (string) file_get_contents($file);

    expect($logged)->not->toContain($code)->not->toContain($second)->toContain('desktop_session.redeemed')->toContain('desktop_session.refused');
});

it('writes the end of a session to the audit log', function () {
    $file = captureYakLog();
    [$device, $headers] = macWithHeaders();
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);
    app(DeviceRevoker::class)->revoke($device);

    asDesktopWebView();
    $this->get('/settings/devices');

    expect((string) file_get_contents($file))->toContain('desktop_session.ended');
});
