<?php

use App\Models\Device;
use App\Models\Thread;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->withoutVite();
    $this->user = User::factory()->create();
});

it('lists only my active devices, newest first, with what each one is and holds', function (): void {
    $hidden = Thread::factory()->private()->create();
    $visible = Thread::factory()->create(['title' => 'Visible one']);
    $mac = Device::factory()->forUser($this->user)->mac()->create(['created_at' => now()->subDays(100), 'last_seen_at' => now()->subDays(91), 'last_teleport_thread_id' => $hidden->id, 'last_teleport_at' => now()]);
    $phone = Device::factory()->forUser($this->user)->phone()->create(['created_at' => now()->subDay(), 'model' => 'iPhone19,4', 'app_version' => '1.2.0', 'last_seen_at' => now(), 'last_teleport_thread_id' => $visible->id, 'last_teleport_at' => now()]);
    $computer = Device::factory()->forUser($this->user)->create();
    $owned = Thread::factory()->ownedByDevice($computer->id)->create(['title' => 'On my laptop']);
    Device::factory()->forUser($this->user)->revoked()->create();
    Device::factory()->create();

    $this->actingAs($this->user)->get(route('settings.devices'))
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Settings/Devices')
            ->has('installCommand')->has('loginCommand')->missing('devices')
            ->loadDeferredProps(fn (AssertableInertia $loaded) => $loaded
                ->has('devices', 3)
                ->where('devices.0.id', $computer->id)
                ->where('devices.0.owned_threads', [['id' => $owned->public_id, 'title' => 'On my laptop']])
                ->where('devices.1.id', $phone->id)
                ->where('devices.1.kind', 'phone')->where('devices.1.model', 'iPhone19,4')->where('devices.1.app_version', '1.2.0')->where('devices.1.arch', null)
                ->where('devices.1.is_stale', false)->where('devices.1.stale_days', null)
                ->where('devices.1.last_teleport.title', 'Visible one')->where('devices.1.last_teleport.thread_id', $visible->public_id)
                ->where('devices.2.id', $mac->id)
                ->where('devices.2.kind', 'mac')->where('devices.2.model', 'Mac16,1')->where('devices.2.os', '27.2')->where('devices.2.app_version', '1.0.0')
                ->where('devices.2.is_stale', true)->where('devices.2.stale_days', 91)
                ->where('devices.2.last_teleport', null)));
});

it('sends the Mac download address of the install only when it is https', function (?string $address, ?string $sent): void {
    config(['yak.mac_download_url' => $address]);

    $this->actingAs($this->user)->get(route('settings.devices'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('macDownloadUrl', $sent));
})->with([
    [null, null],
    ['https://downloads.example.test/Yak.dmg', 'https://downloads.example.test/Yak.dmg'],
    ['javascript:alert(1)', null],
    ['http://downloads.example.test/Yak.dmg', null],
]);

it('revokes only my own device that is still active', function (): void {
    $device = Device::factory()->forUser($this->user)->create();
    $others = Device::factory()->create();
    $revoked = Device::factory()->forUser($this->user)->revoked()->create();
    $this->actingAs($this->user);

    $this->delete(route('settings.devices.destroy', $others))->assertNotFound();
    $this->delete(route('settings.devices.destroy', $revoked))->assertNotFound();
    expect($others->fresh()->isRevoked())->toBeFalse();

    $this->delete(route('settings.devices.destroy', $device))->assertRedirect()->assertSessionHas('success', "Revoked {$device->name}.");
    expect($device->fresh()->isRevoked())->toBeTrue();
});
