<?php

use App\Models\Device;
use App\Services\Devices\DeviceTokens;
use Illuminate\Testing\TestResponse;

/**
 * A device with a token that works, and the headers a client sends with it.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: Device, 1: array<string, string>}
 */
function signedInDevice(string $kind = 'computer', array $attributes = []): array
{
    $token = app(DeviceTokens::class)->generate();
    $factory = $kind === 'computer' ? Device::factory() : Device::factory()->{$kind}();
    $device = $factory->create(['token_hash' => app(DeviceTokens::class)->hash($token)] + $attributes);

    return [$device, ['X-Yak-Protocol' => '1', 'Authorization' => "Bearer {$token}"]];
}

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
function asDesktopWebView(string $userAgent = DESKTOP_USER_AGENT): void
{
    app('auth')->forgetGuards();
    test()->flushHeaders()->withHeader('User-Agent', $userAgent);
}
