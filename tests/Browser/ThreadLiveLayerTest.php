<?php

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadDiffFile;
use App\Models\ThreadNote;
use App\Models\User;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/RealtimeReverb.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';
require_once __DIR__ . '/../Support/SharedPreviewHelpers.php';
require_once __DIR__ . '/../Support/ReverbBundle.php';
require_once __DIR__ . '/../Support/LiveSourceSandbox.php';
require_once __DIR__ . '/../Support/LiveLayerHelpers.php';
require_once __DIR__ . '/../Support/AppNotesFixtures.php';
require_once __DIR__ . '/../Feature/Threads/Notes/NoteTestHelpers.php';

it('shows the chip with who is in which output and opens it on Join them', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();

        $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url, $theme)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        $jonasPage->wait(1.5);

        $jonasPage->assertPresent(LIVE_CHIP)
            ->assertSeeIn(LIVE_CHIP, 'Priya is in board.html')
            ->assertMissing('[data-testid="shared-file-view"]')
            ->screenshot(filename: "step-8-join-chip-{$theme}");

        $jonasPage->click('[data-testid="live-join-chip-button"]')->wait(1.5);

        $jonasPage->assertPresent('[data-testid="shared-file-view"]')
            ->assertMissing(LIVE_CHIP)
            ->assertNoJavaScriptErrors();
    });
})->with(['light', 'dark']);

it('tells a person who joins later where the others are', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        openLiveFile($priyaPage, $file);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        $jonasPage->wait(1.5);

        $jonasPage->assertPresent(LIVE_CHIP)->assertSeeIn(LIVE_CHIP, 'Priya is in board.html');
    });
});

it('hides the chip when the teammate closes Preview', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        $jonasPage->wait(1.5)->assertPresent(LIVE_CHIP);

        $priyaPage->click('[data-testid="thread-dock-toggle-preview"]');
        $jonasPage->wait(1.5)->assertMissing(LIVE_CHIP);
    });
});

it('shows no chip to a person who has the same output open', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        test()->actingAs($jonas);
        openLiveFile($jonasPage, $file);
        $priyaPage->wait(1.5);

        $priyaPage->assertMissing(LIVE_CHIP);
        $jonasPage->assertMissing(LIVE_CHIP);
    });
});

it('puts a teammate\'s pointer on the same element at another width and scroll', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = bothOnLiveFile($file, $priya, $jonas, $url, [1280, 1600]);

        $priyaPage->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->script('window.scrollTo(0, 200); true'));
        hoverLiveCard($priyaPage);
        waitForLive($jonasPage, LIVE_CURSOR)->assertAttribute(LIVE_CURSOR, 'data-person-id', (string) $priya->id);

        $card = null;
        $jonasPage->withinFrame(SHARED_PREVIEW_FRAME, function ($frame) use (&$card): void {
            $card = $frame->script("(() => { const box = document.querySelector('" . SHARED_PREVIEW_CARD . "').getBoundingClientRect(); return [box.left, box.top, box.right, box.bottom]; })()");
        });
        $frameBox = $jonasPage->script("(() => { const box = document.querySelector('[data-testid=\"output-frame\"]').getBoundingClientRect(); return [box.left, box.top]; })()");
        $cursor = $jonasPage->script("(() => { const box = document.querySelector('" . LIVE_CURSOR . "').getBoundingClientRect(); return [box.left, box.top]; })()");

        expect($cursor[0])->toBeGreaterThanOrEqual($frameBox[0] + $card[0] - 1)->toBeLessThanOrEqual($frameBox[0] + $card[2] + 1)
            ->and($cursor[1])->toBeGreaterThanOrEqual($frameBox[1] + $card[1] - 1)->toBeLessThanOrEqual($frameBox[1] + $card[3] + 1);
        $jonasPage->assertNoJavaScriptErrors();
    });
});

it('fades a pointer that stops and removes it when its owner leaves the file', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = bothOnLiveFile($file, $priya, $jonas, $url);

        hoverLiveCard($priyaPage);
        $jonasPage->wait(0.3)->assertAttribute(LIVE_CURSOR, 'data-idle', 'false');
        $jonasPage->wait(4)->assertAttribute(LIVE_CURSOR, 'data-idle', 'true');

        test()->actingAs($priya);
        $priyaPage->click('[data-testid="preview-target-picker"]')->click('[data-testid="preview-target-app"]');
        $jonasPage->wait(1.5)->assertMissing(LIVE_CURSOR);
    });
});

