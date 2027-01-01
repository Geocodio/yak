<?php

use App\Models\ActionRun;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\Push\PushEvent;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakePushEndpoint;

function browserSubscription(array $overrides = []): array
{
    return array_merge([
        'endpoint' => 'https://push.example.test/send/abc123',
        'keys' => ['p256dh' => 'BKey', 'auth' => 'authkey'],
        'contentEncoding' => 'aes128gcm',
        'label' => 'Laptop',
    ], $overrides);
}

beforeEach(function () {
    $this->user = User::factory()->create();
});

it('shows every event on, no devices of others, and the configured key and iOS support', function () {
    PushDevice::factory()->forUser(User::factory()->create())->create();
    config(['webpush.vapid.public_key' => null, 'yak.push.ios_supported' => true]);

    $this->actingAs($this->user)->get(route('settings.notifications'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Settings/Notifications', false)
            ->where('events', ['needs_you' => true, 'turn_finished' => true, 'stack_usage' => true, 'pull_request' => true, 'request_started' => true, 'mention' => true, 'decision' => true, 'review_for_you' => true, 'ready_to_merge' => true, 'merged' => true, 'collecting_dust' => true])
            ->where('devices', [])
            ->where('vapidPublicKey', null)
            ->where('isIosSupported', true));

    config(['webpush.vapid.public_key' => 'BKey123', 'yak.push.ios_supported' => false]);

    $this->get(route('settings.notifications'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('vapidPublicKey', 'BKey123')->where('isIosSupported', false));
});

it('stores the switches, both ways', function () {
    $all = array_fill_keys(array_column(PushEvent::cases(), 'value'), true);
    $off = ['turn_finished' => false, 'pull_request' => false, 'mention' => false, 'decision' => false];

    $this->actingAs($this->user)->put(route('settings.notifications.preferences'), [...$all, ...$off])->assertRedirect();
    $this->get(route('settings.notifications'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('events', [...$all, ...$off]));

    $this->put(route('settings.notifications.preferences'), $all)->assertRedirect();

    expect($this->user->fresh()->wantsPush(PushEvent::TurnFinished))->toBeTrue();
});

it('requires a boolean for every event', function () {
    $this->actingAs($this->user)
        ->put(route('settings.notifications.preferences'), ['needs_you' => 'maybe'])
        ->assertSessionHasErrors(array_column(PushEvent::cases(), 'value'));
});

it('lists my device rows and marks the one of this browser', function () {
    PushDevice::factory()->forUser($this->user)->create(['label' => 'Pixel', 'user_agent' => 'Agent', 'is_enabled' => false, 'endpoint' => 'https://push.example.test/mine']);
    PushDevice::factory()->forUser($this->user)->create(['last_used_at' => '2026-03-04 05:06:07', 'last_error' => 'Gone']);

    $this->actingAs($this->user)->get(route('settings.notifications', ['endpoint' => 'https://push.example.test/mine']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('devices', 2)
            ->has('devices.0', fn (AssertableInertia $device) => $device
                ->whereAll(['label' => 'Pixel', 'userAgent' => 'Agent', 'isEnabled' => false, 'lastUsedAt' => null, 'lastError' => null, 'isCurrent' => true])
                ->has('id'))
            ->where('devices.1.lastUsedAt', '2026-03-04T05:06:07+00:00')
            ->where('devices.1.lastError', 'Gone')
            ->where('devices.1.isCurrent', false));
});

it('redirects guests to login', function () {
    $this->get(route('settings.notifications'))->assertRedirect(route('login'));
});

it('stores a device once per endpoint', function () {
    $this->actingAs($this->user)->post(route('settings.notifications.devices.store'), browserSubscription())->assertRedirect();
    $this->post(route('settings.notifications.devices.store'), browserSubscription(['label' => 'Renamed']))->assertRedirect();

    expect(PushDevice::count())->toBe(1)
        ->and(PushDevice::first()->label)->toBe('Renamed')
        ->and(PushDevice::first()->subscribable_id)->toBe($this->user->id);
});

it('validates a device', function () {
    $this->actingAs($this->user)
        ->post(route('settings.notifications.devices.store'), browserSubscription(['endpoint' => 'http://insecure.test/x', 'keys' => [], 'contentEncoding' => 'nope']))
        ->assertSessionHasErrors(['endpoint', 'keys.p256dh', 'keys.auth', 'contentEncoding']);
});

it('turns a device off, which stops routing to it, and removes it', function () {
    $device = PushDevice::factory()->forUser($this->user)->create();
    $kept = PushDevice::factory()->forUser($this->user)->create();

    $this->actingAs($this->user)->patch(route('settings.notifications.devices.update', $device), ['isEnabled' => false])->assertRedirect();
    expect($device->fresh()->is_enabled)->toBeFalse()
        ->and($this->user->routeNotificationForWebPush()->pluck('id')->all())->toBe([$kept->id]);

    $this->delete(route('settings.notifications.devices.destroy', $device))->assertRedirect();
    expect(PushDevice::query()->pluck('id')->all())->toBe([$kept->id]);
});

it('hides the devices of other people, from admins too', function (string $method, string $route) {
    $device = PushDevice::factory()->forUser($this->user)->create();
    $admin = User::factory()->create();
    config(['claude-accounts.admin_user_ids' => [$admin->id]]);

    $this->actingAs($admin)->{$method}(route($route, $device), ['isEnabled' => false])->assertNotFound();

    expect($device->fresh()?->is_enabled)->toBeTrue()
        ->and(ActionRun::count())->toBe(0);
})->with([
    ['patch', 'settings.notifications.devices.update'],
    ['delete', 'settings.notifications.devices.destroy'],
    ['post', 'settings.notifications.devices.test'],
]);

it('sends an encrypted test notification and marks the device used', function () {
    $fake = FakePushEndpoint::install()->respondWith(201);
    $device = $fake->subscription($this->user);

    $this->actingAs($this->user)->post(route('settings.notifications.devices.test', $device))->assertRedirect();

    expect(ActionRun::query()->where('kind', "push.test:{$device->id}")->sole()->status)->toBe('done')
        ->and($fake->requests())->toHaveCount(1)
        ->and($device->fresh()->last_used_at)->not->toBeNull();
    $fake->assertSentTo($device->endpoint);
    $request = $fake->requests()[0];
    expect($request->getHeaderLine('Content-Encoding'))->toBe('aes128gcm')
        ->and($request->getHeaderLine('Authorization'))->toStartWith('vapid ')
        ->and((string) $request->getBody())->not->toContain('Yak test');
});

it('fails the test run when the push service refuses, and removes a device that is gone', function (int $status, bool $remains) {
    $fake = FakePushEndpoint::install()->respondWith($status);
    $device = $fake->subscription($this->user);

    $this->actingAs($this->user)->post(route('settings.notifications.devices.test', $device))->assertRedirect();

    expect(ActionRun::query()->where('kind', "push.test:{$device->id}")->sole()->status)->toBe('failed')
        ->and($device->fresh() !== null)->toBe($remains)
        ->and(PushDevice::query()->whereNotNull('last_error')->count())->toBe($remains ? 1 : 0);
})->with(['gone' => [410, false], 'server error' => [500, true]]);
