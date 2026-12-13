<?php

use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';

/** How much of its width an element shows, and how wide the whole text is. */
function shownWidthOf(mixed $page, string $selector): array
{
    return $page->script("(() => { const element = document.querySelector('{$selector}'); return [element.clientWidth, element.scrollWidth]; })()");
}

test('on a desktop the skills header shows its secondary action as a button', function () {
    $this->actingAs(User::factory()->create());

    visit('/skills')
        ->assertVisible('[data-testid="refresh-marketplaces"]')
        ->assertVisible('[data-testid="open-install-from-url"]')
        ->assertMissing('[data-testid="page-header-overflow-menu"]:visible')
        ->assertNoJavaScriptErrors();
});

test('on a phone the skills header folds its secondary action into a menu and keeps search visible', function () {
    $this->actingAs(User::factory()->create());

    $page = visit('/skills')->on()->mobile()->assertVisible('[data-testid="open-install-from-url"]');

    $page->assertVisible('[data-testid="skills-search"]')
        ->assertMissing('[data-testid="refresh-marketplaces"]:visible')
        ->click('[data-testid="page-header-overflow-menu"]')
        ->assertSee('Refresh marketplaces')
        ->assertNoJavaScriptErrors();

    // Nothing in the header may push the page wider than the phone.
    expect($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
});

test('the title of a sub-thread keeps its room in a narrow header', function (int $width, int $titleWidth, ?ThreadBlockReason $blockedReason) {
    $person = User::factory()->create();
    $parent = Thread::factory()->create(['title' => 'Add team invites', 'owner_user_id' => $person->id]);
    $thread = Thread::factory()->create(['title' => 'Mention team invites on the pricing page', 'parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'owner_user_id' => $person->id, 'blocked_reason' => $blockedReason, 'blocked_at' => $blockedReason === null ? null : now()]);
    ThreadRepository::factory()->for($thread)->withPullRequest(77)->create();
    $this->actingAs($person);

    $page = visit(route('threads.show', $thread))->resize($width, 800);
    waitUntilPresent($page, '[data-testid="thread-header-pr"]');
    [$shown, $whole] = shownWidthOf($page, '[data-testid="thread-title-edit"]');

    expect($shown)->toBeGreaterThanOrEqual(min($whole, $titleWidth))
        ->and($page->script("(() => { const row = document.querySelector('[data-testid=\"thread-header\"]').firstElementChild; return row.scrollWidth <= row.clientWidth; })()"))->toBeTrue();
    $page->assertNoJavaScriptErrors();
})->with(['1024 px with the list open' => [1024, 220, null], '1440 px with a long status' => [1440, 1000, ThreadBlockReason::WaitingForSandbox]]);

test('beside an open panel the message bar drops what has no room, and Stop covers nothing', function () {
    $person = User::factory()->create();
    $thread = Thread::factory()->create(['owner_user_id' => $person->id, 'created_by_user_id' => $person->id, 'runner_state' => RunnerState::Busy]);
    $task = YakTask::factory()->running()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);
    $this->actingAs($person);

    $page = visit(route('threads.show', $thread) . '#panel=files')->resize(1440, 900);
    waitUntilPresent($page, '[data-testid="thread-stop"]');
    waitUntilPresent($page, '[data-testid="composer-context"]');

    expect($page->script(<<<'JS'
        (() => {
            const bar = document.querySelector('[data-testid="thread-composer-tools"]');
            const stop = document.querySelector('[data-testid="thread-stop"]').getBoundingClientRect();
            const shown = [...bar.children].map((tool) => tool.getBoundingClientRect()).filter((tool) => tool.width > 0 && tool.top < bar.getBoundingClientRect().bottom);
            return shown.length >= 2 && shown.every((tool) => tool.right <= stop.left);
        })()
    JS))->toBeTrue();
    $page->assertMissing('[data-testid="thread-composer-hint"]')->assertNoJavaScriptErrors();
});

test('a changed file keeps its name where the panel is narrow', function (int $width) {
    $person = User::factory()->create();
    $thread = Thread::factory()->create(['owner_user_id' => $person->id]);
    $diff = ThreadDiff::factory()->for($thread)->create(['files_count' => 1]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'app/Http/Controllers/Invitations/TeamInvitationController.php']);
    $this->actingAs($person);

    $page = visit(route('threads.show', $thread) . '#panel=files')->resize($width, 900);
    waitUntilPresent($page, '[data-testid="changes-file-header"]');

    // The last letters of the path are inside the box that shows it.
    expect($page->script(<<<'JS'
        (() => {
            const path = document.querySelector('[data-testid="changes-file-header"] code');
            const text = document.createTreeWalker(path, NodeFilter.SHOW_TEXT).nextNode();
            const name = document.createRange();
            name.setStart(text, text.length - 14);
            name.setEnd(text, text.length);
            const [shown, box] = [name.getBoundingClientRect(), path.getBoundingClientRect()];
            return shown.left >= box.left && shown.right <= box.right + 1;
        })()
    JS))->toBeTrue();
    $page->assertPresent('[data-testid="files-mode-everything"]')->assertNoJavaScriptErrors();
})->with([1024, 1440]);