it('shows the pointer toggle before the first pointer leaves', function () {
    withReverbBundle(function () {
        [$thread, $priya, $jonas, $file, $url] = liveLayerWorld();
        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        recordWhispers($jonasPage, $thread);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        test()->actingAs($jonas);
        $jonasPage->assertMissing(LIVE_TOGGLE);
        openLiveFile($jonasPage, $file);
        $jonasPage->assertPresent(LIVE_TOGGLE)->assertAttribute(LIVE_TOGGLE, 'aria-label', 'Pointer visible');
        hoverLiveCard($jonasPage);

        $cursors = whispersOf($jonasPage, 'client-cursor');
        expect($cursors)->not->toBeEmpty()
            ->and(array_filter($cursors, fn (array $whisper): bool => ! $whisper['hasToggle']))->toBeEmpty();
    });
});

it('stops sending the pointer when Pointer visible is turned off', function () {
    withReverbBundle(function () {
        [$thread, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = bothOnLiveFile($file, $priya, $jonas, $url);
        recordWhispers($jonasPage, $thread);

        hoverLiveCard($jonasPage);
        waitForLive($priyaPage, LIVE_CURSOR);

        $jonasPage->click(LIVE_TOGGLE)->assertAttribute(LIVE_TOGGLE, 'aria-label', 'Pointer hidden')->assertAttribute(LIVE_TOGGLE, 'aria-pressed', 'false');
        $jonasPage->script('window.__whispers.length = 0');
        hoverLiveCard($jonasPage);
        $jonasPage->wait(1);

        $sent = whispersOf($jonasPage, 'client-cursor');
        expect(array_filter($sent, fn (array $whisper): bool => ! $whisper['isGone']))->toBeEmpty();
        $priyaPage->assertMissing(LIVE_CURSOR);
    });
});

it('sends no pointer while the teammate is in the conversation only', function () {
    withReverbBundle(function () {
        [$thread, $priya, $jonas, $file, $url] = liveLayerWorld();
        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        joinAs($jonas, $url)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        recordWhispers($priyaPage, $thread);

        hoverLiveCard($priyaPage);
        $priyaPage->wait(2);

        expect(whispersOf($priyaPage, 'client-cursor'))->toBeEmpty();
        $priyaPage->assertMissing(LIVE_TOGGLE);
    });
});

it('shows no pointers on Before', function () {
    withReverbBundle(function () {
        [$thread, $priya, $jonas, $file, $url] = liveLayerWorld();
        collectSharedHtml($thread->refresh(), sharedPreviewHtml('<p>Second version</p>'));
        [$priyaPage, $jonasPage] = bothOnLiveFile($file, $priya, $jonas, $url);
        recordWhispers($jonasPage, $thread);

        test()->actingAs($priya);
        $priyaPage->click('[data-testid="shared-file-before"]')->wait(1);
        test()->actingAs($jonas);
        $jonasPage->click('[data-testid="shared-file-before"]')->wait(1);
        $jonasPage->script('window.__whispers.length = 0');
        hoverLiveCard($jonasPage);
        $priyaPage->wait(0.5);

        expect(whispersOf($jonasPage, 'client-cursor'))->toBeEmpty();
        $priyaPage->assertMissing(LIVE_CURSOR)->assertMissing(LIVE_TOGGLE);
    });
});

it('shows the cursor with its note marker while its owner is in note mode', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = bothOnLiveFile($file, $priya, $jonas, $url);

        test()->actingAs($priya);
        $priyaPage->click('[data-testid="note-mode-toggle"]')->wait(0.3);
        hoverLiveCard($priyaPage);

        waitForLive($jonasPage, LIVE_CURSOR);
        $jonasPage->assertAttribute(LIVE_CURSOR, 'data-mode', 'note')->assertPresent(LIVE_CURSOR . ' .live-cursor-note')
            ->screenshot(filename: "step-8-cursor-{$theme}")
            ->assertNoJavaScriptErrors();
    });
})->with(['light']);

it('jumps without a glide when the person prefers reduced motion', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = bothOnLiveFile($file, $priya, $jonas, $url, [1280, 1280], ['reducedMotion' => 'reduce']);

        hoverLiveCard($priyaPage);
        waitForLive($jonasPage, LIVE_CURSOR);

        // The page's reduced-motion reset rounds every duration down to a hundred thousandth of a second.
        expect((float) $jonasPage->script("getComputedStyle(document.querySelector('" . LIVE_CURSOR . "')).transitionDuration"))->toBeLessThan(0.001);
    });
});

