<?php

use App\Models\User;

it('sends a guest to the login page outside the local environment', function (string $path): void {
    $this->get($path)->assertRedirect(route('login'));
})->with(['/', '/tasks', '/threads/log', '/settings/claude-accounts']);

it('sends an Inertia visit without a session to a full visit of the same address', function (): void {
    $this->get('/tasks?tab=log', ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', url('/tasks?tab=log'));

    // Only a visit can be repeated as a full page load; a form post keeps the redirect.
    $this->post(route('repos.store'), [], ['X-Inertia' => 'true'])->assertRedirect(route('login'));
});

it('logs out with a redirect, or without one when the page sends it itself', function (string $method, int $status): void {
    $this->actingAs(User::factory()->create());

    $response = $this->{$method}(route('logout'))->assertStatus($status);

    $this->assertGuest();
    expect($response->headers->get('Location'))->toBe($status === 302 ? route('home') : null);
})->with([
    'form' => ['post', 302],
    'script' => ['postJson', 204],
]);
