<?php

use App\Enums\RunnerState;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadSandbox;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';

// Closing a thread tells the broker, which lives in redis.
beforeEach(fn () => useThrowawayRedis());
afterEach(fn () => stopThrowawayRedis());

it('finds a thread by its title, opens it, and closes it from the palette after a question', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $thread = Thread::factory()->private($owner)->create([
        'title' => 'Rework invoice export',
        'repo' => 'acme/widgets',
        'branch' => 'yak/widgets',
        'sandbox_state' => ThreadSandboxState::None,
        'runner_state' => RunnerState::Idle,
    ]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets']);
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('destroy')->zeroOrMoreTimes();
    app()->instance(ThreadSandbox::class, $sandbox);

    $page = visit('/')
        ->keys('[data-testid="app-shell"]', ['Meta+k'])
        ->assertVisible('[data-testid="app-palette"]')
        ->type('[data-testid="app-palette"]', 'invoice')
        ->assertSeeIn('[data-testid="palette-action-thread:' . $thread->public_id . '"]', 'Rework invoice export')
        ->keys('[data-testid="app-palette"]', 'Enter')
        ->assertPathIs(route('threads.show', $thread, false))
        ->assertPresent('[data-testid="thread-menu"]')
        ->keys('[data-testid="app-shell"]', ['Meta+k'])
        ->assertVisible('[data-testid="app-palette"]')
        ->type('[data-testid="app-palette"]', 'close thread')
        ->keys('[data-testid="app-palette"]', 'Enter')
        ->assertSee('Close this thread?')
        ->click('[data-testid="palette-confirm-accept"]')
        ->assertSee('Thread closed.')
        ->assertPathIs('/')
        ->navigate(route('threads.show', $thread))
        ->assertPresent('[data-testid="thread-menu"]')
        ->keys('[data-testid="app-shell"]', ['Meta+k'])
        ->type('[data-testid="app-palette"]', 'thread')
        ->assertVisible('[data-testid="palette-action-thread-delete"]')
        ->assertMissing('[data-testid="palette-action-thread-close"]');

    expect($thread->refresh()->status)->toBe(ThreadStatus::Closed);
    $page->assertNoJavaScriptErrors();
});
