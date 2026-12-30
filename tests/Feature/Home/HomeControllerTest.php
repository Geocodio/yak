<?php

use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('a guest is sent to the login page', function () {
    $this->get('/')->assertRedirect(route('login'));
});

test('a guest who opened a page still lands on it after a visit to the homepage', function () {
    $this->get('/settings/claude-accounts')->assertRedirect(route('login'));

    $this->get('/')->assertSessionHas('url.intended', url('/settings/claude-accounts'));
});

test('a guest in the desktop app is sent to the login page', function () {
    $this->withHeader('User-Agent', 'Mozilla/5.0 AppleWebKit Chrome/140 Electron/45 YakDesktop/1.0.0')
        ->get('/')
        ->assertRedirect(route('login'));
});

test('a signed-in person in the desktop app still sees the welcome page', function () {
    $this->actingAs(User::factory()->create());

    $this->withHeader('User-Agent', 'Mozilla/5.0 YakDesktop/1.0.0')
        ->get('/')
        ->assertInertia(fn (Assert $page) => $page->component('Home/Welcome'));
});

test('a person with no visible threads sees the welcome page with an empty checklist', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Home/Welcome')
            ->where('welcome.hasRepository', false)
            ->where('welcome.hasClaudeAccount', false)
            ->where('repos', []));
});

test('a private thread owned by someone else does not count', function () {
    $this->actingAs(User::factory()->create());
    Thread::factory()->private()->create();

    $this->get('/')->assertInertia(fn (Assert $page) => $page->component('Home/Welcome'));
});

test('home stays on the start screen when threads exist', function () {
    $this->actingAs(User::factory()->create());
    Thread::factory()->create(['last_activity_at' => now()->subDay()]);
    Thread::factory()->create(['last_activity_at' => now()]);

    $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Home/Welcome'));
});

test('a thread without activity does not redirect away from home either', function () {
    $this->actingAs(User::factory()->create());
    Thread::factory()->create(['last_activity_at' => null, 'created_at' => now()->subDay()]);

    $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Home/Welcome'));
});

test('the checklist marks the repository and the Claude account done', function () {
    $this->actingAs(User::factory()->create());
    Repository::factory()->create(['is_active' => true]);
    ClaudeAccount::factory()->system()->create(['validated_at' => now()]);

    $this->get('/')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Home/Welcome')
            ->where('welcome.hasRepository', true)
            ->where('welcome.hasClaudeAccount', true));
});

test('the checklist counts an enabled channel', function () {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@example.test']);
    $this->actingAs(User::factory()->create());

    $this->get('/')->assertInertia(fn (Assert $page) => $page->where('welcome.hasChannel', true));
});
