<?php

use App\Models\User;
use App\Services\Devices\DeviceFlow;

test('a person approves a computer from the browser', function () {
    $this->actingAs(User::factory()->create());
    $flow = app(DeviceFlow::class);
    ['device_code' => $deviceCode, 'authorization' => $authorization] = $flow->start(['name' => 'work-mac', 'os' => 'darwin', 'arch' => 'arm64', 'cli_version' => '0.4.2'], null);

    visit('/device?code=' . $authorization->user_code)
        ->assertSeeIn('[data-testid="device-code"]', $authorization->user_code)
        ->click('[data-testid="device-approve"]')
        ->assertSee('Computer connected')
        ->assertSee('See your computers')
        ->assertSee('What to try first')
        ->assertNoJavaScriptErrors();

    expect($flow->poll($deviceCode)['token'])->toStartWith('yakdev_');
});
