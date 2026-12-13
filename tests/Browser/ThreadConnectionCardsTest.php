<?php

use App\Enums\ConnectionAccess;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\User;
use App\Models\YakTask;

function threadWithConnectionRequest(string $kind, User $owner, ?User $person = null): array
{
    $repository = Repository::factory()->create(['slug' => 'o-r', 'is_active' => true]);
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'source' => 'dashboard']);
    $thread = Thread::query()->findOrFail($task->thread_id);
    $thread->forceFill(['owner_user_id' => $owner->id])->save();
    $connection = Connection::factory()->sensitive()->create(['name' => 'Analytics', 'slug' => 'analytics']);
    $request = ThreadConnectionRequest::query()->create(['thread_id' => $thread->id, 'connection_id' => $connection->id, 'user_id' => ($person ?? $owner)->id, 'kind' => $kind, 'state' => 'open']);

    return [$thread, $request];
}

it('makes the thread private from the sensitive connection card', function () {
    $owner = User::factory()->create();
    [$thread, $request] = threadWithConnectionRequest('sensitive', $owner);
    $this->actingAs($owner);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="card-connection-sensitive"]', 'Analytics holds sensitive data')
        ->click('[data-testid="connection-allow"]')
        ->wait(1)
        ->assertMissing('[data-testid="card-connection-sensitive"]')
        ->assertNoJavaScriptErrors();

    expect($request->refresh()->state)->not->toBe('open');
});

it('offers an owner who may not use the connection only the answer that works', function () {
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    [$thread, $request] = threadWithConnectionRequest('sensitive', $owner);
    $request->connection->update(['access' => ConnectionAccess::Chosen]);
    $this->actingAs($owner);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="connection-who-can-allow"]', 'You own this thread, but you may not use Analytics. An admin can add you in Settings, Connections.')
        ->assertMissing('[data-testid="connection-allow"]')
        ->click('[data-testid="connection-decline"]')
        ->wait(1)
        ->assertMissing('[data-testid="card-connection-sensitive"]')
        ->assertNoJavaScriptErrors();

    expect($request->refresh()->state)->toBe('declined');
});

it('shows who must sign in, and the button only to that person', function () {
    $owner = User::factory()->create();
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    [$thread] = threadWithConnectionRequest('sign_in', $owner, $priya);
    $this->actingAs($owner);

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="card-connection-sign_in"]', 'Priya Shah must sign in to Analytics')
        ->assertMissing('[data-testid="connection-sign-in"]')
        ->assertNoJavaScriptErrors();
});