it('shows a teammate\'s note draft on the output as it is typed', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [$thread, $priya, $jonas, $file, $url] = liveLayerWorld();
        $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url, $theme)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        test()->actingAs($jonas);
        openLiveFile($jonasPage, $file);
        test()->actingAs($priya);

        startLiveDraft($priyaPage, 'Make the amount bold');

        waitForLive($jonasPage, LIVE_DRAFT)
            ->assertSeeIn(LIVE_DRAFT, 'Priya')
            ->assertSeeIn(LIVE_DRAFT, 'writing')
            ->assertSeeIn(LIVE_DRAFT, 'Make the amount bold')
            ->assertAttribute(LIVE_DRAFT, 'data-person-id', (string) $priya->id)
            ->screenshot(filename: "step-8-draft-{$theme}");

        $priyaPage->click('[data-testid="note-editor-save"]')->wait(1.5);
        $jonasPage->assertMissing(LIVE_DRAFT);
        $priyaPage->assertPresent('[data-testid="note-pin"]');
        expect(ThreadNote::query()->where('thread_id', $thread->id)->sole()->body)->toBe('Make the amount bold');
    });
})->with(['light', 'dark']);

it('shows a teammate\'s note draft on the output and nowhere else', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = bothOnLiveFile($file, $priya, $jonas, $url);

        test()->actingAs($priya);
        startLiveDraft($priyaPage, 'Secret wording for the card');
        hoverLiveCard($priyaPage);
        waitForLive($jonasPage, LIVE_DRAFT);

        $leaks = $jonasPage->script("(() => ['thread-conversation', 'thread-composer', 'thread-typing', 'thread-header'].flatMap((id) => [...document.querySelectorAll('[data-testid=\"' + id + '\"]')]).filter((node) => node.textContent.includes('Secret wording') || (node.value ?? '').includes('Secret') || node.querySelector('[data-testid=\"live-draft\"], [data-testid=\"live-cursor\"]') !== null).length)()");
        expect($leaks)->toBe(0);
        expect($jonasPage->script("document.querySelector('[data-testid=\"thread-composer-input\"]').value"))->toBe('');
    });
});

it('removes the draft when its author cancels or closes the page', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = bothOnLiveFile($file, $priya, $jonas, $url);

        test()->actingAs($priya);
        startLiveDraft($priyaPage, 'First thought');
        waitForLive($jonasPage, LIVE_DRAFT);
        $priyaPage->click('[data-testid="note-editor-cancel"]');
        $jonasPage->wait(1)->assertMissing(LIVE_DRAFT);

        startLiveDraft($priyaPage, 'Second thought');
        waitForLive($jonasPage, LIVE_DRAFT);
        $priyaPage->navigate('/settings');
        $jonasPage->wait(3)->assertMissing(LIVE_DRAFT);
    });
});

it('shows markup typed into a draft as text', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = bothOnLiveFile($file, $priya, $jonas, $url);

        test()->actingAs($priya);
        startLiveDraft($priyaPage, '<b>x</b>');

        $jonasPage->assertSeeIn(LIVE_DRAFT, '<b>x</b>')->assertMissing(LIVE_DRAFT . ' b');
    });
});

it('shows a teammate\'s note draft on a diff line while it is typed', function () {
    withReverbBundle(function () {
        [$thread, $priya, $jonas, $url] = liveCodeWorld();
        $priyaPage = joinAs($priya, $url)->resize(1300, 900);
        $jonasPage = joinAs($jonas, $url)->resize(1300, 900);
        test()->actingAs($priya);
        openLiveChanges($priyaPage);
        test()->actingAs($jonas);
        openLiveChanges($jonasPage);
        test()->actingAs($priya);

        startLiveLinesDraft($priyaPage, 'Use the shared date helper');

        waitForLive($jonasPage, LIVE_DRAFT)
            ->assertSeeIn(LIVE_DRAFT, 'Priya')
            ->assertSeeIn(LIVE_DRAFT, 'writing')
            ->assertSeeIn(LIVE_DRAFT, 'Use the shared date helper')
            ->screenshot(filename: 'step-8-draft-diff');
        expect($jonasPage->script("document.querySelector('[data-testid=\"thread-conversation\"]')?.textContent.includes('shared date helper') ?? false"))->toBeFalse();
        expect($jonasPage->script("document.querySelector('[data-testid=\"note-editor\"]')"))->toBeNull();

        $priyaPage->click('[data-testid="note-editor-cancel"]')->wait(1);
        $jonasPage->assertMissing(LIVE_DRAFT);
        expect(ThreadNote::query()->where('thread_id', $thread->id)->count())->toBe(0);
    });
});

