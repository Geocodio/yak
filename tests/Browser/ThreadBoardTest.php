<?php

use App\Enums\DecisionPick;
use App\Enums\StackThreadMessageKind;
use App\Enums\TurnState;
use App\Models\Artifact;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Plans\ChoiceOffers;
use App\Services\Plans\PlanChecklist;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';
require_once __DIR__ . '/../Support/PlanHelpers.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';

const BOARD = '[data-testid="thread-board"]';

/**
 * A main thread with a plan of three parts: one ready with a pull request, one that works, and one that failed.
 *
 * @return array{0: Thread, 1: Thread, 2: Thread, 3: Thread}
 */
function boardWorld(): array
{
    $parent = planParent(['title' => 'Add the export']);
    proposePlan($parent, [planPart('api', ['why' => 'The website calls the new route.']), planPart('website', ['repo' => 'acme/website']), planPart('docs')], ['needs_joint_test' => true]);
    [$api, $website, $docs] = array_map(fn (string $name): Thread => Thread::query()->where('name', $name)->sole(), ['api', 'website', 'docs']);

    $pullRequest = ['pull_request_number' => 12, 'pull_request_url' => 'https://github.com/acme/app/pull/12', 'pull_request_state' => 'open', 'ci_status' => 'passing', 'additions' => 30, 'deletions' => 4, 'changed_files' => 3];
    ThreadRepository::query()->where('thread_id', $api->id)->where('repo', 'acme/app')->sole()->forceFill($pullRequest)->save();
    $api->forceFill(['result_summary' => 'The export route pages by cursor.'])->save();
    $website->forceFill(['steps' => [['title' => 'Add the button', 'state' => 'done'], ['title' => 'Run the tests', 'state' => 'active'], ['title' => 'Open the pull request', 'state' => 'pending']], 'current_step' => 'Running the tests'])->save();

    $run = fn (Thread $child, TurnState $state, int $from, ?int $to) => TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => $state, 'started_at' => now()->subMinutes($from), 'finished_at' => $to === null ? null : now()->subMinutes($to), 'created_at' => now()->subMinutes($from)]);
    $run($api, TurnState::Completed, 20, 8);
    $run($website, TurnState::Running, 20, null);
    $run($docs, TurnState::Failed, 20, 12);

    foreach ([[$api, StackThreadMessageKind::Result, 'The export route pages by cursor.', 8], [$docs, StackThreadMessageKind::Failure, 'The link checker found 3 broken links.', 12]] as [$child, $kind, $text, $minutes]) {
        StackThreadMessage::query()->forceCreate(['root_thread_id' => $parent->id, 'from_thread_id' => $child->id, 'to_thread_id' => $parent->id, 'kind' => $kind, 'text' => $text, 'delivered_at' => now(), 'created_at' => now()->subMinutes($minutes)]);
    }

    return [$parent->refresh(), $api->refresh(), $website->refresh(), $docs->refresh()];
}

function boardRow(Thread|string $child, string $inside = ''): string
{
    return '[data-testid="board-row-' . ($child instanceof Thread ? $child->public_id : $child) . "\"] {$inside}";
}

it('starts a plan that waits, after a person left one part out and changed a brief', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('website', ['repo' => 'acme/website']), planPart('docs')], ['wait_for_approval' => true]);
    $this->actingAs(User::factory()->create());

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, BOARD);

    $page->assertSeeIn('[data-testid="board-title"]', 'Plan: 3 pull requests')
        ->assertSeeIn('[data-testid="board-start"]', 'Start all 3')
        ->assertSeeIn(BOARD, 'Write a message to change the plan.')
        ->assertMissing('[data-testid="board-timeline-toggle"]')
        ->click(boardRow('docs', '[data-testid="board-row-toggle"]'))
        ->assertSeeIn(boardRow('docs'), 'Do the docs work.')
        ->click(boardRow('docs', '[data-testid="board-leave-out"]'));
    waitUntilPresent($page, boardRow('docs'), false);

    $page->click(boardRow('api', '[data-testid="board-row-toggle"]'))
        ->click(boardRow('api', '[data-testid="board-edit-part"]'))
        ->fill('[data-testid="board-brief-text"]', 'Add the export route and page it by cursor.')
        ->click('[data-testid="board-brief-send"]');
    waitUntilPresent($page, '[data-testid="board-brief-text"]', false);

    $page->assertSeeIn(boardRow('api'), 'page it by cursor')
        ->assertSeeIn('[data-testid="board-start"]', 'Start all 2')
        ->click('[data-testid="board-start"]');
    waitUntilPresent($page, '[data-testid="board-start"]', false);

    $page->assertNoJavaScriptErrors();

    expect(ThreadPlan::query()->sole()->isStarted())->toBeTrue()
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->orderBy('id')->pluck('brief', 'name')->all())->toBe(['api' => 'Add the export route and page it by cursor.', 'website' => 'Do the website work.']);
});

