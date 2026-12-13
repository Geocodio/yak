<?php

use App\Models\ThreadNote;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/RealtimeReverb.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';
require_once __DIR__ . '/../Support/SharedPreviewHelpers.php';
require_once __DIR__ . '/../Support/ReverbBundle.php';
require_once __DIR__ . '/../Support/LiveLayerHelpers.php';
require_once __DIR__ . '/../Support/AppNotesFixtures.php';
require_once __DIR__ . '/../Feature/Threads/Notes/NoteTestHelpers.php';

/*
 * The live layer of two people on the real Reverb and Redis. What each part does on its own (the chip, pointers, drafts,
 * following in every view, one person alone or in two tabs, the phone) is checked in tests/Pages/live.
 */

it('lets a teammate join a shared file from the chip, follow, and see the pointer and the note draft on the same element', function () {
    withReverbBundle(function () {
        [$thread, $priya, $jonas, $file, $url] = liveLayerWorld();
        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);

        waitForLive($jonasPage, LIVE_CHIP)->assertSeeIn(LIVE_CHIP, 'Priya is in board.html')->assertMissing('[data-testid="shared-file-view"]');
        $jonasPage->click('[data-testid="live-join-chip-button"]');
        waitUntilPresent($jonasPage, '[data-testid="shared-file-view"]');
        $jonasPage->assertMissing(LIVE_CHIP);

        $jonasPage->click(liveFace($priya));
        waitForLive($jonasPage, LIVE_FOLLOW_CHIP)->assertSeeIn(LIVE_FOLLOW_CHIP, 'Following Priya · same page')
            ->assertAttribute(LIVE_DOCK, 'data-following-person-id', (string) $priya->id);

        hoverLiveCardUntil($priyaPage, $jonasPage, LIVE_CURSOR);
        $jonasPage->assertAttribute(LIVE_CURSOR, 'data-person-id', (string) $priya->id);
        startLiveDraft($priyaPage, 'Make the amount bold');
        waitForLive($jonasPage, LIVE_DRAFT)
            ->assertSeeIn(LIVE_DRAFT, 'Priya')
            ->assertSeeIn(LIVE_DRAFT, 'writing')
            ->assertSeeIn(LIVE_DRAFT, 'Make the amount bold');

        // The pointer and the draft sit on the card that the teammate works on, in the frame of the person who follows.
        $card = null;
        $jonasPage->withinFrame(SHARED_PREVIEW_FRAME, function ($frame) use (&$card): void {
            $card = $frame->script("(() => { const box = document.querySelector('" . SHARED_PREVIEW_CARD . "').getBoundingClientRect(); return [box.left, box.top, box.right, box.bottom]; })()");
        });
        $frameBox = $jonasPage->script("(() => { const box = document.querySelector('[data-testid=\"output-frame\"]').getBoundingClientRect(); return [box.left, box.top]; })()");
        $cursor = $jonasPage->script("(() => { const box = document.querySelector('" . LIVE_CURSOR . "').getBoundingClientRect(); return [box.left, box.top]; })()");

        expect($cursor[0])->toBeGreaterThanOrEqual($frameBox[0] + $card[0] - 1)->toBeLessThanOrEqual($frameBox[0] + $card[2] + 1)
            ->and($cursor[1])->toBeGreaterThanOrEqual($frameBox[1] + $card[1] - 1)->toBeLessThanOrEqual($frameBox[1] + $card[3] + 1);

        test()->actingAs($priya);
        $priyaPage->click('[data-testid="note-editor-save"]');
        waitUntilPresent($jonasPage, LIVE_DRAFT, false);
        waitUntilPresent($priyaPage, '[data-testid="note-pin"]');

        expect(ThreadNote::query()->where('thread_id', $thread->id)->sole()->body)->toBe('Make the amount bold');
        $jonasPage->assertNoJavaScriptErrors();
    });
});

const LIVE_APP_FRAME = '[data-testid="output-frame"]';

it('follows a teammate to the page of the running app', function () {
    withReverbBundle(function () {
        [$thread, $priya, $jonas, , $url] = liveLayerWorld();
        enableAppPreview($thread);
        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        test()->actingAs($priya);
        $priyaPage->click('[data-testid="thread-dock-toggle-preview"]');
        waitUntilPresent($priyaPage, '[data-testid="output-stage"]');
        test()->actingAs($jonas);
        $jonasPage->click('[data-testid="thread-dock-toggle-preview"]');
        waitUntilPresent($jonasPage, '[data-testid="output-stage"]');

        test()->actingAs($priya);
        $priyaPage->fill('[data-testid="preview-path"]', '/contacts/northwind')->keys('[data-testid="preview-path"]', 'Enter');
        waitUntilPresent($jonasPage, liveFaceFollowable($priya));
        $jonasPage->click(liveFace($priya));

        waitForLive($jonasPage, LIVE_FOLLOW_CHIP)->assertSeeIn(LIVE_FOLLOW_CHIP, 'Following Priya · same page');
        $isOnThePage = settled($jonasPage, "document.querySelector('[data-testid=\"preview-path\"]')?.value === '/contacts/northwind'", 'true');
        expect($isOnThePage)->toBeTrue();
        $jonasPage->assertPresent('[data-testid="output-stage"]')->assertNoJavaScriptErrors();
    });
});