it('shows no draft from a teammate who has another file open', function () {
    withReverbBundle(function () {
        [$thread, $priya, $jonas, $url] = liveCodeWorld();
        $diff = $thread->diff()->firstOrFail();
        ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'resources/js/board/Other.tsx', 'additions' => 1, 'deletions' => 0, 'patch' => "@@ -1,1 +1,2 @@\n a\n+b\n"]);
        $priyaPage = joinAs($priya, $url)->resize(1300, 900);
        $jonasPage = joinAs($jonas, $url)->resize(1300, 900);
        test()->actingAs($priya);
        openLiveChanges($priyaPage);
        test()->actingAs($jonas);
        openLiveChanges($jonasPage);
        $jonasPage->click('[data-testid="changes-file-resources/js/board/Other.tsx"] button')->wait(1);
        test()->actingAs($priya);

        startLiveLinesDraft($priyaPage, 'Not for Jonas to see');
        $jonasPage->wait(1.5)->assertMissing(LIVE_DRAFT);
    });
});

it('shows a teammate\'s note draft in the source editor while it is typed', function () {
    withReverbBundle(function () {
        [$thread, $priya, $jonas, $url] = liveSourceWorld();
        $priyaPage = joinAs($priya, $url)->resize(1300, 900);
        $jonasPage = joinAs($jonas, $url)->resize(1300, 900);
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

        waitForLive($jonasPage, LIVE_DRAFT)
            ->assertSeeIn(LIVE_DRAFT, 'Priya')
            ->assertSeeIn(LIVE_DRAFT, 'Make these a list')
            ->screenshot(filename: 'step-8-draft-source');
        expect($jonasPage->script("document.querySelector('[data-testid=\"thread-conversation\"]')?.textContent.includes('Make these a list') ?? false"))->toBeFalse();

        $priyaPage->click('[data-testid="note-editor-cancel"]')->wait(1);
        $jonasPage->assertMissing(LIVE_DRAFT);
        expect(ThreadNote::query()->where('thread_id', $thread->id)->count())->toBe(0);
    });
});

it('follows a teammate onto the file they have open and shares their scroll', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = priyaScrolledOnLiveFile($file, $priya, $jonas, $url);

        $jonasPage->assertAttribute(liveFace($priya), 'data-followable', 'true')->click(liveFace($priya))->wait(2.5);

        $jonasPage->assertPresent(LIVE_FOLLOW_CHIP)
            ->assertSeeIn(LIVE_FOLLOW_CHIP, 'Following Priya · same page')
            ->assertAttribute(LIVE_DOCK, 'data-following-person-id', (string) $priya->id)
            ->assertPresent('[data-testid="shared-file-view"]')
            ->screenshot(filename: 'step-8-follow-file');
        expect(abs(liveScrollFraction($jonasPage) - 0.6))->toBeLessThan(0.05);

        scrollLiveFrameTo($priyaPage, 0.0);
        $jonasPage->wait(2);
        expect(liveScrollFraction($jonasPage))->toBeLessThan(0.05);
    });
});

it('ends following with one click on Stop or on the same face', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = priyaScrolledOnLiveFile($file, $priya, $jonas, $url);

        $jonasPage->click(liveFace($priya))->wait(2.5)->assertPresent(LIVE_FOLLOW_CHIP);
        $jonasPage->click('[data-testid="live-follow-stop"]')->wait(0.5)->assertMissing(LIVE_FOLLOW_CHIP);
        $jonasPage->assertAttributeMissing(LIVE_DOCK, 'data-following-person-id');
        $position = liveScrollFraction($jonasPage);
        scrollLiveFrameTo($priyaPage, 0.1);
        $jonasPage->wait(1.5);
        expect(abs(liveScrollFraction($jonasPage) - $position))->toBeLessThan(0.02);

        $jonasPage->click(liveFace($priya))->wait(1.5)->assertPresent(LIVE_FOLLOW_CHIP);
        $jonasPage->click(liveFace($priya))->wait(0.5)->assertMissing(LIVE_FOLLOW_CHIP);
    });
});

it('ends following when the person picks another target', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [, $jonasPage] = priyaScrolledOnLiveFile($file, $priya, $jonas, $url);

        $jonasPage->click(liveFace($priya))->wait(2.5)->assertPresent(LIVE_FOLLOW_CHIP);
        $jonasPage->click('[data-testid="preview-target-picker"]')->click('[data-testid="preview-target-app"]')->wait(0.5);

        $jonasPage->assertMissing(LIVE_FOLLOW_CHIP)->assertAttributeMissing(LIVE_DOCK, 'data-following-person-id');
    });
});

it('ends following when the person closes the view', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [, $jonasPage] = priyaScrolledOnLiveFile($file, $priya, $jonas, $url);

        $jonasPage->click(liveFace($priya))->wait(2.5)->assertPresent(LIVE_FOLLOW_CHIP);
        $jonasPage->click('[data-testid="thread-dock-toggle-preview"]')->wait(0.5)->assertMissing(LIVE_FOLLOW_CHIP)->assertMissing(LIVE_DOCK);
        $jonasPage->wait(1.5)->assertMissing(LIVE_DOCK);
    });
});

