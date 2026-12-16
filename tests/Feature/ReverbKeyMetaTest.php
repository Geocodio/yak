<?php

use App\Models\User;

it('hands the browser the Reverb app key when broadcasting runs on Reverb', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'public-app-key']);

    $this->actingAs(User::factory()->create())
        ->get(route('threads.new'))
        ->assertOk()
        ->assertSee('<meta name="yak-reverb-key" content="public-app-key">', false);
});

it('leaves the Reverb key out when broadcasting does not run on Reverb', function () {
    config(['broadcasting.default' => 'null', 'broadcasting.connections.reverb.key' => 'public-app-key']);

    $this->actingAs(User::factory()->create())
        ->get(route('threads.new'))
        ->assertOk()
        ->assertDontSee('yak-reverb-key', false);
});
