<?php

use App\Models\CoOwnerRequest;
use App\Models\YakTask;
use Tests\Support\ContractFixture;

function appReverbConfig(): void
{
    config([
        'app.version' => '2026.11.1',
        'yak.instance_name' => 'Example Yak',
        'yak.deployments.hostname_suffix' => 'Previews.Example.Test',
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'reverb-key',
        'broadcasting.connections.reverb.secret' => 'reverb-secret-material',
        'broadcasting.connections.reverb.options' => ['host' => 'ws.example.test', 'port' => 443, 'scheme' => 'https'],
    ]);
}

it('reports what a phone needs at runtime, and never a key', function () {
    $keyPath = fakeApns();
    appReverbConfig();
    [$device, $headers] = phoneWithHeaders();

    $response = $this->getJson('/api/app/v1/me', $headers)->assertOk()
        ->assertJsonPath('device.kind', 'phone')
        ->assertJsonPath('device.id', $device->id)
        ->assertJsonPath('user.isAdmin', false)
        ->assertJsonPath('push', ['apns' => true, 'bundleId' => 'com.example.yak', 'environment' => 'production'])
        ->assertJsonPath('realtime', ['key' => 'reverb-key', 'host' => 'ws.example.test', 'port' => 443, 'scheme' => 'https'])
        ->assertJsonPath('desktopChannel', null)
        ->assertJsonPath('needsYouCount', 0)
        ->assertJsonPath('previews', ['hostSuffix' => 'previews.example.test'])
        ->assertJsonStructure(['user' => ['id', 'name', 'email', 'initials', 'isAdmin'], 'instance' => ['name', 'url', 'version'], 'needsYouCount', 'realtime', 'terminal' => ['wsUrl'], 'attachments' => ['maxFiles', 'maxFileBytes'], 'features']);
    ContractFixture::assertMatches('app', 'me', $response->json(), ['user.id', 'device.id', 'device.pairedAt', 'instance.url', 'terminal.wsUrl']);
    foreach (['PRIVATE KEY', $keyPath, 'reverb-secret-material'] as $secret) {
        expect(str_replace('\\/', '/', $response->getContent()))->not->toContain($secret);
    }

    $task = YakTask::factory()->awaitingCoOwner()->create(['description' => 'Rotate the signing key']);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => [$device->user_id]]);
    config(['yak.deployments.hostname_suffix' => '']);
    $this->getJson('/api/app/v1/me', $headers)->assertOk()->assertJsonPath('needsYouCount', 1)->assertJsonPath('previews', ['hostSuffix' => null]);
});

it('reports push as unavailable without a complete and readable APNs key', function (string $case) {
    if ($case === 'nothing set') {
        config(['yak.apns' => ['key_path' => null, 'key_id' => null, 'team_id' => null, 'bundle_id' => 'com.example.yak', 'environment' => null], 'broadcasting.default' => 'null', 'yak.instance_name' => null]);
    } else {
        $keyPath = fakeApns();
        $case === 'no team id' ? config(['yak.apns.team_id' => null]) : file_put_contents($keyPath, 'not a key');
    }
    [, $headers] = phoneWithHeaders();

    $response = $this->getJson('/api/app/v1/me', $headers)->assertOk()
        ->assertJsonPath('push.apns', false)
        ->assertJsonPath('push.environment', 'production')
        ->assertJsonPath('features.liveActivities', false);
    if ($case === 'nothing set') {
        $response->assertJsonPath('realtime', null)->assertJsonPath('instance.version', null);
    }
})->with(['nothing set', 'no team id', 'broken key file']);

it('gives a Mac its desktop channel, only with Reverb, and no live activities', function () {
    appReverbConfig();
    config(['yak.deployments.hostname_suffix' => 'previews.example.test', 'broadcasting.connections.reverb.secret' => 'reverb-secret']);
    [$mac, $headers] = macWithHeaders();

    $response = $this->getJson('/api/app/v1/me', $headers)->assertOk()
        ->assertJsonPath('device.kind', 'mac')
        ->assertJsonPath('desktopChannel', 'private-desktop.' . $mac->id);
    ContractFixture::assertMatches('app', 'me-mac', $response->json(), ['user.id', 'device.id', 'device.pairedAt', 'instance.url', 'terminal.wsUrl', 'desktopChannel']);

    // Configured push still gives a Mac no live activities.
    fakeApns();
    $this->getJson('/api/app/v1/me', $headers)->assertOk()->assertJsonPath('push.apns', true)->assertJsonPath('features.liveActivities', false);

    config(['broadcasting.connections.reverb.secret' => null]);
    $this->getJson('/api/app/v1/me', $headers)->assertOk()->assertJsonPath('desktopChannel', null);
    config(['broadcasting.connections.reverb.secret' => 'reverb-secret', 'broadcasting.default' => 'null']);
    $this->getJson('/api/app/v1/me', $headers)->assertOk()->assertJsonPath('desktopChannel', null);
});

it('refuses a request without a usable app token or protocol', function () {
    $this->getJson('/api/app/v1/me', ['X-Yak-Protocol' => '1'])->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');

    [$computerDevice, $computer] = phoneWithHeaders(isPhone: false);
    $this->getJson('/api/app/v1/me', $computer)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');

    [$device, $headers] = phoneWithHeaders(['user_id' => $computerDevice->user_id]);
    $this->getJson('/api/app/v1/me', ['X-Yak-Protocol' => '0'] + $headers)->assertStatus(426)->assertJsonPath('error', 'protocol_too_old');
    $device->update(['revoked_at' => now()]);
    $this->getJson('/api/app/v1/me', $headers)->assertUnauthorized()->assertJsonPath('error', 'device_revoked');
});