it('shows every part with its state, and a click shows the brief, the steps and what came back', function () {
    [$parent, $api, $website, $docs] = boardWorld();
    $this->actingAs(User::factory()->create());

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, BOARD);

    $page->assertSeeIn('[data-testid="board-title"]', '1 of 3 ready')
        ->assertSeeIn(boardRow($api), '3 files, checks passed')
        ->assertAttribute(boardRow($api, '[data-testid="board-pull-request"]'), 'href', 'https://github.com/acme/app/pull/12')
        ->assertSeeIn(boardRow($website, '[data-testid="board-row-steps"]'), '1 of 3 steps')
        ->assertSeeIn(boardRow($website, '[data-testid="board-row-line"]'), 'Running the tests')
        ->assertSeeIn('[data-testid="board-joint-test"]', 'Waiting')
        // A part that failed is open already and offers the ways out.
        ->assertSeeIn(boardRow($docs, '[data-testid="board-row-content"]'), 'The link checker found 3 broken links.')
        ->assertPresent(boardRow($docs, '[data-testid="board-try-again"]'))
        ->click(boardRow($docs, '[data-testid="board-row-more"]'))
        ->assertPresent('[data-testid="board-leave-out"]');
    $page->page()->keyDown('Escape');

    $page->assertMissing('[data-testid="board-leave-out"]')
        ->assertMissing(boardRow($api, '[data-testid="board-row-content"]'))
        ->click(boardRow($api, '[data-testid="board-row-toggle"]'))
        ->assertAttribute(boardRow($api, '[data-testid="board-row-toggle"]'), 'aria-expanded', 'true')
        ->assertSeeIn(boardRow($api, '[data-testid="board-row-content"]'), 'Brief sent')
        ->assertSeeIn(boardRow($api, '[data-testid="board-row-content"]'), 'Do the api work.')
        ->assertSeeIn(boardRow($api, '[data-testid="board-row-content"]'), 'Reported back after 12m')
        ->click(boardRow($website, '[data-testid="board-row-toggle"]'))
        ->assertSeeIn(boardRow($website, '[data-testid="step-list"]'), 'Open the pull request')
        ->assertPresent(boardRow($website, '[data-testid="board-stop"]'))
        ->click(boardRow($api, '[data-testid="board-row-more"]'))
        ->click('[data-testid="board-open-page"]')
        ->assertPathIs("/threads/{$api->public_id}")
        ->assertNoJavaScriptErrors();
});

it('draws the line through the middle of every state icon, also after a row opens', function () {
    [$parent, $api] = boardWorld();
    $this->actingAs(User::factory()->create());
    // The end of each branch against the centre of the icon it belongs to, in the space of the card.
    $largestMiss = <<<'JS'
        (() => {
            const card = document.querySelector('[data-testid="thread-board"]');
            const top = card.getBoundingClientRect().top + card.clientTop;
            const paths = [...document.querySelectorAll('[data-testid="board-wires"] path')].slice(1);
            return paths.length !== 3 ? 99 : Math.max(...[...document.querySelectorAll('[data-board-node]')].map((node, index) => {
                const box = node.getBoundingClientRect();
                return Math.abs(box.top + box.height / 2 - top - paths[index].getPointAtLength(paths[index].getTotalLength()).y);
            }));
        })() <= 1
        JS;

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, '[data-testid="board-wires"]');

    $page->assertScript($largestMiss, true)
        ->click(boardRow($api, '[data-testid="board-row-toggle"]'))
        ->wait(0.5)
        ->assertScript($largestMiss, true)
        ->assertMissing('[data-testid="board-dot"]');
});

it('shows the times as lanes, opens the part of a bar, and says the same in a table', function () {
    [$parent, $api] = boardWorld();
    $this->actingAs(User::factory()->create());

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, BOARD);

    $page->click('[data-testid="board-timeline-toggle"]')
        ->assertPresent('[data-testid="board-timeline-bar"][data-kind="working"][aria-label^="Api: working for 12 min"]')
        ->assertScript('[...document.querySelectorAll(\'[data-testid="board-timeline-bar"]\')].every((bar) => { const lane = bar.parentElement.getBoundingClientRect(); const box = bar.getBoundingClientRect(); return box.left >= lane.left - 0.5 && box.right <= lane.right + 0.5; })', true)
        ->click('[data-testid="board-timeline-bar"][data-kind="working"][aria-label^="Api:"]')
        ->assertPresent(boardRow($api, '[data-testid="board-row-content"]'))
        ->click('[data-testid="board-timeline-table-toggle"]')
        ->assertSeeIn('[data-testid="board-timeline-table"]', '12 min')
        ->assertSeeIn('[data-testid="board-timeline-table"]', 'Still going')
        ->assertNoJavaScriptErrors();
});

it('has no accessibility issues with a row and the times open', function (string $theme) {
    [$parent, $api] = boardWorld();
    app(PlanChecklist::class)->set($parent, ['items' => [['text' => 'Read the diff', 'target' => 'files']]]);
    $this->actingAs(User::factory()->create());

    $pending = visit(route('threads.show', $parent));
    $page = $theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    waitUntilPresent($page, BOARD);

    $page->click(boardRow($api, '[data-testid="board-row-toggle"]'))
        ->click('[data-testid="board-timeline-toggle"]')
        ->wait(0.5)
        ->assertNoAccessibilityIssues(0);
})->with(['light', 'dark']);

