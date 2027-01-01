<?php

use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    $this->user = User::factory()->create();
});

it('lists the active repositories with their setup state and only the accounts the person can use', function () {
    Repository::factory()->create(['slug' => 'acme/ready']);
    Repository::factory()->pendingSetup()->create(['slug' => 'acme/pending']);
    Repository::factory()->pendingSetup()->create(['slug' => 'acme/failed', 'setup_status' => 'failed']);
    Repository::factory()->inactive()->create(['slug' => 'acme/old']);
    $own = ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->user->id, 'validated_at' => now()]);
    ClaudeAccount::factory()->create(['validated_at' => now()]);
    ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id, 'name' => 'validation-abc']);

    $this->actingAs($this->user)->get(route('threads.new'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Threads/New')
        ->where('repos', fn ($repos) => collect($repos)->pluck('setupStatus', 'slug')->all() === ['acme/failed' => 'failed', 'acme/pending' => 'pending', 'acme/ready' => 'ready'])
        ->where('repos.0.setupStep', null)
        ->where('defaultRepo', null)
        ->where('defaultVisibility', 'team')
        ->where('lastPicks', null)
        ->has('picker.accounts', 1)
        ->where('picker.accounts.0.id', $own->id)
        ->has('picker.defaultsByRepo')
        ->has('picker.models')
        ->where('follows', null)
        ->where('emailToYakAddress', null));
});

it('preselects the default repository, or the only one', function (bool $hasDefault) {
    Repository::factory()->create(['slug' => 'acme/alpha']);
    if ($hasDefault) {
        Repository::factory()->default()->create(['slug' => 'acme/zulu']);
    }

    $this->actingAs($this->user)->getJson(route('threads.new.form'))
        ->assertJsonPath('defaultRepo', $hasDefault ? 'acme/zulu' : 'acme/alpha')
        ->assertJsonPath('repos.0.slug', $hasDefault ? 'acme/zulu' : 'acme/alpha')
        ->assertJsonCount($hasDefault ? 2 : 1, 'repos');
})->with(['a default' => [true], 'one repository' => [false]]);

it('gives the dialog the last picks and the default visibility of the person', function () {
    $this->user->forceFill(['default_thread_visibility' => 'private', 'last_thread_picks' => ['repo' => 'acme/app', 'repositories' => [['repo' => 'acme/lib', 'role' => 'context']], 'account' => 7]])->save();

    $this->actingAs($this->user)->getJson(route('threads.new.form'))
        ->assertJsonPath('defaultVisibility', 'private')
        ->assertJsonPath('lastPicks', ['repo' => 'acme/app', 'repositories' => [['repo' => 'acme/lib', 'role' => 'context']]])
        ->assertJsonPath('hasLinear', false);
});

it('passes the email address for new tasks while the email channel is on', function () {
    config()->set('yak.channels.email', ['webhook_password' => 'secret', 'inbound_address' => 'yak@example.test']);

    $this->actingAs($this->user)->get(route('threads.new'))->assertInertia(fn (Assert $page) => $page->where('emailToYakAddress', 'yak@example.test'));
});

it('offers a follow-up only for a closed thread the person can see', function (string $kind, bool $isOffered) {
    $thread = match ($kind) {
        'closed' => Thread::factory()->closed()->create(['title' => 'Old work']),
        'open' => Thread::factory()->create(),
        'hidden' => Thread::factory()->private()->closed()->create(),
    };

    $this->actingAs($this->user)->get(route('threads.new', ['follows' => $thread->public_id]))->assertInertia(fn (Assert $page) => $page
        ->where('follows', $isOffered ? ['id' => $thread->public_id, 'title' => 'Old work', 'isPrivate' => false] : null));
})->with([
    'closed' => ['closed', true],
    'open' => ['open', false],
    'private of somebody else' => ['hidden', false],
]);
