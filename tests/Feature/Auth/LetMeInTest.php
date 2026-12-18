<?php

use App\Models\User;

test('letmein returns 404 outside the local environment', function () {
    $this->get('/letmein')->assertNotFound();

    $this->assertGuest();
});

test('letmein logs in the first user in the local environment', function () {
    $this->app['env'] = 'local';

    $user = User::factory()->create();

    $this->get('/letmein')->assertRedirect(route('home'));

    $this->assertAuthenticatedAs($user);
});

test('letmein creates a user when none exist in the local environment', function () {
    $this->app['env'] = 'local';

    $this->get('/letmein')->assertRedirect(route('home'));

    $this->assertAuthenticated();
    expect(User::count())->toBe(1);
});

test('in the local environment a guest goes to the dev sign-in and comes back to the page they asked for', function () {
    $this->app['env'] = 'local';
    $user = User::factory()->create();

    $this->get('/')->assertRedirect(route('letmein'));
    $this->get('/settings/claude-accounts')->assertRedirect(route('letmein'));
    $this->get('/letmein')->assertRedirect('/settings/claude-accounts');

    $this->assertAuthenticatedAs($user);
});

test('outside the local environment a guest still goes to the login page', function () {
    $this->get('/settings/claude-accounts')->assertRedirect(route('login'));
    $this->get('/')->assertOk();
});