it('follows the keys and commands of the page', function () {
    [$parent] = boardWorld();
    $this->actingAs(User::factory()->create());
    $send = fn (string $command): string => "window.dispatchEvent(new CustomEvent('yak:board-command', { detail: { command: '{$command}' } })); undefined";
    $focused = '[...document.querySelectorAll("[data-board-row-button]")].indexOf(document.activeElement)';

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, BOARD);
    $page->script($send('next'));
    $page->assertScript($focused, 0);
    $page->script($send('next'));
    $page->assertScript($focused, 1);
    $page->script($send('previous'));
    $page->assertScript($focused, 0)
        ->keys(':focus', 'Enter')
        ->assertScript('document.activeElement.getAttribute("aria-expanded")', 'true');
});

it('ticks an item of the checklist and names the person only once the work is shared', function () {
    $parent = planParent();
    app(PlanChecklist::class)->set($parent, ['items' => [['text' => 'Read the diff', 'target' => 'files'], ['text' => 'Try the export', 'target' => 'preview']]]);
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->actingAs($jane);

    $page = visit(route('threads.show', $parent));
    waitUntilPresent($page, '[data-testid="checklist-card"]');

    $page->assertSeeIn('[data-testid="checklist-card"]', 'Before you merge')
        ->click('[data-testid="checklist-item-1"] [role="checkbox"]');
    waitUntilPresent($page, '[data-testid="checklist-item-1"][data-done]');
    $page->wait(0.5)->assertMissing('[data-testid="checklist-done-by"]')->assertNoJavaScriptErrors();

    expect(ThreadPlan::query()->sole()->checklist[0]['doneByUserId'])->toBe($jane->id);

    $parent->forceFill(['shared_work_started_at' => now()])->save();
    $page->refresh();
    waitUntilPresent($page, '[data-testid="checklist-done-by"]');
    $page->assertSeeIn('[data-testid="checklist-item-1"]', 'Checked by Jane')
        ->assertMissing('[data-testid="checklist-item-2"] [data-testid="checklist-done-by"]');
});

it('lets one person compare two pages and pick one', function () {
    Storage::fake('artifacts');
    $parent = planParent();

    foreach (['one-page.html', 'steps.html'] as $file) {
        Storage::disk('artifacts')->put("demo/{$file}", "<h1>{$file}</h1>");
        Artifact::factory()->create(['yak_task_id' => $parent->tasks()->sole()->id, 'role' => Artifact::SHARED_ROLE, 'filename' => $file, 'disk_path' => "demo/{$file}"]);
    }

    app(ChoiceOffers::class)->offer($parent, ['question' => 'Which invite page do you like more?', 'first' => ['title' => 'One long page', 'path' => 'one-page.html'], 'second' => ['title' => 'Three short steps', 'path' => 'steps.html']]);
    $this->actingAs(User::factory()->create(['name' => 'Jane Cooper']));

    $page = visit(route('threads.show', $parent))->resize(1400, 900);
    waitUntilPresent($page, '[data-testid="variants-card"]');

    $page->assertSeeIn('[data-testid="variants-head"]', 'Which invite page do you like more?')
        ->assertSeeIn('[data-testid="variants-row-a"]', 'One long page')
        ->assertDontSeeIn('[data-testid="variants-card"]', 'asked by')
        ->assertMissing('[data-testid="decision-card"]')
        ->click('[data-testid="variants-open-b"]');
    waitUntilPresent($page, '[data-testid="variants-view"]');

    $page->assertPresent('[data-testid="variants-pane-a"]')
        ->assertPresent('[data-testid="variants-pane-b"]')
        ->assertMissing('[data-testid="variants-prefer-a"]')
        ->click('[data-testid="variants-view-pick-b"]');
    waitUntilPresent($page, '[data-testid="decision-outcome"]');

    $page->assertSeeIn('[data-testid="decision-outcome"]', 'Picked B: Three short steps.')->assertNoJavaScriptErrors();

    expect(ThreadDecision::query()->sole()->pick)->toBe(DecisionPick::B);

    // The picked page stays in view, also after a reload.
    waitUntilPresent($page, '[data-testid="shared-file-view"]');
    $page->assertSeeIn('[data-testid="preview-target-picker"]', 'steps.html');
    $page->refresh();
    waitUntilPresent($page, '[data-testid="shared-file-view"]');
    $page->assertSeeIn('[data-testid="preview-target-picker"]', 'steps.html');
});

it('fits a phone and the page inside the app', function () {
    [$parent, $api] = boardWorld();
    [, , $headers] = embedPhone();

    $page = visitEmbedThread($parent, $headers);
    waitUntilPresent($page, BOARD);

    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertSeeIn(boardRow($api), '#12')
        ->assertMissing('[data-testid="board-open-all"]')
        ->click(boardRow($api, '[data-testid="board-row-toggle"]'))
        ->assertPresent(boardRow($api, '[data-testid="board-row-content"]'))
        ->click('[data-testid="board-timeline-toggle"]')
        ->assertPresent('[data-testid="board-timeline-chart"]')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertNoJavaScriptErrors();
});
