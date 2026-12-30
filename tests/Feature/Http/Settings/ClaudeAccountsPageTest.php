<?php

use App\Enums\ThreadSandboxState;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Support\Docs;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

it('gives a member their own and the shared accounts, deferred, by name and without secrets', function () {
    $mine = ClaudeAccount::factory()->for($this->user, 'owner')->create(['name' => 'B', 'validated_at' => now()]);
    $earlier = ClaudeAccount::factory()->for($this->user, 'owner')->create(['name' => 'A', 'validated_at' => now()]);
    ClaudeAccount::factory()->for($this->user, 'owner')->create(['name' => 'never checked', 'validated_at' => null]);
    ClaudeAccount::factory()->create(['validated_at' => now()]);
    $shared = ClaudeAccount::factory()->system()->create(['validated_at' => now()]);

    $this->get(route('settings.claude-accounts'))->assertInertia(fn (Assert $page) => $page
        ->component('Settings/ClaudeAccounts')
        ->where('canManageYakAccounts', false)
        ->where('awakeShare', null)
        ->where('models', app(ClaudeModelCatalog::class)->families())
        ->where('docsUrl', Docs::url('accounts'))
        ->missing('accounts')
        ->missing('yakAccounts')
        ->missing('routing')
        ->missing('conversation')
        ->loadDeferredProps('accounts', fn (Assert $reload) => $reload
            ->has('accounts', 2)
            ->where('accounts.0.id', $earlier->id)
            ->where('accounts.1.id', $mine->id)
            ->missing('accounts.0.secret')
            ->has('yakAccounts', 1)
            ->where('yakAccounts.0.id', $shared->id)
            ->where('yakAccounts.0.isSystem', true)
            ->where('routing.canRouteTeamWork', false)));
});

it('sends the conversation account only while Ask Yak is on', function () {
    config(['yak.ask.enabled' => true]);

    $this->get(route('settings.claude-accounts'))->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps('accounts', fn (Assert $reload) => $reload->where('conversation', ['pickedAccountId' => null, 'accountId' => null])));
});

it('shows admins how many sandboxes each person keeps awake, as counts only', function () {
    config(['claude-accounts.admin_user_ids' => [$this->user->id], 'yak.threads.person_awake_cap' => 3]);
    $other = User::factory()->create();
    Thread::factory()->private($other)->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-a']);
    $root = Thread::factory()->create(['owner_user_id' => $other->id, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-b']);
    Thread::factory()->paused()->create(['owner_user_id' => $other->id]);
    // A sub-thread counts for the owner of its stack, and a shared container counts once.
    Thread::factory()->create(['owner_user_id' => $this->user->id, 'root_thread_id' => $root->id, 'sandbox_state' => ThreadSandboxState::Starting, 'sandbox_container' => 'yak-thread-c']);
    Thread::factory()->create(['owner_user_id' => $other->id, 'root_thread_id' => $root->id, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-b']);
    Thread::factory()->stopped()->create(['owner_user_id' => $other->id]);
    Thread::factory()->create(['owner_user_id' => $this->user->id, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-d']);

    $this->get(route('settings.claude-accounts'))->assertInertia(fn (Assert $page) => $page
        ->where('canManageYakAccounts', true)
        ->where('awakeShare', [
            ['name' => $other->name, 'awake' => 4, 'cap' => 3],
            ['name' => $this->user->name, 'awake' => 1, 'cap' => 3],
        ]));
});
