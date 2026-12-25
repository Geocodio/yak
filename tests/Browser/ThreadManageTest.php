<?php

use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadSandbox;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';

// Closing a thread tells the broker, which lives in redis.
beforeEach(fn () => useThrowawayRedis());
afterEach(fn () => stopThrowawayRedis());

test('closing a thread from the header menu, finding it under Closed and opening it again', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('destroy')->zeroOrMoreTimes();
    app()->instance(ThreadSandbox::class, $sandbox);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'title' => 'All done']);
    $row = '[data-testid="thread-row-' . $thread->public_id . '"]';

    visit(route('threads.show', $thread))->resize(1440, 900)
        ->click('[data-testid="thread-menu"]')
        ->click('[data-testid="thread-menu-close"]')
        ->assertSee('Close this thread?')
        ->click('[data-testid="thread-close-confirm"]')
        ->assertPathIs('/')
        ->assertMissing($row)
        ->click('[data-testid="thread-view-menu"]')
        ->click('[data-testid="thread-filter-closed"]')
        ->assertVisible($row)
        ->click($row)
        ->click('[data-testid="thread-menu"]')
        ->click('[data-testid="thread-menu-reopen"]')
        ->assertMissing('[data-testid="thread-menu-reopen"]')
        ->assertNoJavaScriptErrors();

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
});
