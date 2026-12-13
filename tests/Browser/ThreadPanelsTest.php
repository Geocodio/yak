<?php

use App\Enums\RunnerState;
use App\Enums\ThreadKind;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\ThreadEventPublisher;

it('shows the side panel in order and folds the sandbox, account and run details', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['title' => 'Add team invites']);
    $this->actingAs($user);

    $page = visit(route('threads.show', $thread));
    waitUntilPresent($page, '[data-testid="overview-fold"]');
    $page->assertScript("document.querySelector('[data-testid=\"overview-fold\"]').open", false)
        ->assertSee('Sandbox, account and run details')
        ->assertNoJavaScriptErrors();
});

it('adds a tab per repository on the Everything files view', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['repo' => 'acme-app']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme-app', 'role' => 'primary']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme-website', 'role' => 'changes']);
    $this->actingAs($user);

    $page = visit(route('threads.show', $thread) . '#panel=files');
    waitUntilPresent($page, '[data-testid="files-mode-everything"]');
    clickWhenReady($page, '[data-testid="files-mode-everything"]');
    waitUntilPresent($page, '[data-testid="files-tab-acme-website"]');
    $page->assertPresent('[data-testid="files-tab-acme-app"]')
        ->click('[data-testid="files-tab-acme-website"]')
        ->assertScript("document.querySelector('[data-testid=\"files-tab-acme-website\"]').getAttribute('aria-selected')", 'true')
        ->assertNoJavaScriptErrors();
});

it('opens a sub-thread beside its parent in a frame with sibling tabs and keeps the page in its own frame', function () {
    $user = User::factory()->create();
    $parent = Thread::factory()->create(['title' => 'Broadcast thread state']);
    $first = Thread::factory()->child($parent)->create(['title' => 'First part']);
    Thread::factory()->child($parent)->create(['title' => 'Second part']);
    $this->actingAs($user);

    $page = visit(route('threads.show', $parent) . '#panel=thread:' . $first->public_id)->resize(1440, 900);
    waitUntilPresent($page, '[data-testid="sub-thread-frame"]');
    $page->assertScript("new URL(document.querySelector('[data-testid=\"sub-thread-frame\"]').src).search", '?panel=1')
        ->assertNoJavaScriptErrors();
});

it('shows the sub-thread page with its sibling tabs and the main thread it belongs to', function () {
    $user = User::factory()->create();
    $parent = Thread::factory()->create(['title' => 'Broadcast thread state']);
    $child = Thread::factory()->child($parent)->create(['title' => 'First part']);
    Thread::factory()->child($parent)->create(['title' => 'Second part']);
    $this->actingAs($user);

    $page = visit(route('threads.show', $child));
    waitUntilPresent($page, '[data-testid="thread-header-meta"]');
    $page->assertSeeIn('[data-testid="thread-header-meta"]', 'Part of Broadcast thread state')
        ->assertPresent('[data-testid="sibling-tab-' . $child->public_id . '"]')
        ->assertNoJavaScriptErrors();
});

it('renders the frame page without the sidebar, with a compact header', function () {
    $user = User::factory()->create();
    $parent = Thread::factory()->create(['title' => 'Broadcast thread state']);
    $child = Thread::factory()->child($parent)->create(['title' => 'First part']);
    $this->actingAs($user);

    $page = visit(route('threads.show', $child) . '?panel=1');
    waitUntilPresent($page, '[data-testid="panel-frame-header"]');
    $page->assertPresent('[data-testid="panel-frame-open-page"]')
        ->assertMissing('[data-testid="thread-list"]')
        ->assertNoJavaScriptErrors();
});

it('opens a sub-thread from its result row beside the parent from 1024 px', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create(['runner_state' => RunnerState::Idle]);
    $child = Thread::factory()->child($parent)->create(['title' => 'Read the website README', 'kind' => ThreadKind::Research]);
    app(ThreadEventPublisher::class)->append($parent->id, 'child.result', ['id' => 1, 'childThreadId' => $child->public_id, 'title' => 'Read the website README', 'kind' => 'research', 'state' => 'done', 'reason' => null, 'text' => 'The README', 'html' => '<p>The README</p>']);

    $page = visit(route('threads.show', $parent))->resize(1440, 900);
    waitUntilPresent($page, '[data-testid="child-result-toggle"]');
    clickWhenReady($page, '[data-testid="child-result-toggle"]');
    waitUntilPresent($page, '[data-testid="child-result-open"]');
    $page->click('[data-testid="child-result-open"]');
    waitUntilPresent($page, '[data-testid="sub-thread-frame"]');
    $page->assertNoJavaScriptErrors();
});
