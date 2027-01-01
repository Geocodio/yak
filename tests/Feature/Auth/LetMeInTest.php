<?php

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Contracts\Http\Kernel;

it('does not exist outside the local environment', function (string $environment, bool $endToEnd): void {
    $this->app['env'] = $environment;
    config(['yak.e2e.enabled' => $endToEnd]);
    User::factory()->create();

    $this->get('/letmein')->assertNotFound();

    $this->assertGuest();
})->with([
    'testing' => ['testing', false],
    'staging' => ['staging', false],
    'production' => ['production', false],
    'production with the end-to-end switch' => ['production', true],
]);

it('signs in the first person and returns a guest to the page they asked for', function (): void {
    $this->app['env'] = 'local';
    [$first] = User::factory()->count(2)->create();

    $this->get('/')->assertRedirect(route('letmein'));
    $this->get('/settings/claude-accounts')->assertRedirect(route('letmein'));
    $this->get('/letmein')->assertRedirect('/settings/claude-accounts');

    $this->assertAuthenticatedAs($first);
    expect(User::query()->count())->toBe(2);
});

it('creates a person when there is none', function (): void {
    $this->app['env'] = 'local';

    $this->get('/letmein')->assertRedirect(route('home'));

    $this->assertAuthenticatedAs(User::query()->sole());
});

it('trusts the forwarded scheme and host of any proxy only in the local environment', function (string $environment, string $target): void {
    $this->app['env'] = $environment;
    // The HTTP kernel sets the trusted proxies when it is built; the provider's boot runs after that in a real request.
    $this->app->make(Kernel::class);
    (new AppServiceProvider($this->app))->boot();

    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
        ->get('/', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 't-demo.example.test'])
        ->assertRedirect($target);
})->with([
    'local' => ['local', 'https://t-demo.example.test/letmein'],
    'production' => ['production', 'http://localhost/login'],
]);
