<?php

use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('a guest is sent to the login page, also from the desktop app, and keeps the page they wanted', function () {
    $this->get('/settings/claude-accounts')->assertRedirect(route('login'));

    $this->get('/')->assertRedirect(route('login'))->assertSessionHas('url.intended', url('/settings/claude-accounts'));
    $this->withHeader('User-Agent', 'Mozilla/5.0 YakDesktop/1.0.0')->get('/')->assertRedirect(route('login'));
});

test('a new person sees the welcome page with an empty checklist, and it is done step by step', function () {
    $this->actingAs(User::factory()->create());
    User::factory()->create(['created_at' => '2025-06-12 08:00:00']);
    Thread::factory()->private()->create();

    $this->get('/')->assertInertia(fn (Assert $page) => $page
        ->component('Home/Welcome')
        ->where('welcome.hasRepository', false)
        ->where('welcome.hasClaudeAccount', false)
        ->where('welcome.installedOn', '2025-06-12')
        ->where('repos', []));

    Repository::factory()->create(['is_active' => true]);
    ClaudeAccount::factory()->system()->create(['validated_at' => now()]);
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@example.test']);

    $this->get('/')->assertInertia(fn (Assert $page) => $page
        ->where('welcome.hasRepository', true)
        ->where('welcome.hasClaudeAccount', true)
        ->where('welcome.hasChannel', true));
});

test('home stays on the start screen when threads exist, also in the desktop app', function () {
    $this->actingAs(User::factory()->create());
    Thread::factory()->create(['last_activity_at' => now()]);
    Thread::factory()->create(['last_activity_at' => null]);

    $this->withHeader('User-Agent', 'Mozilla/5.0 YakDesktop/1.0.0')->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Home/Welcome'));
});
