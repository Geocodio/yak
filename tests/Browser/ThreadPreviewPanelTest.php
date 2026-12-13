<?php

use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Cache;

/** Yak was just asked to wake this preview, so the open panel does not ask the sandbox host, which a test does not have. */
function previewJustAskedToWake(Thread $thread): void
{
    Cache::put("thread-preview:warm:{$thread->id}", true, 60);
}

test('a thread with a stopped sandbox shows the waking state in the Preview panel', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['sandbox_state' => ThreadSandboxState::Stopped]);
    previewJustAskedToWake($thread);
    $this->actingAs($owner);

    clickWhenReady(visit('/threads/' . $thread->public_id), '[data-testid="thread-dock-toggle-preview"]')
        ->assertVisible('[data-testid="preview-panel"]')
        ->assertVisible('[data-testid="preview-state-waking"]')
        ->assertSeeIn('[data-testid="preview-activity"]', 'Resuming the sandbox')
        ->assertDontSee('awake sandboxes and your share')
        ->assertMissing('[data-testid="preview-frame"]')
        ->assertNoJavaScriptErrors();
});

test('a starting dev server shows its command and live output in the open activity panel', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['sandbox_state' => ThreadSandboxState::Running]);
    previewJustAskedToWake($thread);
    Cache::put("thread-preview:state:{$thread->id}", 'starting');
    Cache::put("thread-preview:starting:{$thread->id}", true);
    Cache::put("thread-preview:manifest:{$thread->id}", ['port' => 3000, 'coldStart' => 'npm run dev']);
    Cache::put("thread-preview:log:{$thread->id}", ['vite ready in 812 ms', 'optimizing dependencies']);
    $this->actingAs($owner);

    clickWhenReady(visit('/threads/' . $thread->public_id), '[data-testid="thread-dock-toggle-preview"]')
        ->assertVisible('[data-testid="preview-activity"]')
        ->assertSeeIn('[data-testid="preview-log"]', '$ npm run dev')
        ->assertSeeIn('[data-testid="preview-log"]', 'optimizing dependencies')
        ->assertNoJavaScriptErrors();
});

test('the toolbar can open the preview in a new tab once it is ready', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['sandbox_state' => ThreadSandboxState::Running]);
    $this->actingAs($owner);

    clickWhenReady(visit('/threads/' . $thread->public_id), '[data-testid="thread-dock-toggle-preview"]')
        ->assertVisible('[data-testid="preview-panel"]')
        ->assertNoJavaScriptErrors();
});

test('a ready preview shows its host on a phone and a Live pill after a reload', function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['sandbox_state' => ThreadSandboxState::Running]);
    Cache::put("thread-preview:state:{$thread->id}", 'ready');
    $this->actingAs($owner);

    clickWhenReady(visit('/threads/' . $thread->public_id)->on()->mobile(), '[data-testid="thread-phone-tab-preview"]')
        ->assertVisible('[data-testid="preview-host"]')
        ->assertMissing('[data-testid="preview-live-pill"]')
        ->click('[data-testid="preview-reload"]')
        ->assertVisible('[data-testid="preview-live-pill"]')
        ->assertNoJavaScriptErrors();
});

test('a failing preview offers retry, ask Claude and the manifest', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['sandbox_state' => ThreadSandboxState::Running]);
    Cache::put("thread-preview:state:{$thread->id}", 'failing');
    Cache::put("thread-preview:manifest:{$thread->id}", ['port' => 3000, 'coldStart' => 'npm run dev']);
    $this->actingAs($owner);

    clickWhenReady(visit('/threads/' . $thread->public_id), '[data-testid="thread-dock-toggle-preview"]')
        ->assertSee('The app did not answer on port 3000')
        ->assertVisible('[data-testid="preview-retry"]')
        ->assertVisible('[data-testid="preview-ask-claude"]')
        ->assertVisible('[data-testid="preview-edit-manifest"]')
        ->assertNoJavaScriptErrors();
});

test('a repository without a manifest shows the sample file', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['sandbox_state' => ThreadSandboxState::Running]);
    Cache::put("thread-preview:state:{$thread->id}", 'no_manifest');
    $this->actingAs($owner);

    clickWhenReady(visit('/threads/' . $thread->public_id), '[data-testid="thread-dock-toggle-preview"]')
        ->assertSee('Tell Yak how to run this app')
        ->assertVisible('[data-testid="preview-sample-manifest"]')
        ->assertVisible('[data-testid="preview-ask-claude-add"]')
        ->assertNoJavaScriptErrors();
});

test('a thread on your computer explains teleport', function () {
    $thread = Thread::factory()->ownedByDevice()->create();
    $this->actingAs($thread->ownerDevice->user);

    clickWhenReady(visit('/threads/' . $thread->public_id), '[data-testid="thread-dock-toggle-preview"]')
        ->assertSee('This thread runs on your computer')
        ->assertSee('How teleport works')
        ->assertNoJavaScriptErrors();
});

test('while Claude sets up the preview the card shows progress and a way to the conversation', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['sandbox_state' => ThreadSandboxState::Running]);
    Cache::put("thread-preview:state:{$thread->id}", 'no_manifest');
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Please set up the preview', 'intent' => 'add_preview_manifest']);
    $this->actingAs($owner);

    clickWhenReady(visit('/threads/' . $thread->public_id), '[data-testid="thread-dock-toggle-preview"]')
        ->assertSee('Yak is setting up the preview')
        ->assertMissing('[data-testid="preview-ask-claude-add"]')
        ->assertVisible('[data-testid="preview-show-conversation"]')
        ->assertNoJavaScriptErrors();
});

test('a setup turn that ended without a manifest lets you ask again', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['sandbox_state' => ThreadSandboxState::Running]);
    Cache::put("thread-preview:state:{$thread->id}", 'no_manifest');
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Please set up the preview', 'intent' => 'add_preview_manifest']);
    $this->actingAs($owner);

    clickWhenReady(visit('/threads/' . $thread->public_id), '[data-testid="thread-dock-toggle-preview"]')
        ->assertSee('Yak did not finish the preview file')
        ->assertVisible('[data-testid="preview-ask-claude-add"]')
        ->assertVisible('[data-testid="preview-show-conversation"]')
        ->assertNoJavaScriptErrors();
});
