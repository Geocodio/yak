<?php

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\ConnectionAccess;
use App\Enums\ThreadVisibility;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->person = User::factory()->create();
    $this->account = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
});

function startThreadAs(User $person, ClaudeAccount $account, array $extra = []): Thread
{
    test()->actingAs($person)->post(route('threads.store'), ['repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Try another cache', 'claude_account_id' => $account->id, ...$extra])->assertRedirect();

    return Thread::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
}

it('saves the default from the profile settings and shows it there and in the composer', function () {
    expect($this->person->default_thread_visibility)->toBe(ThreadVisibility::Team);

    $this->actingAs($this->person)->patch(route('profile.default-thread-visibility.update'), ['defaultThreadVisibility' => 'private'])->assertRedirect(route('profile.edit'));

    expect($this->person->fresh()->default_thread_visibility)->toBe(ThreadVisibility::Private);
    $this->actingAs($this->person)->get(route('profile.edit'))->assertInertia(fn ($page) => $page->where('profile.defaultThreadVisibility', 'private'));
    $this->actingAs($this->person)->get(route('threads.new'))->assertInertia(fn ($page) => $page->where('defaultVisibility', 'private'));
});

it('refuses a default that is not a visibility', function () {
    $this->actingAs($this->person)->patch(route('profile.default-thread-visibility.update'), ['defaultThreadVisibility' => 'everyone'])->assertSessionHasErrors('defaultThreadVisibility');
});

it('starts a thread with the default when nothing is picked, and with the pick otherwise', function (string $default, ?string $picked, ThreadVisibility $expected) {
    $this->person->update(['default_thread_visibility' => $default]);

    $thread = startThreadAs($this->person, $this->account, $picked === null ? [] : ['visibility' => $picked]);

    expect($thread->visibility)->toBe($expected)->and($thread->owner_user_id)->toBe($this->person->id);
})->with([
    'team default' => ['team', null, ThreadVisibility::Team],
    'private default' => ['private', null, ThreadVisibility::Private],
    'picked private' => ['team', 'private', ThreadVisibility::Private],
    'picked team' => ['private', 'team', ThreadVisibility::Team],
]);

it('lets a thread made private by choice publish without asking the owner', function () {
    $thread = startThreadAs($this->person, $this->account, ['visibility' => 'private']);

    expect(ThreadPublishGuard::waitsForOwner($thread))->toBeFalse()
        ->and(ThreadPublishGuard::publish($thread, fn () => null))->toBeTrue();
});

it('asks the owner again once a sensitive connection is used in a thread made private by choice', function () {
    $thread = startThreadAs($this->person, $this->account, ['visibility' => 'private']);
    $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Everyone]);

    expect(app(ConnectionSensitivity::class)->guard($thread, $connection, $this->person))->toBeNull();

    expect(ThreadPublishGuard::waitsForOwner($thread->fresh()))->toBeTrue();
});

it('keeps a follow-up of a private thread private, and it waits for the owner when the thread it follows does', function (bool $wasConfirmed) {
    $old = Thread::factory()->closed()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->person->id, 'publish_acknowledged_at' => $wasConfirmed ? now() : null]);

    $thread = startThreadAs($this->person, $this->account, ['follows' => $old->public_id, 'visibility' => 'team']);

    expect($thread->visibility)->toBe(ThreadVisibility::Private)
        ->and(ThreadPublishGuard::waitsForOwner($thread))->toBe(! $wasConfirmed);
})->with(['confirmed' => [true], 'waiting' => [false]]);

it('starts a thread from the app with the default', function () {
    $this->person->update(['default_thread_visibility' => 'private']);
    $resolver = Mockery::mock(ClaudeAccountResolver::class);
    $resolver->shouldReceive('forNewThread')->andReturn(new ResolvedAccount($this->account, 'sonnet'));
    app()->instance(ClaudeAccountResolver::class, $resolver);

    $this->postJson('/api/app/v1/threads', ['repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Retry uploads', 'send_key' => '5f0c2d1e-3b4a-4c5d-8e6f-7a8b9c0d1e2f'], phoneHeadersFor($this->person) + ['Accept' => 'application/json'])->assertCreated();

    $thread = Thread::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
    expect($thread->visibility)->toBe(ThreadVisibility::Private)->and(ThreadPublishGuard::waitsForOwner($thread))->toBeFalse();
});

it('remembers the repositories, account and visibility of the last thread for the next new-thread form', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);

    startThreadAs($this->person, $this->account, ['visibility' => 'private', 'repositories' => [['repo' => 'acme/docs', 'role' => 'context']]]);

    expect($this->person->fresh()->default_thread_visibility)->toBe(ThreadVisibility::Private);
    $this->actingAs($this->person)->get(route('threads.new'))->assertInertia(fn ($page) => $page
        ->where('defaultVisibility', 'private')
        ->where('lastPicks', ['repo' => 'acme/app', 'repositories' => [['repo' => 'acme/docs', 'role' => 'context']], 'claudeAccountId' => (string) $this->account->id]));
});

it('leaves the visibility alone when a follow-up of a private thread had no choice', function () {
    $old = Thread::factory()->closed()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->person->id]);

    startThreadAs($this->person, $this->account, ['follows' => $old->public_id, 'visibility' => 'team']);

    expect($this->person->fresh()->default_thread_visibility)->toBe(ThreadVisibility::Team);
});
