<?php

use App\Models\Device;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;

const SAFARI_ON_MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';

beforeEach(function (): void {
    $this->withoutVite()->withHeader('User-Agent', SAFARI_ON_MAC);
    $this->user = User::factory()->create();
});

it('offers to open a full page load in the Mac app, in a Mac browser only', function (): void {
    Device::factory()->mac()->for($this->user)->create(['last_seen_at' => now()]);
    $this->actingAs($this->user);

    $this->get('/settings/devices')->assertInertia(fn (AssertableInertia $page) => $page->where('hasMacApp', true));

    foreach ([SAFARI_ON_MAC . ' YakDesktop/1.0', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36'] as $userAgent) {
        Inertia::flushShared();
        $this->withHeader('User-Agent', $userAgent)->get('/settings/devices')->assertInertia(fn (AssertableInertia $page) => $page->missing('hasMacApp'));
    }

    Inertia::flushShared();
    $this->withHeader('User-Agent', SAFARI_ON_MAC);
    $version = $this->get('/settings/devices', ['X-Inertia' => 'true'])->headers->get('X-Inertia-Version');
    $props = $this->get('/settings/devices', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])->assertOk()->json('props');

    expect($props)->toHaveKey('auth')->not->toHaveKey('hasMacApp');
});

it('leaves the offer out for a person without a live Mac', function (?string $state): void {
    if ($state !== null) {
        Device::factory()->mac()->for($this->user)->create($state === 'revoked'
            ? ['revoked_at' => now()]
            : ['last_seen_at' => now()->subDays(Device::LIVE_MAC_WINDOW_DAYS + 1)]);
    }

    $this->actingAs($this->user)->get('/settings/devices')
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('hasMacApp'));
})->with(['no device' => null, 'a revoked Mac' => 'revoked', 'a Mac unused for weeks' => 'stale']);
