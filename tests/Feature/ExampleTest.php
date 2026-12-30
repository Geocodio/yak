<?php

use App\Models\User;

test('guests who open the homepage see the login page', function () {
    $response = $this->followingRedirects()->get(route('home'));

    $response->assertOk();
    $response->assertSee('Continue with Google');
});

test('authenticated users with no threads see the welcome page at the homepage', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('home'));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page->component('Home/Welcome'));
});
