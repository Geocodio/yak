<?php

use App\Enums\RunnerState;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildCardPublisher;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';

/**
 * Journey 7: a thread spawns sub-threads, one result comes back, one child fails,
 * the person steps in and finally stops the stack.
 */
it('shows sub-threads on the board and in the overview, and stops the stack', function () {
    $user = User::factory()->create();
    $parent = Thread::factory()->create(['title' => 'Ship the importer', 'name' => 'importer']);
    $done = Thread::factory()->child($parent)->create(['name' => 'scout', 'title' => 'Scout the API', 'result_summary' => 'The API pages by cursor.']);
    $failed = Thread::factory()->child($parent)->create(['name' => 'builder', 'title' => 'Build the client']);

    StackThreadMessage::factory()->create([
        'root_thread_id' => $parent->id,
        'from_thread_id' => $done->id,
        'to_thread_id' => $parent->id,
        'kind' => StackThreadMessageKind::Result,
        'text' => 'The API pages by cursor.',
        'delivered_at' => now(),
    ]);
    StackThreadMessage::factory()->create([
        'root_thread_id' => $parent->id,
        'from_thread_id' => $failed->id,
        'to_thread_id' => $parent->id,
        'kind' => StackThreadMessageKind::Failure,
        'text' => 'Sub-thread builder failed before finishing.',
        'delivered_at' => now(),
    ]);

    foreach ([$done, $failed] as $child) {
        app(ChildCardPublisher::class)->publish($child);
    }

    $this->actingAs($user);

    visit(route('threads.show', $parent))
        ->assertSeeIn('[data-testid="board-row-' . $done->public_id . '"]', 'The API pages by cursor.')
        ->assertAttribute('[data-testid="board-row-' . $failed->public_id . '"]', 'data-state', 'failed')
        ->assertSeeIn('[data-testid="board-row-' . $failed->public_id . '"] [data-testid="board-entry-failure"]', 'Sub-thread builder failed before finishing.')
        ->click('[data-testid="board-row-' . $failed->public_id . '"] [data-testid="board-row-more"]')
        ->assertPresent('[data-testid="board-take-over"]')
        ->assertPresent('[data-testid="board-split"]')
        ->assertPresent('[data-testid="board-leave-out"]')
        ->keys('[data-testid="board-take-over"]', 'Escape')
        ->assertAttribute('[data-testid="work-row-' . $failed->public_id . '"]', 'data-state', 'failed')
        ->click('[data-testid="stack-menu"]')
        ->click('[data-testid="stack-stop"]')
        ->click('[data-testid="stack-stop-confirm"]')
        ->assertMissing('[data-testid="stack-stop-confirm"]');

    expect($parent->fresh()->stack_stopped_at)->not->toBeNull();
});

it('names the main thread in the header of a sub-thread page', function () {
    $user = User::factory()->create();
    $parent = Thread::factory()->create(['title' => 'Ship the importer']);
    $child = Thread::factory()->child($parent)->create();

    $this->actingAs($user);

    visit(route('threads.show', $child))
        ->assertSeeIn('[data-testid="thread-breadcrumb-parent"]', 'Ship the importer');
});

it('shows every running sub-thread in the overview and no line about places while none waits', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create(['child_awake_limit' => 3]);
    foreach (range(1, 3) as $index) {
        $child = Thread::factory()->child($parent)->create(['sandbox_state' => ThreadSandboxState::Running]);
        $task = YakTask::factory()->create(['thread_id' => $child->id]);
        TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    }

    visit(route('threads.show', $parent))
        ->assertScript('document.querySelectorAll(\'[data-testid="overview-work"] [data-state="working"]\').length', 3)
        ->assertMissing('[data-testid="stack-waiting"]');
});

it('names no number of places when the limit is 0, as many as fit', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create(['child_awake_limit' => 0]);
    $waiting = Thread::factory()->child($parent)->create(['name' => 'settings', 'queued_for_slot_at' => now()]);

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, '[data-testid="stack-waiting"]');

    $page->assertSeeIn('[data-testid="stack-waiting"]', 'Settings waits for a free place.')
        ->assertDontSeeIn('[data-testid="stack-waiting"]', 'at a time')
        ->assertMissing('[data-testid="stack-raise-limit"]');
});