it('ends following and clears the cursor when the teammate leaves', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        [$priyaPage, $jonasPage] = priyaScrolledOnLiveFile($file, $priya, $jonas, $url);
        test()->actingAs($priya);

        $jonasPage->click(liveFace($priya))->wait(2.5);
        hoverLiveCard($priyaPage);
        waitForLive($jonasPage, LIVE_CURSOR);
        $jonasPage->assertPresent(LIVE_FOLLOW_CHIP);

        $priyaPage->navigate('/settings');
        $jonasPage->wait(2);

        $jonasPage->assertMissing(LIVE_FOLLOW_CHIP)->assertMissing(LIVE_CURSOR)->assertAttributeMissing(LIVE_DOCK, 'data-following-person-id');
    });
});

it('does not offer to follow a teammate who has no output open', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, , $url] = liveLayerWorld();
        joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800)->wait(1.5);

        $jonasPage->assertPresent(liveFace($priya))->assertAttributeMissing(liveFace($priya), 'data-followable');
    });
});

it('follows a teammate into a code file', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $url] = liveSourceWorld();
        $priyaPage = joinAs($priya, $url)->resize(1300, 900);
        $jonasPage = joinAs($jonas, $url)->resize(1300, 900);
        test()->actingAs($priya);
        openLiveSource($priyaPage);
        $priyaPage->wait(1);

        $jonasPage->click(liveFace($priya))->wait(2.5);

        $jonasPage->assertPresent('[data-testid="file-editor"]')
            ->assertSeeIn('[data-testid="file-editor"]', 'three')
            ->assertPresent(LIVE_FOLLOW_CHIP)
            ->assertSeeIn(LIVE_FOLLOW_CHIP, 'Following Priya · same page');
    });
});

it('keeps following while the teammate opens another source file', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $url] = liveSourceWorld(['a.txt', 'b.txt']);
        $priyaPage = joinAs($priya, $url)->resize(1300, 900);
        $jonasPage = joinAs($jonas, $url)->resize(1300, 900);
        test()->actingAs($priya);
        $priyaPage->click('[data-testid="thread-dock-toggle-files"]')->click('[data-testid="files-tree-item"][data-path="a.txt"]')->wait(1.5);

        $jonasPage->click(liveFace($priya))->wait(2.5);
        $jonasPage->assertPresent(LIVE_FOLLOW_CHIP)->assertSeeIn('[data-testid="files-open-path"]', 'a.txt');

        $priyaPage->click('[data-testid="files-tree-item"][data-path="b.txt"]');
        $jonasPage->wait(2.5);

        $jonasPage->assertPresent(LIVE_FOLLOW_CHIP)
            ->assertAttribute(LIVE_DOCK, 'data-following-person-id', (string) $priya->id)
            ->assertSeeIn('[data-testid="files-open-path"]', 'b.txt')
            ->assertNoJavaScriptErrors();
    });
});

it('follows a teammate to the running app address', function () {
    withReverbBundle(function () {
        config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
        [$thread, $priya, $jonas, , $url] = liveLayerWorld();
        $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running])->save();
        Cache::put("thread-preview:state:{$thread->id}", 'ready');
        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        test()->actingAs($priya);
        $priyaPage->click('[data-testid="thread-dock-toggle-preview"]')->wait(1)->fill('[data-testid="preview-path"]', '/deals')->keys('[data-testid="preview-path"]', 'Enter')->wait(1.5);

        $jonasPage->click(liveFace($priya))->wait(2.5);

        $jonasPage->assertPresent('[data-testid="preview-panel"]')
            ->assertValue('[data-testid="preview-path"]', '/deals')
            ->assertPresent(LIVE_FOLLOW_CHIP);
    });
});

it('sends nothing and shows nothing new to a person alone on a shared file', function () {
    withReverbBundle(function () {
        [$thread, $priya, , $file, $url] = liveLayerWorld();
        $page = joinAs($priya, $url)->resize(1280, 800);
        openLiveFile($page, $file);
        recordWhispers($page, $thread);
        recordPointerReports($page);

        hoverLiveCardRepeatedly($page);
        startLiveDraft($page, 'A note typed alone');
        $page->click('[data-testid="note-editor-save"]')->wait(1);
        $page->click('[data-testid="note-mode-toggle"]')->wait(0.5);
        hoverLiveCardRepeatedly($page, 10);

        expect($page->script('window.__whispers.length'))->toBe(0)
            ->and($page->script('window.__pointerReports'))->toBe(0);
        assertNoLiveLayer($page);
        $page->assertPresent('[data-testid="note-pin"]')->screenshot(filename: 'step-8-solo-file')->assertNoJavaScriptErrors();
    });
});

