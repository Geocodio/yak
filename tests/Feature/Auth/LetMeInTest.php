<?php

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Contracts\Http\Kernel;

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
    $this->get('/')->assertRedirect(route('login'));
});

test('in the local environment redirects keep the https scheme a preview proxy forwards', function () {
    $this->app['env'] = 'local';
    // The HTTP kernel sets the trusted proxies when it is built; the provider's boot runs after that in a real request.
    $this->app->make(Kernel::class);
    (new AppServiceProvider($this->app))->boot();

    $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
        ->get('/', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 't-demo.example.test'])
        ->assertRedirect('https://t-demo.example.test/letmein');
});
