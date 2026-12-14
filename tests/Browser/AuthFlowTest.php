<?php

use App\Models\Thread;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

test('full auth flow: redirect to login then oauth then thread log', function () {
    config(['services.google.allowed_domains' => 'example.com']);

    $socialiteUser = new SocialiteUser;
    $socialiteUser->map([
        'id' => '789',
        'name' => 'Test User',
        'email' => 'test@example.com',
    ]);

    Socialite::fake('google', $socialiteUser);

    $this->get(route('tasks'))->assertRedirect(route('login'));

    $this->get(route('auth.google.callback'));
    $this->assertAuthenticated();

    Thread::factory()->create(['title' => 'Post-login task']);

    $page = visit('/threads/log');

    $page->assertSee('Post-login task');
});
