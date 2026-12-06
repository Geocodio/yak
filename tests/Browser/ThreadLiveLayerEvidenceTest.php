<?php

use App\Models\Artifact;
use App\Models\User;
use Pest\Browser\Support\Screenshot;

require_once __DIR__ . '/RealtimeReverb.php';
require_once __DIR__ . '/../Support/ReverbBundle.php';
require_once __DIR__ . '/../Support/LiveLayerHelpers.php';

/*
 * Screenshots of the live layer on output, in both themes, for the person who watches. Run with
 *   LIVE_LAYER_EVIDENCE=1 vendor/bin/pest tests/Browser/ThreadLiveLayerEvidenceTest.php
 * on the Reverb bundle. The files land in `.superpowers/sdd/.../evidence/step-8` next to the repository's parent folder.
 */
const EVIDENCE_DIRECTORY = '/Users/codemonkey/projects/yak/.superpowers/sdd/2026-12-06-multiplayer-steps-2-10/evidence/step-8';

beforeEach(function () {
    if (getenv('LIVE_LAYER_EVIDENCE') !== '1') {
        test()->markTestSkipped('Set LIVE_LAYER_EVIDENCE=1 to record the evidence screenshots.');
    }
});

/** Takes the screenshot and copies it to the evidence folder as `<state>-<theme>.png`. */
function evidenceShot(mixed $page, string $state, string $theme): void
{
    $name = "step-8-evidence-{$state}-{$theme}";
    $page->screenshot(filename: $name);

    if (! is_dir(EVIDENCE_DIRECTORY)) {
        mkdir(EVIDENCE_DIRECTORY, 0777, true);
    }

    copy(Screenshot::path($name), EVIDENCE_DIRECTORY . "/{$state}-{$theme}.png");
}

/** Priya and Jonas both on board.html in the given theme. */
function evidenceBothOnFile(Artifact $file, User $priya, User $jonas, string $url, string $theme): array
{
    $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
    $jonasPage = joinAs($jonas, $url, $theme)->resize(1280, 800);
    test()->actingAs($priya);
    openLiveFile($priyaPage, $file);
    test()->actingAs($jonas);
    openLiveFile($jonasPage, $file);
    $priyaPage->wait(1);

    return [$priyaPage, $jonasPage];
}

it('records the join chip', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url, $theme)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        $jonasPage->wait(1.5)->assertPresent(LIVE_CHIP);

        evidenceShot($jonasPage, 'join-chip', $theme);
    });
})->with(['light', 'dark']);

it('records pointers, idle, note mode and the pointer toggle', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = evidenceBothOnFile($file, $priya, $jonas, $url, $theme);

        test()->actingAs($priya);
        hoverLiveCard($priyaPage);
        waitForLive($jonasPage, LIVE_CURSOR);
        evidenceShot($jonasPage, 'cursors', $theme);
        evidenceShot($jonasPage, 'pointer-toggle-visible', $theme);

        $jonasPage->wait(4)->assertAttribute(LIVE_CURSOR, 'data-idle', 'true');
        evidenceShot($jonasPage, 'cursor-idle', $theme);

        $priyaPage->click('[data-testid="note-mode-toggle"]')->wait(0.3);
        hoverLiveCard($priyaPage);
        $jonasPage->wait(0.5)->assertAttribute(LIVE_CURSOR, 'data-mode', 'note');
        evidenceShot($jonasPage, 'cursor-note-mode', $theme);

        test()->actingAs($jonas);
        $jonasPage->click(LIVE_TOGGLE)->wait(0.5)->assertSeeIn(LIVE_TOGGLE, 'Pointer hidden');
        evidenceShot($jonasPage, 'pointer-toggle-hidden', $theme);
    });
})->with(['light', 'dark']);

it('records a draft on a file', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = evidenceBothOnFile($file, $priya, $jonas, $url, $theme);

        test()->actingAs($priya);
        startLiveDraft($priyaPage, 'Make the amount bold');
        waitForLive($jonasPage, LIVE_DRAFT)->assertSeeIn(LIVE_DRAFT, 'Make the amount bold');
        evidenceShot($jonasPage, 'draft-on-file', $theme);
    });
})->with(['light', 'dark']);

