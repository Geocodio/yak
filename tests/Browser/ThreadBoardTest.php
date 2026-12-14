<?php

use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\User;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';
require_once __DIR__ . '/../Support/PlanHelpers.php';

const BOARD = '[data-testid="thread-board"]';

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
