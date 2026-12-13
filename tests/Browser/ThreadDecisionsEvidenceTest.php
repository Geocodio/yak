<?php

use App\Models\Artifact;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use Pest\Browser\Support\Screenshot;

require_once __DIR__ . '/../Support/DecisionHelpers.php';
require_once __DIR__ . '/../Support/RecapHelpers.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';
require_once __DIR__ . '/../Support/SharedPreviewHelpers.php';

/*
 * Screenshots of the decision card, the variants and the queue parts, in both themes. Run with
 *   DECISIONS_EVIDENCE=1 DECISIONS_EVIDENCE_DIR=/path/to/folder vendor/bin/pest tests/Browser/ThreadDecisionsEvidenceTest.php
 */
beforeEach(function () {
    if (getenv('DECISIONS_EVIDENCE') !== '1' || ! getenv('DECISIONS_EVIDENCE_DIR')) {
        test()->markTestSkipped('Set DECISIONS_EVIDENCE=1 and DECISIONS_EVIDENCE_DIR to record the evidence screenshots.');
    }

    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    app()->singleton(SandboxManager::class, FakeSandboxManager::class);
});

/** Opens the thread page as one person in a theme at a width; the catch-up card is dismissed unless the shot is of it. */
function decisionEvidencePage(mixed $thread, User $person, string $theme, int $width = 1200, bool $dismissRecap = true): mixed
{
    test()->actingAs($person);
    $pending = visit(route('threads.show', $thread));
    $page = ($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize($width, 900)->wait(1.5);

    if ($dismissRecap) {
        $page->script("document.querySelector('[data-testid=\"thread-recap-dismiss\"]')?.click()");
        $page->wait(0.4);
    }

    return $page;
}

/** Brings an element into the middle of the conversation before a shot. */
function decisionEvidenceScroll(mixed $page, string $selector): mixed
{
    $page->script("document.querySelector('{$selector}')?.scrollIntoView({ block: 'center' })");

    return $page->wait(0.4);
}

/** Takes the screenshot and copies it to the evidence folder as `<state>-<theme>.png`. */
function decisionEvidenceShot(mixed $page, string $state, string $theme): void
{
    $name = "step-10-evidence-{$state}-{$theme}";
    $page->screenshot(filename: $name);
    $directory = (string) getenv('DECISIONS_EVIDENCE_DIR');

    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }

    copy(Screenshot::path($name), "{$directory}/{$state}-{$theme}.png");
}

/** The shared file's Preview target. */
function decisionEvidencePreview(mixed $page): mixed
{
    return openSharedPreviewFile($page, Artifact::query()->where('filename', 'board.html')->firstOrFail());
}

it('records the card for a shared file', function (string $theme) {
    [$thread, , , $sam] = openSharedFileDecision();
    $page = decisionEvidenceScroll(decisionEvidencePage($thread, $sam, $theme), '[data-testid="decision-card"]');
    decisionEvidenceShot($page, 'card-shared-file-open', $theme);
})->with(['light', 'dark']);

it('records the card for code and after the answer', function (string $theme) {
    [$thread, , , $sam] = decisionWorld(isRunning: false);
    $request = heldDecisionRequest($thread);
    $page = clickWhenReady(decisionEvidencePage($thread, $sam, $theme), "[data-testid=\"queued-message-raise-{$request->id}\"]");
    decisionEvidenceShot($page, 'queue-raise-form', $theme);

    $page->type('[data-testid="raise-decision-reason"]', 'Owner columns replace the stage columns.')
        ->click('[data-testid="raise-decision-submit"]')->wait(4);
    decisionEvidenceShot($page, 'queue-paused-decision', $theme);
    decisionEvidenceShot(decisionEvidenceScroll($page, '[data-testid="decision-card"]'), 'card-code-open', $theme);

    $page->click('[data-testid="decision-choice-second"]')->wait(5);
    decisionEvidenceShot(decisionEvidenceScroll($page, '[data-testid="decision-card"]'), 'card-answered', $theme);
})->with(['light', 'dark']);

it('records the variants card, Preview and the building state', function (string $theme) {
    [$thread, $priya, $jonas, $sam, $decision] = decisionWithVariants();
    preferVariant($thread, $priya, $decision, 'b')->assertOk();
    preferVariant($thread, $jonas, $decision, 'b')->assertOk();
    preferVariant($thread, $sam, $decision, 'a')->assertOk();

    $page = decisionEvidenceScroll(decisionEvidencePage($thread, $sam, $theme, 1500), '[data-testid="variants-card"]');
    decisionEvidenceShot($page, 'variants-card-waiting', $theme);
    decisionEvidenceShot(decisionEvidencePreview($page)->wait(1.5), 'preview-variants-side-by-side', $theme);
})->with(['light', 'dark']);

it('records a variant that is still being built', function (string $theme) {
    [$thread, , , $sam, $decision] = openSharedFileDecision();
    chooseDecision($thread, $sam, $decision, 'both')->assertOk();
    decisionEvidenceShot(decisionEvidencePreview(decisionEvidencePage($thread, $sam, $theme, 1400)), 'preview-variant-building', $theme);
})->with(['light', 'dark']);

it('records the outcome line of a pick and of a mix', function (string $theme, string $outcome) {
    [$thread, , , $sam, $decision] = decisionWithVariants();
    $outcome === 'pick'
        ? pickVariant($thread, $sam, $decision, 'b')->assertOk()
        : pickVariant($thread, $sam, $decision, 'mix', 'B, plus the next-step order from A')->assertOk();

    $page = decisionEvidenceScroll(decisionEvidencePage($thread, $sam, $theme), '[data-testid="decision-outcome"]');
    decisionEvidenceShot($page, "outcome-line-{$outcome}", $theme);
})->with(['light', 'dark'])->with(['pick', 'mix']);

it('records the recap of a decision', function (string $theme) {
    [$thread, , , $sam] = decisionWorld(isRunning: false);
    $elena = User::factory()->create(['name' => 'Elena Costa']);
    recapSeen($thread, $elena);
    test()->travel(2)->minutes();
    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();

    decisionEvidenceShot(decisionEvidencePage($thread, $elena, $theme, dismissRecap: false), 'recap-decision', $theme);
})->with(['light', 'dark']);

it('records the card in the phone embed at 390 px', function (string $theme) {
    [$thread, , , $sam] = openSharedFileDecision();
    [, $headers] = phoneWithHeaders(['user_id' => $sam->id]);
    $page = visitEmbedThread($thread, $headers, 390, 844, $theme === 'dark')->wait(1.5);
    decisionEvidenceShot(decisionEvidenceScroll($page, '[data-testid="decision-card"]'), 'embed-card-390', $theme);
})->with(['light', 'dark']);

it('records a thread with one person', function (string $theme) {
    [$thread, $priya] = soloWorldWithWaitingRequest();
    $page = decisionEvidencePage($thread, $priya, $theme)->assertMissing('[data-testid^="queued-message-raise-"]');
    decisionEvidenceShot($page, 'solo-queue-no-raise', $theme);
})->with(['light', 'dark']);
