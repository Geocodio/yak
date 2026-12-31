<?php

use App\Enums\SessionCodePurpose;
use App\Models\User;
use App\Services\Devices\DeviceRevoker;
use App\Services\Devices\SessionCodes;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/../../Support/DeviceHelpers.php';

beforeEach(fn () => $this->withoutVite());

it('trades a single-use code for a new web session of the owner of the Mac', function (): void {
    $file = captureYakLog();
    [$device, $headers] = macWithHeaders();
    $minted = $this->postJson('/api/app/v1/desktop-session', ['path' => '/device?code=ABCD-1234'], $headers)
        ->assertCreated()
        ->assertJsonPath('redeemUrl', 'http://localhost/desktop/session')
        ->assertJsonPath('expiresAt', now()->addSeconds(60)->toIso8601String());
    $code = $minted->json('code');
    expect(Cache::has('desktop-code:' . hash('sha256', $code)))->toBeTrue()
        ->and(Cache::has('desktop-code:' . $code))->toBeFalse();
    $this->withSession(['leftover' => 'x', auth('web')->getName() => User::factory()->create()->id]);

    $response = redeemDesktopCode($code)->assertStatus(303)->assertRedirect('/device?code=ABCD-1234')
        ->assertHeader('Cache-Control', 'no-store, private')->assertCookieExpired(Auth::guard('web')->getRecallerName());

    expect(collect($response->headers->getCookies())->filter(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_') && $cookie->getExpiresTime() > now()->getTimestamp()))->toBeEmpty()
        ->and(session('leftover'))->toBeNull()
        ->and(session('desktop_session'))->toBe(['device_id' => $device->id]);
    asDesktopWebView();
    $this->get('/settings/devices')->assertOk();
    $this->assertAuthenticatedAs($device->user);

    expect((string) file_get_contents($file))->toContain('desktop_session.minted')->toContain('desktop_session.redeemed')->toContain('"path":"/device"')
        ->not->toContain($code)
        ->and((string) file_get_contents($file))->not->toContain('ABCD-1234');
});

it('refuses every bad redeem with the same 403, logs the reason, and stays usable past the failure limit', function (): void {
    $file = captureYakLog();
    [$device, $headers] = macWithHeaders();
    $expiredCode = mintDesktopCode($headers);
    $this->travel(61)->seconds();

    [$removed, $removedHeaders] = macWithHeaders(['user_id' => $device->user_id]);
    [$moved, $movedHeaders] = macWithHeaders(['user_id' => $device->user_id]);
    [, $phoneHeaders] = phoneWithHeaders(['user_id' => $device->user_id]);
    $codes = [mintDesktopCode($headers), mintDesktopCode($headers), mintDesktopCode($headers), mintDesktopCode($headers)];
    $removedCode = mintDesktopCode($removedHeaders);
    $movedCode = mintDesktopCode($movedHeaders);
    $embedCode = mintEmbedCode($phoneHeaders);
    $badPathCode = app(SessionCodes::class)->mint($device, SessionCodePurpose::Desktop, 'localhost', '/login')['code'];
    app(DeviceRevoker::class)->revoke($removed);
    $moved->forceFill(['user_id' => User::factory()->create()->id])->save();

    $refusals = [
        'expired' => fn () => redeemDesktopCode($expiredCode),
        'host' => fn () => redeemDesktopCode($codes[0], uri: 'http://other.example.test/desktop/session'),
        'revoked' => fn () => redeemDesktopCode($removedCode),
        'user' => fn () => redeemDesktopCode($movedCode),
        'path' => fn () => redeemDesktopCode($badPathCode),
        'agent' => fn () => redeemDesktopCode($codes[1], ['User-Agent' => 'Mozilla/5.0 Safari']),
        'site' => fn () => redeemDesktopCode($codes[2], ['Sec-Fetch-Site' => 'cross-site']),
        'malformed' => fn () => redeemDesktopCode($embedCode),
    ];

    foreach ($refusals as $reason => $redeem) {
        file_put_contents($file, '');
        $redeem()->assertForbidden()->assertSee('Forbidden.');

        expect((string) file_get_contents($file))->toContain("\"reason\":\"{$reason}\"")
            ->and(auth('web')->check())->toBeFalse();
        expect((string) file_get_contents($file))->not->toContain('yakmac_');
    }

    // A code in the query string is never read.
    app('auth')->forgetGuards();
    file_put_contents($file, '');
    $this->flushHeaders()->withHeader('User-Agent', DESKTOP_USER_AGENT)->post("http://localhost/desktop/session?code={$codes[3]}")->assertForbidden();
    expect((string) file_get_contents($file))->toContain('"reason":"malformed"')->not->toContain($codes[3]);
    redeemDesktopCode('yakmac_' . str_repeat('a', 48))->assertForbidden();
    redeemDesktopCode('yakmac_' . str_repeat('a', 48))->assertStatus(429);

    file_put_contents($file, '');
    redeemDesktopCode($codes[3])->assertStatus(303);
    redeemDesktopCode($codes[3])->assertStatus(429);
    expect((string) file_get_contents($file))->toContain('"reason":"replayed"')->not->toContain($codes[3]);
});

it('does not burn a code that the endpoint of the other purpose refused', function (): void {
    [, , $phoneHeaders] = embedPhone();
    $embedCode = mintEmbedCode($phoneHeaders);
    $desktopCode = mintDesktopCode($phoneHeaders);
    $embed = function (string $code): TestResponse {
        app('auth')->forgetGuards();

        return $this->flushHeaders()->withHeader('User-Agent', EMBED_USER_AGENT)->post('http://localhost/app/embed/session', ['code' => $code]);
    };

    redeemDesktopCode($embedCode)->assertForbidden();
    $embed($desktopCode)->assertForbidden();

    $embed($embedCode)->assertStatus(303);
    redeemDesktopCode($desktopCode)->assertStatus(303);
});

it('gives a phone the same session with the same limits, in place of its embed session', function (bool $isExpired): void {
    [$user, $device, $headers] = embedPhone();
    $embedSession = embedSessionData($user, $device);
    $this->travel($isExpired ? 13 : 0)->hours();
    $code = mintDesktopCode($headers, '/settings/devices');
    $this->withSession($embedSession);

    redeemDesktopCode($code, ['User-Agent' => PHONE_USER_AGENT])->assertStatus(303)->assertRedirect('/settings/devices');

    asDesktopWebView(PHONE_USER_AGENT);
    $this->get('/settings/devices')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('isDesktopSession', true)->where('embed', null));
    $this->assertAuthenticatedAs($user);
    expect(session('app_embed'))->toBeNull()
        ->and(session('desktop_session'))->toBe(['device_id' => $device->id]);
    $this->post('/settings/devices/pairing-codes')->assertForbidden();
})->with(['live' => false, 'expired' => true]);

it('ends the session at the next request once the device no longer backs it', function (string $signedIn, string $change, string $method, string $uri, array $headers): void {
    $file = captureYakLog();
    [$device, $deviceHeaders] = $signedIn === 'phone' ? phoneWithHeaders() : macWithHeaders();
    $rememberToken = $device->user->fresh()->getRememberToken();
    redeemDesktopCode(mintDesktopCode($deviceHeaders))->assertStatus(303);
    asDesktopWebView();
    $this->get('/settings/devices')->assertOk();

    match ($change) {
        'removed' => app(DeviceRevoker::class)->revoke($device),
        'changed owner' => $device->forceFill(['user_id' => User::factory()->create()->id])->save(),
        'became a computer' => $device->forceFill(['kind' => 'computer'])->save(),
    };
    asDesktopWebView();
    $response = $this->withHeaders($headers)->{$method}($uri);

    expect($response->status())->toBeIn([302, 401, 403, 409])
        ->and(auth('web')->check())->toBeFalse()
        ->and(session()->has('desktop_session'))->toBeFalse()
        ->and($device->user->fresh()->getRememberToken())->toBe($rememberToken)
        ->and((string) file_get_contents($file))->toContain('desktop_session.ended');

    if ($response->isRedirect()) {
        expect($response->headers->get('Location'))->toEndWith('/login');
    }
})->with([
    'Mac removed, page' => ['mac', 'removed', 'get', '/settings/devices', []],
    'Mac removed, Inertia visit' => ['mac', 'removed', 'get', '/settings/devices', ['X-Inertia' => 'true', 'X-Inertia-Version' => 'x']],
    'Mac removed, broadcasting auth' => ['mac', 'removed', 'post', '/broadcasting/auth', []],
    'phone removed' => ['phone', 'removed', 'get', '/settings/devices', []],
    'Mac changed owner' => ['mac', 'changed owner', 'get', '/settings/devices', []],
    'no longer a Mac' => ['mac', 'became a computer', 'get', '/settings/devices', []],
]);

it('does not let a remember cookie bring a removed Mac back', function (): void {
    [$device, $headers] = macWithHeaders();
    $user = $device->user;
    $user->forceFill(['remember_token' => 'remember-token-of-the-person', 'password' => 'a-password'])->save();
    $user = $user->fresh();
    $recaller = Auth::guard('web')->getRecallerName();
    $cookie = $user->getAuthIdentifier() . '|remember-token-of-the-person|' . $user->getAuthPassword();

    // The cookie alone signs a person in, so the rest proves that the end of the session removes it.
    app('auth')->forgetGuards();
    $this->withCookie($recaller, $cookie)->get('/settings/devices')->assertOk();
    $this->flushSession();

    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);
    app(DeviceRevoker::class)->revoke($device);

    asDesktopWebView();
    $this->withCookie($recaller, $cookie)->get('/settings/devices')->assertRedirect('/login')->assertCookieExpired($recaller);
    expect($user->fresh()->getRememberToken())->toBe('remember-token-of-the-person');
});

it('sends a signed-out app window to the login page, where its sign-in starts', function (): void {
    foreach ([DESKTOP_USER_AGENT, PHONE_USER_AGENT] as $userAgent) {
        $this->withHeader('User-Agent', $userAgent)->get('/')->assertRedirect('/login');
    }
});

it('mints only for a phone or a Mac and only for a page of this Yak', function (): void {
    [, $computer] = phoneWithHeaders(['user_id' => User::factory()->create()->id], isPhone: false);
    [, $mac] = macWithHeaders();

    $this->postJson('/api/app/v1/desktop-session', ['path' => '/'], $computer)->assertUnauthorized();

    foreach (['//evil.example', '/login', '', '/' . str_repeat('a', 2048)] as $path) {
        $this->postJson('/api/app/v1/desktop-session', ['path' => $path], $mac)->assertUnprocessable();
    }
});