it('sends nothing for a code draft typed by a person alone', function () {
    withReverbBundle(function () {
        [$thread, $priya, , $url] = liveSourceWorld();
        $page = joinAs($priya, $url)->resize(1300, 900);
        openLiveSource($page);
        recordWhispers($page, $thread);

        $page->click('[data-testid="file-editor"] .cm-content')
            ->keys('[data-testid="file-editor"] .cm-content', ['ControlOrMeta+Home', 'ArrowDown', 'Shift+ArrowDown', 'Shift+End'])
            ->click('[data-testid="note-add-button"]')
            ->type('[data-testid="note-editor-body"]', 'A code note typed alone')
            ->wait(1);

        expect($page->script('window.__whispers.length'))->toBe(0);
        assertNoLiveLayer($page);
        $page->assertNoJavaScriptErrors();
    });
});

it('sends nothing to the channel for one person in two tabs', function () {
    withReverbBundle(function () {
        [$thread, $priya, , $file, $url] = liveLayerWorld();
        $first = joinAs($priya, $url)->resize(1280, 800);
        $second = joinAs($priya, $url)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($first, $file);
        openLiveFile($second, $file);
        recordWhispers($first, $thread);
        recordWhispers($second, $thread);
        recordPointerReports($first);

        hoverLiveCardRepeatedly($first, 20);
        startLiveDraft($first, 'Typed in the first tab');
        $second->wait(1);

        expect($first->script('window.__whispers.length'))->toBe(0)
            ->and($second->script('window.__whispers.length'))->toBe(0)
            ->and($first->script('window.__pointerReports'))->toBe(0);
        assertNoLiveLayer($first);
        assertNoLiveLayer($second);
    });
});

it('shows no live layer and no error without realtime', function () {
    if (realtimeBundleIsBuilt()) {
        test()->markTestSkipped('This test needs the normal bundle, built without Reverb variables.');
    }

    [, $priya, , $file, $url] = liveLayerWorld();
    test()->actingAs($priya);
    $page = visit($url)->resize(1280, 800);
    openLiveFile($page, $file);

    hoverLiveCardRepeatedly($page, 10);
    startLiveDraft($page, 'A note without realtime');
    $page->click('[data-testid="note-editor-save"]')->wait(1);

    assertNoLiveLayer($page);
    $page->assertPresent('[data-testid="note-pin"]')->assertNoJavaScriptErrors();
});

it('joins a teammate from a phone with one tap', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();

        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url, options: ['hasTouch' => true])->resize(390, 844);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);

        clickWhenReady($jonasPage, '[data-testid="live-join-chip-button"]')
            ->wait(1.5)
            ->assertVisible('[data-testid="shared-file-view"]')
            ->assertNoJavaScriptErrors();
    });
});

it('keeps the live layer out of the phone web view', function () {
    withReverbBundle(function () {
        [$thread, $headers] = embedQuestionThread();

        $page = visitEmbedThread($thread, $headers)->wait(2);
        $channels = $page->script('Object.keys(window.Echo?.connector?.channels ?? {})');

        expect(array_values(array_filter($channels, fn (string $name) => str_contains($name, 'presence'))))->toBe([]);
        assertNoLiveLayer($page);
        $page->assertNoJavaScriptErrors();
    });
});

/** The thread's running app is up, so the picker offers it and a frame shows it. */
function liveAppReady(Thread $thread): void
{
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running])->save();
    Cache::put("thread-preview:state:{$thread->id}", 'ready');
}

/** Picks a target in the Preview picker of a page whose Preview is already open. */
function pickLiveTarget(mixed $page, string $target): mixed
{
    return $page->click('[data-testid="preview-target-picker"]')->click("[data-testid=\"preview-target-{$target}\"]")->wait(1.5);
}

it('keeps following while the teammate moves from a file to the running app and back', function () {
    withReverbBundle(function () {
        [$thread, $priya, $jonas, $file, $url] = liveLayerWorld();
        liveAppReady($thread);
        [$priyaPage, $jonasPage] = priyaScrolledOnLiveFile($file, $priya, $jonas, $url);

        $jonasPage->click(liveFace($priya))->wait(2.5)->assertPresent(LIVE_FOLLOW_CHIP)->assertPresent('[data-testid="shared-file-view"]');

        test()->actingAs($priya);
        pickLiveTarget($priyaPage, 'app');
        $jonasPage->wait(2);
        $jonasPage->assertPresent(LIVE_FOLLOW_CHIP)
            ->assertAttribute(LIVE_DOCK, 'data-following-person-id', (string) $priya->id)
            ->assertMissing('[data-testid="shared-file-view"]')
            ->assertPresent('[data-testid="preview-path"]');

        pickLiveTarget($priyaPage, "file:{$file->public_id}");
        $jonasPage->wait(2);
        $jonasPage->assertPresent(LIVE_FOLLOW_CHIP)->assertPresent('[data-testid="shared-file-view"]')->assertNoJavaScriptErrors();
    });
});

