<?php

use App\Models\User;

it('shows guests the login page and a person without threads the welcome page', function () {
    $this->followingRedirects()->get(route('home'))->assertOk()->assertSee('Continue with Google');

    $this->actingAs(User::factory()->create())->get(route('home'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Home/Welcome'));
});