it('records a draft on a diff', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [, $priya, $jonas, $url] = liveCodeWorld();
        $priyaPage = joinAs($priya, $url, $theme)->resize(1300, 900);
        $jonasPage = joinAs($jonas, $url, $theme)->resize(1300, 900);
        test()->actingAs($priya);
        openLiveChanges($priyaPage);
        test()->actingAs($jonas);
        openLiveChanges($jonasPage);
        test()->actingAs($priya);

        startLiveLinesDraft($priyaPage, 'Use the shared date helper');
        waitForLive($jonasPage, LIVE_DRAFT)->assertSeeIn(LIVE_DRAFT, 'Use the shared date helper');
        evidenceShot($jonasPage, 'draft-on-diff', $theme);
    });
})->with(['light', 'dark']);

it('records a draft in the editor and following into it', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [, $priya, $jonas, $url] = liveSourceWorld();
        $priyaPage = joinAs($priya, $url, $theme)->resize(1300, 900);
        $jonasPage = joinAs($jonas, $url, $theme)->resize(1300, 900);
        test()->actingAs($priya);
        openLiveSource($priyaPage);
        test()->actingAs($jonas);
        openLiveSource($jonasPage);
        test()->actingAs($priya);

        $priyaPage->click('[data-testid="file-editor"] .cm-content')
            ->keys('[data-testid="file-editor"] .cm-content', ['ControlOrMeta+Home', 'ArrowDown', 'ArrowDown', 'Shift+ArrowDown', 'Shift+ArrowDown', 'Shift+End'])
            ->click('[data-testid="note-add-button"]')
            ->type('[data-testid="note-editor-body"]', 'Make these a list')
            ->wait(1);
        waitForLive($jonasPage, LIVE_DRAFT)->assertSeeIn(LIVE_DRAFT, 'Make these a list');
        evidenceShot($jonasPage, 'draft-in-editor', $theme);
    });
})->with(['light', 'dark']);

it('records following a file and following into Files', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url, $theme)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        scrollLiveFrameTo($priyaPage, 0.1);
        $priyaPage->wait(1.5);

        // The pointer cannot open this tooltip under the test driver (the rail's tooltips open), so the face gets keyboard focus, which opens it the same way.
        $jonasPage->assertAttribute(liveFace($priya), 'data-followable', 'true')->keys('[data-testid="thread-dock-toggle-preview"]', ['Shift+Tab'])->wait(1);
        expect($jonasPage->script("[...document.querySelectorAll('[role=tooltip]')].some((tooltip) => tooltip.textContent === 'Follow Priya')"))->toBeTrue();
        evidenceShot($jonasPage, 'follow-face-hover', $theme);

        $jonasPage->click(liveFace($priya))->wait(2.5)->assertPresent(LIVE_FOLLOW_CHIP);
        evidenceShot($jonasPage, 'following-file', $theme);
    });

    withReverbBundle(function () use ($theme) {
        [, $priya, $jonas, $url] = liveSourceWorld();
        $priyaPage = joinAs($priya, $url, $theme)->resize(1300, 900);
        $jonasPage = joinAs($jonas, $url, $theme)->resize(1300, 900);
        test()->actingAs($priya);
        openLiveSource($priyaPage);
        $priyaPage->wait(1);

        $jonasPage->click(liveFace($priya))->wait(2.5)->assertPresent('[data-testid="live-follow-row"]');
        evidenceShot($jonasPage, 'following-files', $theme);
    });
})->with(['light', 'dark']);

it('records one person alone on a file', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [, $priya, , $file, $url] = liveLayerWorld();
        $page = joinAs($priya, $url, $theme)->resize(1280, 800);
        openLiveFile($page, $file);
        hoverLiveCard($page);

        assertNoLiveLayer($page);
        evidenceShot($page, 'solo-file', $theme);
    });
})->with(['light', 'dark']);
