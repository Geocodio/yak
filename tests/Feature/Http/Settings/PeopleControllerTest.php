<?php

use App\Models\ClaudeAccount;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config(['inertia.testing.ensure_pages_exist' => false]);
});

it('forbids members on both routes', function () {
    $member = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($member);

    $this->get('/settings/people')->assertForbidden();
    $this->patch("/settings/people/{$other->id}", ['role' => 'admin'])->assertForbidden();
    expect($other->fresh()->is_admin)->toBeFalse();
});

it('lists every person by name for an admin and says which roles are locked', function () {
    $admin = User::factory()->admin()->create(['name' => 'Mia']);
    $listed = User::factory()->create(['name' => 'Zed Young', 'email' => 'zed@example.com']);
    User::factory()->create(['name' => 'Abe']);
    config(['claude-accounts.admin_user_ids' => [$listed->id]]);

    $this->actingAs($admin)->get('/settings/people')->assertInertia(fn (Assert $page) => $page
        ->component('Settings/People')
        ->has('people', 3)
        ->where('people.0.name', 'Abe')
        ->where('people.0.role', 'member')
        ->where('people.0.isLocked', false)
        ->where('people.0.lockReason', null)
        ->where('people.1.isYou', true)
        ->where('people.1.isLocked', true)
        ->where('people.1.lockReason', 'You cannot change your own role')
        ->where('people.2', [
            'id' => $listed->id, 'name' => 'Zed Young', 'email' => 'zed@example.com', 'initials' => 'ZY',
            'joinedAt' => now()->toIso8601String(), 'role' => 'admin', 'isYou' => false, 'isLocked' => true,
            'lockReason' => 'Set in server config',
        ]));
});

it('promotes and demotes another person, and a demoted one loses the fallback account', function () {
    $this->actingAs(User::factory()->admin()->create());
    $target = User::factory()->create(['name' => 'Abe']);

    $this->patch("/settings/people/{$target->id}", ['role' => 'admin'])
        ->assertRedirect()
        ->assertSessionHas('success', 'Made Abe an admin.');
    expect($target->fresh()->is_admin)->toBeTrue();

    $fallback = ClaudeAccount::factory()->for($target, 'owner')->create(['is_fallback' => true]);

    $this->patch("/settings/people/{$target->id}", ['role' => 'member'])
        ->assertSessionHas('success', 'Abe is now a member.');
    expect($target->fresh()->is_admin)->toBeFalse()->and($fallback->fresh()->is_fallback)->toBeFalse();
});

it('refuses an unknown role, the own role and a role set in the server config', function () {
    $admin = User::factory()->admin()->create();
    $listed = User::factory()->create();
    $target = User::factory()->create();
    config(['claude-accounts.admin_user_ids' => [$listed->id]]);
    $this->actingAs($admin);

    $this->patch("/settings/people/{$target->id}", ['role' => 'owner'])->assertSessionHasErrors('role');
    $this->patch("/settings/people/{$target->id}", [])->assertSessionHasErrors('role');
    $this->patch("/settings/people/{$admin->id}", ['role' => 'member'])->assertSessionHasErrors(['role' => 'You cannot change your own role.']);
    $this->patch("/settings/people/{$listed->id}", ['role' => 'member'])->assertSessionHasErrors(['role' => 'This role is set in the server config.']);

    expect($admin->fresh()->is_admin)->toBeTrue()->and($target->fresh()->is_admin)->toBeFalse();
});
