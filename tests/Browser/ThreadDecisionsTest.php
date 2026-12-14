<?php

use App\Models\ThreadDecision;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;

require_once __DIR__ . '/../Support/DecisionHelpers.php';
require_once __DIR__ . '/../Support/RecapHelpers.php';

/**
 * The turn helpers push runner lines through the in-memory broker the feature suite binds; the browser run binds it too.
 */
function decisionBrowserBindings(): void
{
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    app()->singleton(SandboxManager::class, FakeSandboxManager::class);
}

/**
 * The thread page as one person sees it.
 */
function decisionPage(string $url, User $person): mixed
{
    test()->actingAs($person);

    return visit($url)->resize(1100, 900);
}

it('shows the card with both requests and answers it', function () {
    decisionBrowserBindings();
    [$thread, , , $sam] = decisionWorld(isRunning: false);
    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();

    $page = decisionPage(route('threads.show', $thread), $sam)
        ->assertSeeIn('[data-testid="decision-card"]', "Jonas's request would undo Priya's")
        ->assertSeeIn('[data-testid="decision-foot"]', 'Open until someone decides')
        ->click('[data-testid="decision-choice-second"]');

    // The answered card reaches the page with the next update of the thread.
    waitUntilSeen($page, "Sam chose Jonas's first");
    $page->assertMissing('[data-testid="decision-choice-second"]')
        ->assertMissing('[data-testid="decision-code-line"]')
        ->assertNoJavaScriptErrors();

    expect(ThreadDecision::query()->sole()->decided_by_user_id)->toBe($sam->id);
});
