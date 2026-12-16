<?php

use App\Models\Device;
use App\Models\User;

it('keeps only Macs that are not revoked and were used within a week', function () {
    $user = User::factory()->create();
    $live = Device::factory()->mac()->create(['user_id' => $user->id, 'last_seen_at' => now()->subDays(6)]);
    $new = Device::factory()->mac()->create(['user_id' => $user->id, 'last_seen_at' => null, 'created_at' => now()->subDay()]);
    Device::factory()->mac()->create(['user_id' => $user->id, 'last_seen_at' => now()->subDays(8)]);
    Device::factory()->mac()->create(['user_id' => $user->id, 'last_seen_at' => null, 'created_at' => now()->subDays(30)]);
    Device::factory()->mac()->create(['user_id' => $user->id, 'last_seen_at' => now(), 'revoked_at' => now()]);
    Device::factory()->create(['user_id' => $user->id, 'last_seen_at' => now()]);

    expect(Device::query()->liveMacs()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$live->id, $new->id])->sort()->values()->all());
    expect($user->hasMacDevice())->toBeTrue();
});

it('has no Mac device when every Mac sat unused', function () {
    $user = User::factory()->create();
    Device::factory()->mac()->create(['user_id' => $user->id, 'last_seen_at' => now()->subDays(8)]);

    expect($user->hasMacDevice())->toBeFalse();
});
