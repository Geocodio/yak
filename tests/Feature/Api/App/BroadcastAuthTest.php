<?php

use App\Enums\DeviceKind;
use App\Enums\RepositoryPermission;
use App\Models\Device;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContractFixture;

const BROADCAST_AUTH_PATH = '/api/app/v1/broadcasting/auth';

beforeEach(function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    Broadcast::purge();
    require base_path('routes/channels.php');
});

/** Signs a socket for one channel with the device's headers. */
function signChannel(string $channel, array $headers): TestResponse
{
    return test()->postJson(BROADCAST_AUTH_PATH, ['socket_id' => '1234.5678', 'channel_name' => $channel], $headers);
}

function expectedSignature(string $channel): string
{
    return 'test-key:' . hash_hmac('sha256', "1234.5678:{$channel}", 'test-secret');
}

const THREAD_CHANNEL_PREFIXES = ['private-thread.', 'presence-thread-presence.', 'presence-thread-viewing.'];

it('signs the thread channels for the owner and a share recipient', function () {
    $owner = User::factory()->create(['name' => 'Test person']);
    $thread = privateThreadOf($owner);
    $headers = phoneHeadersFor($owner);
    $channel = 'private-thread.' . $thread->public_id;

    $private = signChannel($channel, $headers)->assertOk();
    expect($private->json('auth'))->toBe(expectedSignature($channel));
    ContractFixture::assertMatches('app', 'broadcasting-auth-private', $private->json(), ['auth']);

    $presence = signChannel('presence-thread-presence.' . $thread->public_id, $headers)->assertOk();
    expect(json_decode($presence->json('channel_data'), true))->toBe(['user_id' => (string) $owner->id, 'user_info' => ['id' => $owner->id, 'name' => 'Test person', 'firstName' => 'Test', 'initials' => $owner->initials(), 'avatarUrl' => $owner->avatar_url, 'colour' => null]])
        ->and($presence->getContent())->not->toContain($owner->email);
    ContractFixture::assertMatches('app', 'broadcasting-auth-presence', $presence->json(), ['auth', 'channel_data']);

    $recipient = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $recipient->id]);
    $recipientHeaders = phoneHeadersFor($recipient);

    foreach (THREAD_CHANNEL_PREFIXES as $prefix) {
        signChannel($prefix . $thread->public_id, $recipientHeaders)->assertOk()->assertJsonStructure(['auth']);
    }
});

it('refuses hidden, closed off and missing threads alike on every thread channel', function () {
    askGitHubWhoOpensRepositories();
    [$owner, $outsider] = User::factory()->count(2)->create()->all();
    letOpen(Repository::factory()->create(['slug' => 'example/secret', 'github_full_name' => 'example/secret']), RepositoryPermission::Write, $owner);
    letOpen(Repository::factory()->create(['slug' => 'example/open', 'github_full_name' => 'example/open']), RepositoryPermission::Write, $owner, $outsider);
    $hidden = privateThreadOf($owner, ['repo' => 'example/open']);
    $closedOff = Thread::factory()->create(['repo' => 'example/secret', 'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
    $headers = phoneHeadersFor($outsider);

    foreach (THREAD_CHANNEL_PREFIXES as $prefix) {
        $missing = signChannel($prefix . 'zzzzzzzz', $headers)->assertForbidden()->assertJsonPath('error', 'forbidden')->json();

        foreach ([$hidden, $closedOff] as $thread) {
            signChannel($prefix . $thread->public_id, $headers)->assertForbidden()->assertExactJson($missing);
        }
    }
});

it('signs the desktop channel for that Mac only', function () {
    [$mac, $headers] = macWithHeaders();
    $channel = 'private-desktop.' . $mac->id;

    $response = signChannel($channel, $headers)->assertOk();
    expect($response->json('auth'))->toBe(expectedSignature($channel));
    ContractFixture::assertMatches('app', 'broadcasting-auth-desktop', $response->json(), ['auth']);

    [$second] = macWithHeaders(['user_id' => $mac->user_id]);
    [$someoneElses] = macWithHeaders(['user_id' => User::factory()->create()->id]);

    foreach ([$second, $someoneElses] as $other) {
        signChannel('private-desktop.' . $other->id, $headers)->assertForbidden()->assertJsonPath('error', 'forbidden')->assertJsonMissingPath('auth');
    }

    signChannel($channel, phoneHeadersFor($mac->user))->assertForbidden()->assertJsonPath('error', 'wrong_device_kind')->assertJsonMissingPath('auth');

    $mac->update(['revoked_at' => now()]);
    signChannel($channel, $headers)->assertUnauthorized()->assertJsonMissingPath('auth');
});

it('opens a desktop channel only to that Mac, while it is paired and belongs to the person', function () {
    $user = User::factory()->create();
    $mac = Device::factory()->mac()->create(['user_id' => $user->id]);
    $rule = Broadcast::driver()->getChannels()['desktop.{deviceId}'];
    $opens = function (?Device $device, User $person) use ($rule, $mac): bool {
        request()->attributes->set('device', $device);

        return $rule($person, (string) $mac->id);
    };
    $phone = (clone $mac)->forceFill(['kind' => DeviceKind::Phone]);
    $removed = (clone $mac)->forceFill(['revoked_at' => now()]);

    expect([$opens($mac, $user), $opens($phone, $user), $opens($removed, $user), $opens($mac, User::factory()->create()), $opens(null, $user)])
        ->toBe([true, false, false, false, false]);
});

it('refuses the desktop channel to a browser session', function () {
    $user = User::factory()->create();
    $mac = Device::factory()->mac()->create(['user_id' => $user->id]);

    $this->actingAs($user)->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-desktop.' . $mac->id])
        ->assertForbidden();
});

it('answers unavailable without Reverb, its key or its secret, and refuses a bad body', function () {
    $headers = phoneHeadersFor(User::factory()->create());

    signChannel('private-App.User.1', $headers)->assertUnprocessable()->assertJsonPath('error', 'validation_failed');

    foreach (['broadcasting.default' => 'null', 'broadcasting.connections.reverb.key' => null, 'broadcasting.connections.reverb.secret' => null] as $key => $value) {
        $before = config($key);
        config([$key => $value]);

        signChannel('private-thread.abcd1234', $headers)->assertStatus(503)
            ->assertExactJson(['error' => 'unavailable', 'message' => 'Live updates are off on this Yak. The app refreshes by polling.']);

        config([$key => $before]);
    }
});
