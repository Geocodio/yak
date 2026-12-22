<?php

use App\Enums\SessionCodePurpose;
use App\Http\Middleware\EnsureNotDesktopSession;
use App\Models\User;
use App\Models\UserEmailAddress;
use App\Services\Devices\DeviceRevoker;
use App\Services\Devices\SessionCodes;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;

const DESKTOP_USER_AGENT = 'Mozilla/5.0 YakDesktop/1.0 (Electron)';
const PHONE_USER_AGENT = 'Mozilla/5.0 (iPhone) YakApp/2.0';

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

it('refuses', function (string $case, string $reason) {
    $file = captureYakLog();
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
            expect((string) file_get_contents($file))->toContain("\"reason\":\"{$reason}\"")->not->toContain($code)
                ->and(auth('web')->check())->toBeFalse();

            return;
        case 'Mac that changed owner':
            $device->forceFill(['user_id' => User::factory()->create()->id])->save();
            break;
        case 'path that is not allowed':
            $code = app(SessionCodes::class)->mint($device, SessionCodePurpose::Desktop, 'localhost', '/login')['code'];
            break;
    }

    redeemDesktopCode($code, $extra, $uri)->assertForbidden()->assertSee('Forbidden.');

    // The first redeem of a used code signed the visitor in, so that case is checked by the second refusal not changing it.
    expect(auth('web')->check())->toBe($case === 'used code')
        ->and((string) file_get_contents($file))->toContain("\"reason\":\"{$reason}\"")->not->toContain($code);
})->with([
    ['used code', 'replayed'],
    ['code after 61 seconds', 'expired'],
    ['other host', 'host'],
    ['removed Mac', 'revoked'],
    ['embed code', 'malformed'],
    ['browser user agent', 'agent'],
    ['cross-site request', 'site'],
    ['code in the query string', 'malformed'],
    ['Mac that changed owner', 'user'],
    ['path that is not allowed', 'path'],
]);

it('accepts a valid code after ten failures', function () {
    [, $headers] = macWithHeaders();
    $code = mintDesktopCode($headers);
    foreach (range(1, 10) as $attempt) {
        redeemDesktopCode('yakmac_' . str_repeat('a', 48))->assertForbidden();
    }
    redeemDesktopCode('yakmac_' . str_repeat('a', 48))->assertStatus(429);

    redeemDesktopCode($code)->assertStatus(303);
});

it('lets an embed code work at its own endpoint after the desktop endpoint refused it', function () {
    [, , $phoneHeaders] = embedPhone();
    $code = mintEmbedCode($phoneHeaders);

    redeemDesktopCode($code)->assertForbidden();

    app('auth')->forgetGuards();
    $this->flushHeaders()->withHeader('User-Agent', EMBED_USER_AGENT)->post('http://localhost/app/embed/session', ['code' => $code])->assertStatus(303);
});

it('does not burn a code that the other endpoint refused', function () {
    [, $headers] = macWithHeaders();
    $code = mintDesktopCode($headers);

    app('auth')->forgetGuards();
    $this->flushHeaders()->withHeader('User-Agent', 'Mozilla/5.0 YakApp/1.0 (embed)')->post('http://localhost/app/embed/session', ['code' => $code])->assertForbidden();

    redeemDesktopCode($code)->assertStatus(303);
});

it('gives a phone the same full web session, with the same limits', function () {
    [$device, $headers] = phoneWithHeaders();
    $code = mintDesktopCode($headers, '/settings/devices');

    redeemDesktopCode($code, ['User-Agent' => PHONE_USER_AGENT])->assertStatus(303)->assertRedirect('/settings/devices');

    app('auth')->forgetGuards();
    $this->flushHeaders()->withHeader('User-Agent', PHONE_USER_AGENT);
    $this->get('/settings/devices')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('isDesktopSession', true)->where('embed', null));
    $this->assertAuthenticatedAs($device->user);
    $this->post('/settings/devices/pairing-codes')->assertForbidden();
});