it('shows no draft from a teammate who left the file with a draft open and came back', function () {
    withReverbBundle(function () {
        [$thread, $priya, $jonas, $file, $url] = liveLayerWorld();
        liveAppReady($thread);
        [$priyaPage, $jonasPage] = bothOnLiveFile($file, $priya, $jonas, $url);
        test()->actingAs($priya);

        startLiveDraft($priyaPage, 'Ghost draft text');
        waitForLive($jonasPage, LIVE_DRAFT)->assertSeeIn(LIVE_DRAFT, 'Ghost draft text');

        pickLiveTarget($priyaPage, 'app');
        pickLiveTarget($priyaPage, "file:{$file->public_id}");
        $jonasPage->wait(2);

        $priyaPage->assertMissing('[data-testid="note-editor-body"]');
        $jonasPage->assertMissing(LIVE_DRAFT)->assertDontSee('Ghost draft text');
    });
});

it('offers Follow Priya on hover and the name again once she closes the output, on the same face', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800)->wait(1.5);
        $face = liveFace($priya);
        $jonasPage->script("window.__face = document.querySelector('" . addslashes($face) . "'); true");

        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        $jonasPage->wait(1.5)->assertAttribute($face, 'data-followable', 'true');
        expect($jonasPage->script("document.querySelector('" . addslashes($face) . "') === window.__face"))->toBeTrue();

        $jonasPage->hover($face)->wait(1);
        $jonasPage->assertPresent('[role="tooltip"]')->assertSeeIn('[role="tooltip"]', 'Follow Priya');
        $jonasPage->hover('[data-testid="thread-composer-input"]')->wait(0.5);

        $priyaPage->click('[data-testid="thread-dock-toggle-preview"]');
        $jonasPage->wait(1.5)->assertAttributeMissing($face, 'data-followable');
        expect($jonasPage->script("document.querySelector('" . addslashes($face) . "') === window.__face"))->toBeTrue();

        $jonasPage->hover($face)->wait(1);
        $jonasPage->assertPresent('[role="tooltip"]')->assertSeeIn('[role="tooltip"]', 'Priya Nair');
    });
});

it('keeps the end of the conversation clear of the Join them chip', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $file, $url] = liveLayerWorld();
        $priyaPage = joinAs($priya, $url)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        $jonasPage->wait(1.5)->assertPresent(LIVE_CHIP);

        $gap = "(() => { const composer = document.querySelector('[data-testid=\"thread-composer\"]'); const above = composer.previousElementSibling; return document.querySelector('[data-testid=\"live-join-chip\"]').getBoundingClientRect().top - above.getBoundingClientRect().bottom; })()";
        expect($jonasPage->script($gap))->toBeGreaterThanOrEqual(0);

        $priyaPage->type('[data-testid="thread-composer-input"]', 'a question');
        $jonasPage->wait(1.5)->assertPresent('[data-testid="thread-typing"]')->assertPresent(LIVE_CHIP);
        expect($jonasPage->script($gap))->toBeGreaterThanOrEqual(0);
    });
});

const LIVE_APP_FRAME = '[data-testid="output-frame"]';

/**
 * Priya and Jonas on a thread whose preview is ready on the app fixture, notes on the running app on.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: string}
 */
function liveAppWorld(): array
{
    [$thread, $priya, $jonas, , $url] = liveLayerWorld();

    return [enableAppPreview($thread), $priya, $jonas, $url];
}

/** Both people open Preview, which frames the running app at its root page. */
function bothOnLiveApp(User $priya, User $jonas, string $url): array
{
    $priyaPage = joinAs($priya, $url)->resize(1280, 800);
    $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
    test()->actingAs($priya);
    $priyaPage->click('[data-testid="thread-dock-toggle-preview"]')->wait(2);
    test()->actingAs($jonas);
    $jonasPage->click('[data-testid="thread-dock-toggle-preview"]')->wait(2);
    $priyaPage->wait(1);
    test()->actingAs($priya);

    return [$priyaPage, $jonasPage];
}

it('shows a teammate\'s pointer on the running app', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $url] = liveAppWorld();
        [$priyaPage, $jonasPage] = bothOnLiveApp($priya, $jonas, $url);

        $priyaPage->withinFrame(LIVE_APP_FRAME, fn ($frame) => $frame->hover('#marta'));
        $priyaPage->wait(0.6);

        waitForLive($jonasPage, LIVE_CURSOR)->assertAttribute(LIVE_CURSOR, 'data-person-id', (string) $priya->id)
            ->assertSeeIn(LIVE_CURSOR, 'Priya')
            ->assertAttribute(LIVE_TOGGLE, 'aria-label', 'Pointer visible')
            ->assertNoJavaScriptErrors();
    });
});