it('opens the run again dialog on a finished sub-thread', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create();
    $child = Thread::factory()->child($parent)->create(['name' => 'website', 'result_summary' => 'Replaced the links.']);

    $page = visit(route('threads.show', $parent));
    clickWhenReady($page, '[data-testid="board-row-' . $child->public_id . '"] [data-testid="board-row-toggle"]')
        ->click('[data-testid="board-row-' . $child->public_id . '"] [data-testid="board-run-again"]')
        ->assertSee('Run Website again');
    waitUntilPresent($page, '[data-testid="board-brief-text"]');
});

it('shows no work in the overview while a thread has no sub-threads', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create();

    visit(route('threads.show', $parent))
        ->assertPresent('[data-testid="environment-panel"]')
        ->assertMissing('[data-testid="overview-work"]')
        ->assertNoJavaScriptErrors();
});

it('shows the work first in the overview once a sub-thread exists', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create();
    Thread::factory()->child($parent)->create(['name' => 'scout']);

    visit(route('threads.show', $parent))
        ->assertPresent('[data-testid="overview-work"]')
        ->assertScript('(() => { const top = (testid) => document.querySelector(`[data-testid="${testid}"]`).getBoundingClientRect().top; return top("overview-work") < top("environment-panel"); })()', true)
        ->assertNoJavaScriptErrors();
});

it('lists a sub-thread that has not run yet as Starting and leaves the Messages box out of the sidebar', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create();
    $child = Thread::factory()->child($parent)->create(['name' => 'scout']);
    StackThreadMessage::factory()->count(4)->create(['root_thread_id' => $parent->id, 'from_thread_id' => $child->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Result]);

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, '[data-testid="work-row-' . $child->public_id . '"]');

    $page->assertAttribute('[data-testid="work-row-' . $child->public_id . '"]', 'data-state', 'starting')
        ->assertSeeIn('[data-testid="work-row-' . $child->public_id . '"] [aria-hidden="true"]:not(svg)', 'Starting')
        ->assertMissing('[data-testid="stack-messages"]')
        ->assertDontSee('Messages come from threads');
});

it('says nothing about places while every sub-thread is a research one', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create();
    $child = Thread::factory()->child($parent)->create(['name' => 'reader', 'kind' => ThreadKind::Research, 'queued_for_slot_at' => now()]);

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, '[data-testid="work-row-' . $child->public_id . '"]');

    $page->assertSeeIn('[data-testid="work-row-' . $child->public_id . '"] [aria-hidden="true"]:not(svg)', 'Starting')
        ->assertMissing('[data-testid="stack-waiting"]');
});

it('explains why a sub-thread waits and raises the limit by one from its button', function () {
    Queue::fake();
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create(['child_awake_limit' => 1]);
    Thread::factory()->child($parent)->create(['sandbox_state' => ThreadSandboxState::Running]);
    $waiting = Thread::factory()->child($parent)->create(['name' => 'settings', 'queued_for_slot_at' => now()]);

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, '[data-testid="stack-raise-limit"]');

    $page->assertSeeIn('[data-testid="stack-waiting"]', 'Settings waits for a free place. One runs at a time.')
        ->assertSeeIn('[data-testid="stack-raise-limit"]', 'Allow 2 at a time')
        ->click('[data-testid="stack-raise-limit"]')
        ->assertSeeIn('[data-testid="stack-raise-limit"]', 'Allow 3 at a time');

    expect($parent->fresh()->child_awake_limit)->toBe(2);
});

it('changes how many run at once from the menu, with Save and Cancel', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $parent = Thread::factory()->create(['child_awake_limit' => 3, 'owner_user_id' => $owner->id]);
    Thread::factory()->child($parent)->create();

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, '[data-testid="stack-menu"]');

    clickWhenReady($page, '[data-testid="stack-menu"]')
        ->click('[data-testid="stack-limit-change"]')
        ->assertSeeIn('[data-testid="stack-limit-editor"]', 'Running at the same time')
        ->assertSeeIn('[data-testid="stack-limit-editor"]', 'Max ' . config('yak.threads.awake_cap'))
        ->click('[data-testid="stack-limit-increase"]')
        ->click('[data-testid="stack-limit-cancel"]');
    waitUntilPresent($page, '[data-testid="stack-limit-editor"]', false);

    expect($parent->fresh()->child_awake_limit)->toBe(3);

    $page->click('[data-testid="stack-menu"]')
        ->click('[data-testid="stack-limit-change"]')
        ->click('[data-testid="stack-limit-increase"]')
        ->click('[data-testid="stack-limit-save"]');
    waitUntilPresent($page, '[data-testid="stack-limit-editor"]', false);

    expect($parent->fresh()->child_awake_limit)->toBe(4);
});

