<?php

use App\Models\Artifact;
use App\Models\ThreadDecision;
use App\Models\ThreadNote;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;

require_once __DIR__ . '/../Support/DecisionHelpers.php';
require_once __DIR__ . '/../Support/RecapHelpers.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';
require_once __DIR__ . '/../Support/SharedPreviewHelpers.php';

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
        ->assertSeeIn('[data-testid="decision-raised-by"]', 'Raised by Sam')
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
        ->assertSeeIn('[data-testid="decision-raised-by"]', 'Yak raised this')
        ->assertPresent('[data-testid="decision-choice-second"]')
        ->assertNoJavaScriptErrors();
});

it('a stale card answers with the recorded choice', function () {
    decisionBrowserBindings();
    [$thread, , , $sam, $decision] = openSharedFileDecision();
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    $page = decisionPage(route('threads.show', $thread), $sam)->assertPresent('[data-testid="decision-choice-first"]');
    // Offline, hidden and with no request left open, Sam's page keeps the old choices; any news would update the card before the click.
    waitUntilQuiet($page);
    $page->script("(() => { window.Echo?.connector?.pusher?.disconnect(); Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true }); })()");
    chooseDecision($thread, $elena, $decision, 'first')->assertOk();
    test()->actingAs($sam);

    $page->click('[data-testid="decision-choice-second"]')->wait(1)
        ->assertSeeIn('[data-testid="decision-error"]', 'Someone answered this decision already.');
    expect($page->script("getComputedStyle(document.querySelector('[data-testid=\"decision-error\"]')).color !== getComputedStyle(document.querySelector('[data-testid=\"decision-card\"]')).color"))->toBeTrue();
    $page->script('delete document.visibilityState');
    waitUntilSeen($page, "Elena chose Priya's first");
    $page->assertSeeIn('[data-testid="decision-foot"]', "Elena chose Priya's first")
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
        ->assertSeeIn('[data-testid="decision-raised-by"]', 'Raised by Sam')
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

    clickWhenReady(decisionPage(route('threads.show', $thread), $sam), "[data-testid=\"queued-message-raise-{$request->id}\"]")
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

/**
 * Preview open on the decision's own file, which shows the variants while the decision waits for a pick.
 */
function openVariantsPreview(mixed $page, string $fileName = 'board.html'): mixed
{
    $file = Artifact::query()->where('filename', $fileName)->firstOrFail();

    return openSharedPreviewFile($page, $file);
}

const VARIANT_FRAME_B = '[data-testid="variants-pane-b"] [data-testid="output-frame"]';

it('shows both variants side by side with their authors', function (string $theme) {
    decisionBrowserBindings();
    [$thread, , , $sam] = decisionWithVariants();

    $page = openVariantsPreview(decisionPage(route('threads.show', $thread), $sam, $theme, 1400))
        ->assertPresent('[data-testid="variants-view"]')
        ->assertSeeIn('[data-testid="variants-view"]', '2 variants of board.html')
        ->assertSeeIn('[data-testid="variants-pane-a"]', 'asked by Priya')
        ->assertSeeIn('[data-testid="variants-pane-b"]', 'asked by Jonas')
        ->assertAttribute('[data-testid="variants-segment-both"]', 'aria-pressed', 'true')
        ->assertMissing('[data-testid="shared-file-view"]')
        ->screenshot(filename: "step-10-variants-view-{$theme}")
        ->assertNoJavaScriptErrors();

    expect($page->script("document.querySelectorAll('[data-testid=\"variants-view\"] [data-testid=\"output-frame\"]').length"))->toBe(2);

    $page->click('[data-testid="variants-segment-a"]')->wait(0.5);
    expect($page->script("document.querySelectorAll('[data-testid=\"variants-view\"] [data-testid=\"output-frame\"]').length"))->toBe(1);
    $page->assertMissing('[data-testid="variants-pane-b"]');
})->with(['light', 'dark']);

it('a preference shows as a name and moves with the person', function () {
    decisionBrowserBindings();
    [$thread, , , $sam, $decision] = decisionWithVariants();

    $page = openVariantsPreview(decisionPage(route('threads.show', $thread), $sam, 'light', 1400))
        ->click('[data-testid="variants-prefer-b"]')->wait(1)
        ->assertAttribute('[data-testid="variants-prefer-b"]', 'aria-pressed', 'true')
        ->assertSeeIn('[data-testid="variants-pane-prefs-b"]', 'Sam');
    $page->wait(5)->assertSeeIn('[data-testid="variants-row-b"]', 'Sam prefers B');

    $page->click('[data-testid="variants-prefer-a"]')->wait(1)
        ->assertSeeIn('[data-testid="variants-pane-prefs-a"]', 'Sam')
        ->assertDontSeeIn('[data-testid="variants-pane-prefs-b"]', 'Sam')
        ->assertAttribute('[data-testid="variants-prefer-b"]', 'aria-pressed', 'false');
    $page->wait(5)->assertSeeIn('[data-testid="variants-row-a"]', 'Sam prefers A')
        ->assertDontSeeIn('[data-testid="variants-row-b"]', 'Sam prefers');

    $chips = (string) $page->script("[...document.querySelectorAll('[data-testid=\"variants-pref\"]')].map((chip) => chip.textContent).join('|')");
    expect($decision->refresh()->preferences)->toBe([(string) $sam->id => 'a'])
        ->and($chips)->not->toBe('')
        ->and($chips)->not->toMatch('/\d/');

    $page->click('[data-testid="variants-prefer-a"]')->wait(1)->assertDontSeeIn('[data-testid="variants-pane-prefs-a"]', 'Sam');
    expect($decision->refresh()->preferences ?? [])->toBe([]);
});

it('a note pins on a variant', function () {
    decisionBrowserBindings();
    [$thread, , , $sam] = decisionWithVariants();
    $variantB = Artifact::query()->where('filename', 'board.variant-b.html')->firstOrFail();

    $page = openVariantsPreview(decisionPage(route('threads.show', $thread), $sam, 'light', 1500));
    clickWhenReady($page, '[data-testid="note-mode-toggle"]')->wait(0.3);
    $page->withinFrame(VARIANT_FRAME_B, fn ($frame) => clickWhenReady($frame, SHARED_PREVIEW_CARD));
    $page->wait(0.5)
        ->type('[data-testid="note-editor-body"]', 'Make the owner column wider.')
        ->click('[data-testid="note-editor-save"]')
        ->wait(1.5)
        ->assertPresent('[data-testid="variants-pane-b"] [data-testid="note-pin"]')
        ->assertMissing('[data-testid="variants-pane-a"] [data-testid="note-pin"]')
        ->assertNoJavaScriptErrors();

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();
    expect($note->anchor['artifactId'])->toBe($variantB->public_id);
});

it('says Yak is building a missing variant while a turn runs and that it was not built after', function () {
    decisionBrowserBindings();
    [$thread, , , $sam, $decision, $raising] = openSharedFileDecision();
    chooseDecision($thread, $sam, $decision, 'both')->assertOk();
    $build = runsAfter($thread, $raising)[0];

    $page = openVariantsPreview(decisionPage(route('threads.show', $thread), $sam, 'light', 1400))
        ->assertSeeIn('[data-testid="variants-building-b"]', 'Yak is building this for Jonas')
        ->assertSeeIn('[data-testid="variants-building-a"]', 'Yak is building this for Priya')
        ->assertAttribute('[data-testid="variants-pick-b"]', 'disabled', '')
        ->screenshot(filename: 'step-10-variants-building');

    collectVariants($thread, $build, ['board.variant-a.html']);
    test()->actingAs($sam);
    finishRecapTurn($thread, $build, 'Built one.');
    $page->wait(6)
        ->assertSeeIn('[data-testid="variants-building-b"]', 'Yak did not build this variant.')
        ->assertAttribute('[data-testid="variants-pick-b"]', 'disabled', '')
        ->assertMissing('[data-testid="variants-building-a"]')
        ->assertNoJavaScriptErrors();
});

it('shows the file again in Preview after the pick', function () {
    decisionBrowserBindings();
    [$thread, , , $sam, $decision] = decisionWithVariants();
    pickVariant($thread, $sam, $decision, 'b')->assertOk();

    openVariantsPreview(decisionPage(route('threads.show', $thread), $sam, 'light', 1400))
        ->assertPresent('[data-testid="shared-file-view"]')
        ->assertMissing('[data-testid="variants-view"]')
        ->assertNoJavaScriptErrors();
});

it('offers Show the variants on the recap of an open decision in the variants state and opens the first variant', function (string $theme) {
    decisionBrowserBindings();
    [$thread, , , $sam, $decision] = decisionWithVariants();
    $elena = User::factory()->create(['name' => 'Elena Costa']);
    recapSeen($thread, $elena);
    test()->travel(2)->minutes();
    recapComment($thread, $sam, 'Looking at both now.');

    $page = decisionPage(route('threads.show', $thread), $elena, $theme)->wait(1.5);
    $page->assertPresent('[data-testid="thread-recap-show-variants"]')
        ->screenshot(filename: "step-11-recap-show-variants-{$theme}")
        ->click('[data-testid="thread-recap-show-variants"]')->wait(1.5)
        ->assertPresent('[data-testid="thread-preview"], [data-testid="output-stage"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
