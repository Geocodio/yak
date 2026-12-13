<?php

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

test('a starting dev server shows its command and live output, and the ready preview takes its place', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['sandbox_state' => ThreadSandboxState::Running]);
    // Yak was just asked to wake this preview, so the open panel does not ask the sandbox host, which a test does not have.
    Cache::put("thread-preview:warm:{$thread->id}", true, 60);
    Cache::put("thread-preview:state:{$thread->id}", 'starting');
    Cache::put("thread-preview:starting:{$thread->id}", true);
    Cache::put("thread-preview:manifest:{$thread->id}", ['port' => 3000, 'coldStart' => 'npm run dev']);
    Cache::put("thread-preview:log:{$thread->id}", ['vite ready in 812 ms', 'optimizing dependencies']);
    $this->actingAs($owner);

    $page = visit('/threads/' . $thread->public_id)->click('[data-testid="thread-dock-toggle-preview"]')
        ->assertVisible('[data-testid="preview-activity"]')
        ->assertSeeIn('[data-testid="preview-log"]', '$ npm run dev')
        ->assertSeeIn('[data-testid="preview-log"]', 'optimizing dependencies');

    // The panel asks the server for the state every two seconds while the dev server starts.
    Cache::put("thread-preview:state:{$thread->id}", 'ready');
    Cache::forget("thread-preview:starting:{$thread->id}");

    $page->assertPresent('[data-testid="preview-panel"][data-state="ready"]')
        ->assertMissing('[data-testid="preview-activity"]')
        ->assertNoJavaScriptErrors();
});
