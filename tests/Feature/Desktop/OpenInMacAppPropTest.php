<?php

use App\Models\Device;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

const SAFARI_ON_MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';

beforeEach(fn () => $this->withoutVite()->withHeader('User-Agent', SAFARI_ON_MAC));

it('tells a browser page of a person with the Mac app that it may offer to open there', function () {
    $user = User::factory()->create();
    Device::factory()->mac()->for($user)->create(['last_seen_at' => now()]);

    $this->actingAs($user)->get('/settings/devices')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('hasMacApp', true));
});

it('leaves the offer out for a person without a live Mac', function (?string $state) {
    $user = User::factory()->create();

    if ($state === 'revoked') {
        Device::factory()->mac()->for($user)->create(['revoked_at' => now()]);
    }

    if ($state === 'stale') {
        Device::factory()->mac()->for($user)->create(['last_seen_at' => now()->subDays(Device::LIVE_MAC_WINDOW_DAYS + 1)]);
    }

    $this->actingAs($user)->get('/settings/devices')
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('hasMacApp'));
})->with(['no device' => null, 'a revoked Mac' => 'revoked', 'a Mac unused for weeks' => 'stale']);

it('leaves the offer out of an Inertia visit', function () {
    $user = User::factory()->create();
    Device::factory()->mac()->for($user)->create(['last_seen_at' => now()]);
    $version = $this->actingAs($user)->get('/settings/devices', ['X-Inertia' => 'true'])->headers->get('X-Inertia-Version');

    $props = $this->actingAs($user)->get('/settings/devices', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])->assertOk()->json('props');

    expect($props)->toHaveKey('auth')->not->toHaveKey('hasMacApp');
});

it('leaves the offer out of the Mac app window and of a browser on another computer', function (string $userAgent) {
    $user = User::factory()->create();
    Device::factory()->mac()->for($user)->create(['last_seen_at' => now()]);

    $this->actingAs($user)->withHeader('User-Agent', $userAgent)->get('/settings/devices')
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('hasMacApp'));
})->with([
    'the Mac app' => SAFARI_ON_MAC . ' YakDesktop/1.0',
    'Windows' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36',
]);