it('sends nothing and shows nothing new to a person alone on the running app', function () {
    withReverbBundle(function () {
        [$thread, $priya, , $url] = liveAppWorld();
        $page = joinAs($priya, $url)->resize(1280, 800);
        $page->click('[data-testid="thread-dock-toggle-preview"]')->wait(2);
        recordWhispers($page, $thread);

        $page->withinFrame(LIVE_APP_FRAME, fn ($frame) => $frame->hover('#marta'));
        $page->wait(0.6);
        $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);
        $page->withinFrame(LIVE_APP_FRAME, fn ($frame) => clickWhenReady($frame, '#marta'));
        $page->wait(0.5)->type('[data-testid="note-editor-body"]', 'A note typed alone')->wait(1);
        $page->click('[data-testid="note-editor-save"]')->wait(1);

        expect($page->script('window.__whispers.length'))->toBe(0);
        assertNoLiveLayer($page);
        $page->assertMissing(LIVE_TOGGLE)->assertPresent('[data-testid="note-pin"]')->assertNoJavaScriptErrors();
    });
});

it('follows a teammate to the page of the running app and shares nothing else', function () {
    withReverbBundle(function () {
        [, $priya, $jonas, $url] = liveAppWorld();
        [$priyaPage, $jonasPage] = bothOnLiveApp($priya, $jonas, $url);
        $priyaPage->fill('[data-testid="preview-path"]', '/contacts/northwind')->keys('[data-testid="preview-path"]', 'Enter')->wait(1.5);

        $jonasPage->click(liveFace($priya))->wait(2.5);

        $jonasPage->assertPresent('[data-testid="output-stage"]')
            ->assertValue('[data-testid="preview-path"]', '/contacts/northwind')
            ->assertSeeIn(LIVE_FOLLOW_CHIP, 'Following Priya · same page')
            ->assertNoJavaScriptErrors();
    });
});

it('counts a teammate\'s note that is still being written in the tray', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [$thread, $priya, $jonas, $file, $url] = liveLayerWorld();
        postNote($thread, $jonas, sharedFileNotePayload($file->refresh(), ['body' => 'Make this card wider.', 'anchor' => ['selector' => '.cards article:nth-of-type(2) h3', 'tag' => 'h3', 'text' => 'Meridian Clinics']]))->assertCreated();
        $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url, $theme)->resize(1280, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        test()->actingAs($jonas);
        openLiveFile($jonasPage, $file);
        $jonasPage->wait(1)->assertSeeIn('[data-testid="notes-tray"]', 'for Yak')->assertMissing('[data-testid="notes-tray-writing"]');
        test()->actingAs($priya);

        startLiveDraft($priyaPage, 'Make the amount bold');

        waitForLive($jonasPage, '[data-testid="notes-tray-writing"]')
            ->assertSeeIn('[data-testid="notes-tray"]', '1 ready, 1 still being written')
            ->screenshot(filename: "step-11-tray-writing-{$theme}");

        $priyaPage->click('[data-testid="note-editor-save"]')->wait(1.5);
        $jonasPage->assertMissing('[data-testid="notes-tray-writing"]')->assertSeeIn('[data-testid="notes-tray"]', 'for Yak');
    });
})->with(['light', 'dark']);

it('keeps the Preview bar on one line at 1280 px with two people on the running app', function (string $theme) {
    withReverbBundle(function () use ($theme) {
        [$thread, $priya, $jonas, , $url] = liveLayerWorld();
        enableAppPreview($thread);
        $priyaPage = joinAs($priya, $url, $theme)->resize(1280, 800);
        $jonasPage = joinAs($jonas, $url, $theme)->resize(1280, 800);
        test()->actingAs($priya);
        $priyaPage->click('[data-testid="thread-dock-toggle-preview"]')->wait(2);
        test()->actingAs($jonas);
        $jonasPage->click('[data-testid="thread-dock-toggle-preview"]')->wait(2);

        $jonasPage->assertPresent(LIVE_TOGGLE)->screenshot(filename: "step-11-preview-bar-{$theme}")
            ->assertScript("document.querySelector('[data-testid=\"preview-toolbar\"]').offsetHeight < 52", true)
            ->assertScript("(() => { const toolbar = document.querySelector('[data-testid=\"preview-toolbar\"]'); return toolbar.scrollWidth <= toolbar.clientWidth && document.querySelector('[data-testid=\"preview-path\"]').getBoundingClientRect().width >= 24; })()", true);
    });
})->with(['light', 'dark']);
