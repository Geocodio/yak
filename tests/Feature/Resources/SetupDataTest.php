<?php

use App\Http\Resources\SetupData;
use App\Models\Device;
use App\Models\User;

it('counts only a computer as a device with the CLI', function () {
    $user = User::factory()->create();
    Device::factory()->phone()->create(['user_id' => $user->id]);
    Device::factory()->mac()->create(['user_id' => $user->id]);

    expect(SetupData::for($user))->hasDevice->toBeFalse()->latestDeviceName->toBeNull();

    Device::factory()->create(['user_id' => $user->id, 'name' => 'Work laptop']);

    expect(SetupData::for($user))->hasDevice->toBeTrue()->latestDeviceName->toBe('Work laptop');
});
