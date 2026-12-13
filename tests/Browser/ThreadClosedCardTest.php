<?php

use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Models\User;

it('shows why a thread closed and opens it again', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create([
        'created_by_user_id' => $user->id,
        'owner_user_id' => $user->id,
        'status' => ThreadStatus::Closed,
        'close_reason' => 'idle',
        'closed_at' => now(),
    ]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSee('Nobody used it for a while.')
        ->assertVisible('[data-testid="thread-follow-up"]')
        ->click('[data-testid="thread-reopen"]')
        ->assertMissing('[data-testid="thread-closed-card"]')
        ->assertNoJavaScriptErrors();

    expect($thread->fresh()->status)->toBe(ThreadStatus::Open);
});