it('steps from as many as fit down to the largest number, never to one', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create(['runner_state' => RunnerState::Idle, 'child_awake_limit' => 0]);
    Thread::factory()->child($parent)->create(['title' => 'Build the client']);

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, '[data-testid="stack-menu"]');
    clickWhenReady($page, '[data-testid="stack-menu"]')
        ->click('[data-testid="stack-limit-change"]')
        ->assertSeeIn('[data-testid="stack-limit-value"]', 'As many as fit')
        ->assertDisabled('[data-testid="stack-limit-increase"]')
        ->click('[data-testid="stack-limit-decrease"]')
        ->assertSeeIn('[data-testid="stack-limit-value"]', (string) config('yak.threads.awake_cap'))
        ->click('[data-testid="stack-limit-save"]');
    waitUntilPresent($page, '[data-testid="stack-limit-editor"]', false);

    expect($parent->fresh()->child_awake_limit)->toBe((int) config('yak.threads.awake_cap'));
});

it('shows a sub-thread result as a collapsed row that opens, and a failure already open', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create(['runner_state' => RunnerState::Idle]);
    $child = Thread::factory()->child($parent)->create(['title' => 'Read the website README', 'kind' => ThreadKind::Research]);
    $broken = Thread::factory()->child($parent)->create(['title' => 'Build the client']);
    $events = app(ThreadEventPublisher::class);
    $events->append($parent->id, 'entry', ['role' => 'assistant', 'messageId' => 'm1', 'blocks' => [['type' => 'text', 'text' => 'I started a research sub-thread.']]]);
    $events->append($parent->id, 'child.result', ['id' => 1, 'childThreadId' => $child->public_id, 'title' => 'Read the website README', 'kind' => 'research', 'state' => 'done', 'reason' => null, 'text' => 'The README', 'html' => '<p>The first <code>README.md</code> lines</p>']);
    $events->append($parent->id, 'child.result', ['id' => 2, 'childThreadId' => $broken->public_id, 'title' => 'Build the client', 'kind' => 'implement', 'state' => 'failed', 'reason' => 'Sub-thread builder failed before finishing.', 'text' => 'Sub-thread builder failed before finishing.', 'html' => '<p>Sub-thread builder failed before finishing.</p>']);
    $events->append($parent->id, 'entry', ['role' => 'assistant', 'messageId' => 'm2', 'blocks' => [['type' => 'text', 'text' => 'The research sub-thread has reported back.']]]);

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, '[data-testid="child-result-1"]');

    $page->assertSeeIn('[data-testid="child-result-1"]', 'Read the website README reported back: The first README.md lines')
        ->assertMissing('[data-testid="child-result-1"] [data-testid="child-result-body"]')
        ->assertAttribute('[data-testid="child-result-1"] [data-testid="child-result-toggle"]', 'aria-expanded', 'false')
        ->click('[data-testid="child-result-1"] [data-testid="child-result-toggle"]');
    waitUntilPresent($page, '[data-testid="child-result-1"] [data-testid="child-result-body"]');

    $page->assertSeeIn('[data-testid="child-result-1"] [data-testid="child-result-body"]', 'README.md')
        ->assertSeeIn('[data-testid="child-result-1"] [data-testid="child-result-open"]', 'Open sub-thread')
        ->assertPresent('[data-testid="child-result-2"] [data-testid="child-result-body"]')
        ->assertSeeIn('[data-testid="child-result-2"]', 'Build the client failed: Sub-thread builder failed before finishing.')
        ->assertMissing('[data-testid="stack-messages"]')
        ->assertNoJavaScriptErrors();
});

it('renders every sub-thread past the cap of 12 without clamping', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create();
    Thread::factory()->count(13)->child($parent)->create();

    visit(route('threads.show', $parent))
        ->assertPresent('[data-testid="overview-work"]')
        ->assertScript('document.querySelectorAll(\'[data-testid^="work-row-"]\').length', 13);
});

it('opens the Add a sub-thread dialog with the approved copy', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create(['title' => 'Ship the importer']);

    clickWhenReady(visit(route('threads.show', $parent)), '[data-testid="composer-plus-menu"]')
        ->click('[data-testid="composer-add-sub-thread"]')
        ->assertSeeIn('[data-testid="stack-add-dialog"]', 'Add a sub-thread')
        ->assertSeeIn('[data-testid="stack-add-dialog"]', 'Sub-thread of Ship the importer')
        ->assertSeeIn('[data-testid="stack-add-kind-implement"]', 'Implement')
        ->assertMissing('[data-testid="stack-add-notice"]')
        ->assertScript('document.querySelector(\'[data-testid="stack-add-name"]\').placeholder', 'reverb-events')
        ->assertSeeIn('[data-testid="stack-add-submit"]', 'Start sub-thread');
});