it('replaces the embed session that a phone still holds', function (bool $isExpired) {
    [$user, $device, $headers] = embedPhone();
    $embedSession = embedSessionData($user, $device);
    $this->travel($isExpired ? 13 : 0)->hours();
    $code = mintDesktopCode($headers, '/settings/devices');
    $this->withSession($embedSession);

    redeemDesktopCode($code, ['User-Agent' => PHONE_USER_AGENT])->assertStatus(303)->assertRedirect('/settings/devices');

    app('auth')->forgetGuards();
    $this->flushHeaders()->withHeader('User-Agent', PHONE_USER_AGENT)->get('/settings/devices')->assertOk();
    $this->assertAuthenticatedAs($user);
    expect(session('app_embed'))->toBeNull()
        ->and(session('desktop_session'))->toBe(['device_id' => $device->id]);
})->with(['live' => false, 'expired' => true]);

it('ends the session at the next request after the phone is removed', function () {
    [$device, $headers] = phoneWithHeaders();
    redeemDesktopCode(mintDesktopCode($headers), ['User-Agent' => PHONE_USER_AGENT])->assertStatus(303);

    app(DeviceRevoker::class)->revoke($device);

    app('auth')->forgetGuards();
    $this->flushHeaders()->withHeader('User-Agent', PHONE_USER_AGENT)->get('/settings/devices')->assertRedirect('/login');
});

it('sends a signed-out app window to the login page, where its sign-in starts', function (string $userAgent) {
    $this->withHeader('User-Agent', $userAgent)->get('/')->assertRedirect('/login');
})->with([DESKTOP_USER_AGENT, PHONE_USER_AGENT]);

it('refuses the token of a computer', function () {
    [, $headers] = phoneWithHeaders(isPhone: false);

    $this->postJson('/api/app/v1/desktop-session', ['path' => '/'], $headers)->assertUnauthorized();
});

it('refuses a path that leaves this Yak', function (string $path) {
    [, $headers] = macWithHeaders();

    $this->postJson('/api/app/v1/desktop-session', ['path' => $path], $headers)->assertUnprocessable();
})->with(['//evil.example', '/\\evil.example', 'https://evil.example', "/a\r\nb", 'threads', '/desktop/session', '/desktop', '/login', '/login?next=/', '/logout', '/%64esktop/session', '/./login', '/x/../login', '/%2e/logout', '/x/../desktop/session', '/desktop\\session', '/a%5cb', '']);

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

it('ends the session when the device is no longer a Mac or a phone', function () {
    [$device, $headers] = macWithHeaders();
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);
    $device->forceFill(['kind' => 'computer'])->save();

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

    expect(collect($response->headers->getCookies())->filter(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_') && $cookie->getExpiresTime() > now()->getTimestamp()))->toBeEmpty();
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

it('logs the path without its query string', function () {
    $file = captureYakLog();
    [, $headers] = macWithHeaders();
    $code = mintDesktopCode($headers, '/device?code=ABCD-1234');
    redeemDesktopCode($code)->assertStatus(303)->assertRedirect('/device?code=ABCD-1234');

    $logged = (string) file_get_contents($file);

    expect($logged)->toContain('desktop_session.minted')->toContain('desktop_session.redeemed')->toContain('"path":"/device"')->not->toContain('ABCD-1234');
});

it('does not let a remember cookie bring a removed Mac back', function () {
    [$device, $headers] = macWithHeaders();
    $user = $device->user;
    $user->forceFill(['remember_token' => 'remember-token-of-the-person', 'password' => 'a-password'])->save();
    $user = $user->fresh();
    $recaller = Auth::guard('web')->getRecallerName();
    $cookie = $user->getAuthIdentifier() . '|remember-token-of-the-person|' . $user->getAuthPassword();

    // The cookie alone signs a person in, so the test below proves the session end removes it.
    app('auth')->forgetGuards();
    $this->withCookie($recaller, $cookie)->get('/settings/devices')->assertOk();
    $this->flushSession();

    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);
    app(DeviceRevoker::class)->revoke($device);

    asDesktopWebView();
    $response = $this->withCookie($recaller, $cookie)->get('/settings/devices');

    $response->assertRedirect('/login')->assertCookieExpired($recaller);
    expect($user->fresh()->getRememberToken())->toBe('remember-token-of-the-person');
});

it('queues the deletion of a remember cookie when a code is redeemed', function () {
    [$device, $headers] = macWithHeaders();
    $recaller = Auth::guard('web')->getRecallerName();

    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303)->assertCookieExpired($recaller);
});

it('refuses what hands out access that outlives the Mac, only in a Mac session', function (string $method, string $uri) {
    $file = captureYakLog();
    [$device, $headers] = macWithHeaders();
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);
    $address = UserEmailAddress::factory()->create(['user_id' => $device->user_id]);
    $uri = str_replace('/1/resend', "/{$address->id}/resend", $uri);

    asDesktopWebView();
    $this->{$method}($uri, [])->assertForbidden();
    expect((string) file_get_contents($file))->toContain('desktop_session.action_refused')->toContain('"route"');

    $this->flushSession();
    app('auth')->forgetGuards();
    $this->flushHeaders();
    $this->actingAs($device->user);
    expect($this->{$method}($uri, [])->status())->not->toBe(403);
})->with([
    'approve a device' => ['post', '/device/approve'],
    'pairing code' => ['post', '/settings/devices/pairing-codes'],
    'SSH key' => ['post', '/settings/ssh-keys'],
    'push device' => ['post', '/settings/notifications/devices'],
    'sender address' => ['post', '/settings/profile/email-addresses'],
    'resend a sender address' => ['post', '/settings/profile/email-addresses/1/resend'],
    'connect GitHub' => ['get', '/settings/github/connect'],
    'GitHub callback' => ['get', '/settings/github/callback'],
]);

