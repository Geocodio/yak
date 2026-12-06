<?php

use App\Models\Artifact;
use App\Models\ThreadDecision;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;

require_once __DIR__ . '/../Support/DecisionHelpers.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';

/**
 * The turn helpers push runner lines through the in-memory broker the feature suite binds; the browser run binds it too.
 */
function decisionBrowserBindings(): void
{
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    app()->singleton(SandboxManager::class, FakeSandboxManager::class);
}

/**
 * The thread page as one person sees it, in a theme and at a width.
 */
function decisionPage(string $url, User $person, string $theme = 'light', int $width = 1100): mixed
{
    test()->actingAs($person);
    $pending = visit($url);

    return ($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize($width, 900);
}

it('shows the card with both requests and answers it', function (string $theme) {
    decisionBrowserBindings();
    [$thread, , , $sam] = decisionWorld(isRunning: false);
    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();

    $page = decisionPage(route('threads.show', $thread), $sam, $theme)
        ->assertPresent('[data-testid="decision-card"]')
        ->assertSeeIn('[data-testid="decision-card"]', "Jonas's request would undo Priya's")
        ->assertSeeIn('[data-testid="decision-ask-first"]', 'Priya')
        ->assertSeeIn('[data-testid="decision-ask-second"]', 'Group the board by owner')
        ->assertSeeIn('[data-testid="decision-ask-second"]', 'Waiting.')
        ->assertSeeIn('[data-testid="decision-reason"]', 'Both change how the board is grouped.')
        ->assertSeeIn('[data-testid="decision-choice-second"]', "Jonas's first")
        ->assertSeeIn('[data-testid="decision-choice-first"]', "Priya's first")
        ->assertMissing('[data-testid="decision-choice-both"]')
        ->assertSeeIn('[data-testid="decision-code-line"]', 'For code changes, pick whose request goes first.')
        ->assertSeeIn('[data-testid="decision-foot"]', 'Open until someone decides');
    $page->script("document.querySelector('[data-testid=\"decision-card\"]').scrollIntoView({ block: 'center' })");
    $page->screenshot(filename: "step-10-decision-card-{$theme}");

    $page->click('[data-testid="decision-choice-second"]')->wait(5)
        ->assertSeeIn('[data-testid="decision-foot"]', "Sam chose Jonas's first")
        ->assertMissing('[data-testid="decision-choice-second"]')
        ->assertMissing('[data-testid="decision-code-line"]')
        ->assertNoJavaScriptErrors();

    expect(ThreadDecision::query()->sole()->decided_by_user_id)->toBe($sam->id);
})->with(['light', 'dark']);

it('offers Build both for a shared file', function () {
    decisionBrowserBindings();
    [$thread, , , $sam] = openSharedFileDecision();

    decisionPage(route('threads.show', $thread), $sam)
        ->assertSeeIn('[data-testid="decision-choice-both"]', 'Build both')
        ->assertSeeIn('[data-testid="decision-ask-first"]', 'Done')
        ->assertPresent('[data-testid="decision-choice-second"]')
        ->assertNoJavaScriptErrors();
});

it('a stale card answers with the recorded choice', function () {
    decisionBrowserBindings();
    [$thread, , , $sam, $decision] = openSharedFileDecision();
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    $page = decisionPage(route('threads.show', $thread), $sam)->assertPresent('[data-testid="decision-choice-first"]');
    chooseDecision($thread, $elena, $decision, 'first')->assertOk();

    $page->click('[data-testid="decision-choice-second"]')->wait(1)
        ->assertSeeIn('[data-testid="decision-error"]', 'Someone answered this decision already.');
    $page->wait(5)
        ->assertSeeIn('[data-testid="decision-foot"]', "Elena chose Priya's first")
        ->assertMissing('[data-testid="decision-choice-first"]')
        ->assertNoJavaScriptErrors();
});

it('the phone embed shows the card without buttons at 390 px', function () {
    decisionBrowserBindings();
    [$thread, , , $sam] = openSharedFileDecision();
    [, $headers] = phoneWithHeaders(['user_id' => $sam->id]);

    $page = visitEmbedThread($thread, $headers, 390)
        ->assertPresent('[data-testid="decision-card"]')
        ->assertSeeIn('[data-testid="decision-card"]', "Jonas's request would undo Priya's")
        ->assertSeeIn('[data-testid="decision-foot"]', 'Open until someone decides')
        ->assertMissing('[data-testid="decision-choice-both"]')
        ->assertMissing('[data-testid="decision-choice-second"]')
        ->assertMissing('[data-testid="decision-choice-first"]')
        ->assertNoJavaScriptErrors();

    expect($page->script('document.documentElement.scrollWidth <= document.documentElement.clientWidth'))->toBeTrue();
});

it('the re-asked request carries After the decision and a pick message is not drawn', function () {
    decisionBrowserBindings();
    [$thread, , , $sam, $decision, $raising] = openSharedFileDecision();
    chooseDecision($thread, $sam, $decision, 'both')->assertOk();
    collectVariants($thread, runsAfter($thread, $raising)[0]);
    finishRecapTurn($thread, runsAfter($thread, $raising)[0], 'Built both.');
    pickVariant($thread, $sam, $decision->refresh(), 'b')->assertOk();

    decisionPage(route('threads.show', $thread), $sam)
        ->assertSeeIn('[data-testid="message-after-decision"]', 'After the decision')
        ->assertPresent('[data-testid="decision-outcome"]')
        ->assertSeeIn('[data-testid="decision-outcome"]', "Sam picked B. Variant A stays in the file's history.")
        ->assertDontSee('Use variant B for board.html')
        ->assertNoJavaScriptErrors();
});

it('the outcome line opens the losing variant', function () {
    decisionBrowserBindings();
    [$thread, , , $sam, $decision] = decisionWithVariants();
    pickVariant($thread, $sam, $decision, 'b')->assertOk();
    $variantA = Artifact::query()->where('filename', 'board.variant-a.html')->firstOrFail();

    decisionPage(route('threads.show', $thread), $sam)
        ->assertPresent('[data-testid="decision-outcome-view"]')
        ->click('[data-testid="decision-outcome-view"]')->wait(2)
        ->assertPresent("[data-testid=\"shared-file-view\"][data-file-id=\"{$variantA->public_id}\"]")
        ->assertNoJavaScriptErrors();
});

it('raises a decision by hand from the queue', function (string $theme) {
    decisionBrowserBindings();
    [$thread, , , $sam] = decisionWorld(isRunning: false);
    $request = heldDecisionRequest($thread);

    $page = decisionPage(route('threads.show', $thread), $sam, $theme)
        ->assertPresent("[data-testid=\"queued-message-raise-{$request->id}\"]")
        ->assertMissing('[data-testid="decision-card"]')
        ->click("[data-testid=\"queued-message-raise-{$request->id}\"]")
        ->assertPresent('[data-testid="raise-decision-form"]')
        ->assertSeeIn('[data-testid="raise-decision-form"]', "Why can't both be done?");
    $page->screenshot(filename: "step-10-raise-form-{$theme}");

    $page->type('[data-testid="raise-decision-reason"]', 'Owner columns replace the stage columns.')
        ->click('[data-testid="raise-decision-submit"]')->wait(5)
        ->assertMissing('[data-testid="raise-decision-form"]')
        ->assertPresent('[data-testid="decision-card"]')
        ->assertSeeIn('[data-testid="decision-reason"]', 'Owner columns replace the stage columns.')
        ->assertSeeIn('[data-testid="thread-queue-paused"]', 'Paused: waiting for a decision')
        ->assertMissing('[data-testid="thread-queue-resume"]')
        ->assertMissing('[data-testid^="queued-message-raise-"]')
        ->assertNoJavaScriptErrors();

    expect(ThreadDecision::query()->sole()->raised_by_user_id)->toBe($sam->id);
})->with(['light', 'dark']);

it('shows the refusal when nobody else asked for anything', function () {
    decisionBrowserBindings();
    [$thread, , $sam] = decisionWorldWithoutCounterpart();
    $request = heldDecisionRequest($thread);

    decisionPage(route('threads.show', $thread), $sam)
        ->click("[data-testid=\"queued-message-raise-{$request->id}\"]")
        ->type('[data-testid="raise-decision-reason"]', 'They overlap somehow.')
        ->click('[data-testid="raise-decision-submit"]')->wait(2)
        ->assertSeeIn('[data-testid="raise-decision-error"]', 'There is no request from someone else to weigh this against.')
        ->assertPresent('[data-testid="raise-decision-form"]')
        ->assertMissing('[data-testid="decision-card"]')
        ->assertNoJavaScriptErrors();
});

it('one person alone sees no raise action', function () {
    decisionBrowserBindings();
    [$thread, $priya] = soloWorldWithWaitingRequest();

    decisionPage(route('threads.show', $thread), $priya)
        ->assertPresent('[data-testid="thread-queued-messages"]')
        ->assertMissing('[data-testid^="queued-message-raise-"]')
        ->assertMissing('[data-testid="decision-card"]')
        ->assertNoJavaScriptErrors();
});