it('shows queued, asking and merged sub-threads on the board', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create();
    $queued = Thread::factory()->child($parent)->create(['name' => 'queuer', 'queued_for_slot_at' => now()]);
    $asking = Thread::factory()->child($parent)->create(['name' => 'asker']);
    $merged = Thread::factory()->child($parent)->create(['name' => 'merger', 'result_summary' => 'Paged the client.']);
    StackThreadMessage::factory()->create(['root_thread_id' => $parent->id, 'from_thread_id' => $asking->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Question, 'text' => 'Which table should hold it?', 'delivered_at' => now()]);

    $card = fn (Thread $child, string $state, array $extra = []): array => [
        'childThreadId' => $child->public_id, 'name' => $child->name, 'kind' => 'implement', 'model' => 'sonnet', 'state' => $state,
        'step' => null, 'resultSummary' => null, 'branch' => null, 'messagesPaused' => false,
        'mergedAt' => null, 'question' => null, 'filesChanged' => null, 'additions' => null, 'deletions' => null,
        'conflictResolved' => false, 'decision' => null, ...$extra,
    ];

    $events = app(ThreadEventPublisher::class);
    $events->append($parent->id, 'child', $card($queued, 'queued'));
    $events->append($parent->id, 'child', $card($asking, 'waiting', ['question' => 'Which table should hold it?']));
    $events->append($parent->id, 'child', $card($merged, 'done', ['mergedAt' => now()->toIso8601String(), 'filesChanged' => 3, 'additions' => 12, 'deletions' => 4, 'conflictResolved' => true, 'decision' => 'Kept the cursor paging.']));

    $row = fn (Thread $child, string $inside = ''): string => '[data-testid="board-row-' . $child->public_id . '"]' . $inside;

    visit(route('threads.show', $parent))
        ->assertSeeIn($row($queued), 'Waits for a free place')
        ->assertAttribute($row($asking), 'data-state', 'needs_you')
        ->assertSeeIn($row($asking, ' [data-testid="board-row-line"]'), 'Waits for your answer')
        ->click($row($asking, ' [data-testid="board-row-toggle"]'))
        ->assertSeeIn($row($asking), 'Which table should hold it?')
        ->click($row($merged, ' [data-testid="board-row-toggle"]'))
        ->assertSeeIn($row($merged), 'Merged into this branch')
        ->assertSeeIn($row($merged), 'Merge conflict resolved')
        ->assertSeeIn($row($merged), '3 files')
        ->assertNoJavaScriptErrors();
});

it('opens a sub-thread beside its main thread from the overview', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create();
    $child = Thread::factory()->child($parent)->create(['name' => 'scout', 'title' => 'Scout the API']);

    $page = visit(route('threads.show', $parent))->resize(1440, 900);
    clickWhenReady($page, '[data-testid="work-row-' . $child->public_id . '"] button');
    waitUntilPresent($page, '[data-testid="sub-thread-frame"]');

    $page->assertScript('document.querySelector(\'[data-testid="sub-thread-frame"]\').getAttribute("src").includes("' . $child->public_id . '")', true);
});

it('shows a sub-thread in the same state on the board and in the overview', function () {
    $this->actingAs(User::factory()->create());
    $parent = Thread::factory()->create();
    $child = Thread::factory()->child($parent)->create(['name' => 'scout', 'title' => 'Scout the API']);

    // The stored rows still say queued; only the live event knows the child is working.
    app(ThreadEventPublisher::class)->append($parent->id, 'child', [
        'childThreadId' => $child->public_id, 'name' => 'scout', 'kind' => 'research', 'model' => 'sonnet', 'state' => 'working',
        'step' => null, 'resultSummary' => null, 'branch' => null, 'messagesPaused' => false,
        'mergedAt' => null, 'question' => null, 'filesChanged' => null, 'additions' => null, 'deletions' => null,
        'conflictResolved' => false, 'decision' => null,
    ]);

    visit(route('threads.show', $parent))
        ->assertAttribute('[data-testid="board-row-' . $child->public_id . '"]', 'data-state', 'working')
        ->assertAttribute('[data-testid="work-row-' . $child->public_id . '"]', 'data-state', 'working')
        ->assertNoJavaScriptErrors();
});