it('tells the pages that this is a Mac session', function (string $uri, string $component) {
    [$device, $headers] = macWithHeaders();
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);

    asDesktopWebView();
    $this->get($uri)->assertInertia(fn (AssertableInertia $page) => $page->component($component)->where('isDesktopSession', true));

    $this->flushSession();
    app('auth')->forgetGuards();
    $this->flushHeaders();
    // The shared props of the first request would carry over inside one test process.
    Inertia::flushShared();
    $response = $this->actingAs($device->user)->get($uri);
    $response->assertInertia(fn (AssertableInertia $page) => $page->component($component)->missing('isDesktopSession'));
})->with([
    ['/device', 'Device/Approve'],
    ['/settings/devices', 'Settings/Devices'],
    ['/settings/ssh-keys', 'Settings/SshKeys'],
    ['/settings/profile', 'Settings/Profile'],
    ['/settings/notifications', 'Settings/Notifications'],
]);

it('refuses a changed sign-in email in a Mac session and keeps the database as it was', function () {
    $file = captureYakLog();
    [$device, $headers] = macWithHeaders();
    $user = $device->user;
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);

    asDesktopWebView();
    $this->patch('/settings/profile', ['name' => $user->name, 'email' => 'someone-else@example.test'])->assertForbidden()->assertSee(EnsureNotDesktopSession::MESSAGE);

    expect($user->fresh()->email)->toBe($user->email)
        ->and((string) file_get_contents($file))->toContain('desktop_session.action_refused')->toContain('profile.update');
});

it('refuses the same sign-in email in another letter case in a Mac session', function () {
    [$device, $headers] = macWithHeaders();
    $user = $device->user;
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);

    asDesktopWebView();
    $this->patch('/settings/profile', ['name' => $user->name, 'email' => strtoupper($user->email)])->assertForbidden();

    expect($user->fresh()->email)->toBe($user->email);
});

it('treats the same sign-in email with surrounding whitespace as unchanged in a Mac session', function () {
    [$device, $headers] = macWithHeaders();
    $user = $device->user;
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);

    asDesktopWebView();
    $this->patch('/settings/profile', ['name' => 'Spaced Name', 'email' => "  {$user->email}  "])->assertRedirect('/settings/profile');

    expect($user->fresh()->name)->toBe('Spaced Name')->and($user->fresh()->email)->toBe($user->email);
});

it('answers a validation error for a missing email in a Mac session', function () {
    [$device, $headers] = macWithHeaders();
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);

    asDesktopWebView();
    $this->patch('/settings/profile', ['name' => 'Name'])->assertSessionHasErrors('email');
});

it('saves a new name in a Mac session when the email stays', function () {
    [$device, $headers] = macWithHeaders();
    $user = $device->user;
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);

    asDesktopWebView();
    $this->patch('/settings/profile', ['name' => 'New Name', 'email' => $user->email])->assertRedirect('/settings/profile');

    expect($user->fresh()->name)->toBe('New Name')->and($user->fresh()->email)->toBe($user->email);
});

it('lets a normal session change the sign-in email as before', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->patch('/settings/profile', ['name' => $user->name, 'email' => 'changed@example.test'])->assertRedirect('/settings/profile');

    expect($user->fresh()->email)->toBe('changed@example.test');
});
