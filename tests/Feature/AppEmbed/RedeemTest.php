<?php

use App\Enums\DeviceKind;
use App\Enums\SessionCodePurpose;
use App\Models\Device;
use App\Models\User;
use App\Services\Devices\SessionCodes;
use Illuminate\Testing\TestResponse;

function redeemEmbedCode(string $code, array $headers = [], string $uri = 'http://localhost/app/embed/session'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->withHeaders(['User-Agent' => EMBED_USER_AGENT, ...$headers])->post($uri, ['code' => $code]);
}

it('signs the web view in on the embed guard only, replaces the session and works once', function () {
    [$user, $device, $headers] = embedPhone();
    $code = mintEmbedCode($headers);
    $stranger = User::factory()->create();
    $this->withSession(['leftover' => 'x', auth('web')->getName() => $stranger->id]);

    $response = redeemEmbedCode($code)->assertStatus(303)->assertRedirect('http://localhost/app/embed/threads/d0e515ef');

    expect(auth('app-embed')->id())->toBe($user->id)
        ->and(session('app_embed.device_id'))->toBe($device->id)
        ->and(session('app_embed.expires_at'))->toBe(now()->addHours(12)->getTimestamp())
        ->and(session('leftover'))->toBeNull()
        ->and(session()->has(auth('web')->getName()))->toBeFalse()
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(collect($response->headers->getCookies())->filter(fn ($cookie) => str_starts_with($cookie->getName(), 'remember_')))->toBeEmpty();

    redeemEmbedCode($code)->assertForbidden();
});

it('refuses a code that no longer holds', function (Closure $breakIt) {
    [$user, $device, $headers] = embedPhone();
    $code = $breakIt->call($this, mintEmbedCode($headers), $device, $user);

    redeemEmbedCode($code)->assertForbidden();
    expect(auth('app-embed')->check())->toBeFalse();
})->with([
    'expired' => [function (string $code): string {
        $this->travel(61)->seconds();

        return $code;
    }],
    'phone revoked' => [function (string $code, Device $device): string {
        $device->forceFill(['revoked_at' => now()])->save();

        return $code;
    }],
    'device that is no phone' => [function (string $code, Device $device): string {
        $device->forceFill(['kind' => DeviceKind::Computer])->save();

        return $code;
    }],
    'user deleted' => [function (string $code, Device $device, User $user): string {
        Device::query()->where('user_id', $user->id)->delete();
        $user->delete();

        return $code;
    }],
    'phone moved to another user' => [function (string $code, Device $device): string {
        $device->forceFill(['user_id' => User::factory()->create()->id])->save();

        return $code;
    }],
    'bound to a path that is no embed page' => [function (string $code, Device $device): string {
        return app(SessionCodes::class)->mint($device, SessionCodePurpose::Embed, 'localhost', '/settings/devices')['code'];
    }],
]);

it('redeems a code only on the host it was minted on', function () {
    [, , $headers] = embedPhone();
    $mint = fn (): string => (string) $this->postJson('https://yak.example.com/api/app/v1/web-session', ['path' => '/app/embed/threads/d0e515ef'], $headers)->json('code');

    redeemEmbedCode($mint())->assertForbidden();
    redeemEmbedCode($mint(), uri: 'https://yak.example.com/app/embed/session')->assertRedirect('https://yak.example.com/app/embed/threads/d0e515ef');
});

it('refuses GET, a code in the query string, another user agent and a cross-site post without using up the code', function () {
    [, , $headers] = embedPhone();
    $code = mintEmbedCode($headers);
    app('auth')->forgetGuards();

    $this->withHeader('User-Agent', EMBED_USER_AGENT)->get('/app/embed/session?code=' . $code)->assertStatus(405);
    $this->withHeader('User-Agent', EMBED_USER_AGENT)->post('/app/embed/session?code=' . $code)->assertForbidden();

    foreach (['', 'Mozilla/5.0 (iPhone) Safari/605.1', 'YakApp/1.0'] as $agent) {
        $this->withHeader('User-Agent', $agent)->post('/app/embed/session', ['code' => $code])->assertForbidden();
    }
    foreach (['cross-site', 'same-site'] as $site) {
        redeemEmbedCode($code, ['Sec-Fetch-Site' => $site])->assertForbidden();
    }

    expect(auth('app-embed')->check())->toBeFalse();
    redeemEmbedCode($code)->assertStatus(303);
});

it('accepts a post with Sec-Fetch-Site none or same-origin', function (string $site) {
    [, , $headers] = embedPhone();

    redeemEmbedCode(mintEmbedCode($headers), ['Sec-Fetch-Site' => $site])->assertStatus(303);
})->with(['none', 'same-origin']);

it('answers every refusal with the same plain 403, throttles the eleventh and never refuses a valid code', function () {
    $responses = [redeemEmbedCode('not-a-code'), ...array_map(fn () => redeemEmbedCode('yakweb_' . str_repeat('a', 48)), range(1, 9))];

    foreach ($responses as $response) {
        expect([$response->status(), $response->getContent()])->toBe([403, 'Forbidden.']);
    }
    redeemEmbedCode('yakweb_' . str_repeat('a', 48))->assertStatus(429);

    [, , $headers] = embedPhone();
    redeemEmbedCode(mintEmbedCode($headers))->assertStatus(303);
});

it('logs success and each refusal reason without the code or the token', function () {
    $file = captureYakLog();
    [, $device, $headers] = embedPhone();
    $code = mintEmbedCode($headers);
    $revokedCode = mintEmbedCode($headers);

    redeemEmbedCode($code)->assertStatus(303);
    redeemEmbedCode($code)->assertForbidden();
    redeemEmbedCode('yakweb_' . str_repeat('c', 48))->assertForbidden();
    redeemEmbedCode(mintEmbedCode($headers), ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden();
    $this->withHeader('User-Agent', 'Safari')->post('/app/embed/session', ['code' => 'x']);
    $device->forceFill(['revoked_at' => now()])->save();
    redeemEmbedCode($revokedCode)->assertForbidden();

    $log = (string) file_get_contents($file);

    expect($log)->toContain('app_embed.redeemed')
        ->toContain('"reason":"replayed"')
        ->toContain('"reason":"expired"')
        ->toContain('"reason":"site"')
        ->toContain('"reason":"agent"')
        ->toContain('"reason":"revoked"')
        ->not->toContain($code)
        ->and($log)->not->toContain($revokedCode)
        ->and($log)->not->toContain(substr($headers['Authorization'], 7));
});
