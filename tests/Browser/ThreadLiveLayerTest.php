<?php

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Models\User;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/RealtimeReverb.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';
require_once __DIR__ . '/../Support/SharedPreviewHelpers.php';
require_once __DIR__ . '/../Support/ReverbBundle.php';

const LIVE_CHIP = '[data-testid="live-join-chip"]';

/**
 * A team thread with one shared board.html collected through the product's entry point, and the two people who work in it.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: Artifact, 4: string}
 */
function liveLayerWorld(): array
{
    [$thread, $priya, $jonas, $file] = sharedPreviewWorld();

    return [$thread, $priya, $jonas, $file, "/threads/{$thread->public_id}"];
}

/** Opens Preview on the shared file through the picker, as a person does. */
function openLiveFile(mixed $page, Artifact $file): mixed
{
    return openSharedPreviewFile($page, $file);
}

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

const LIVE_CURSOR = '[data-testid="live-cursor"]';
const LIVE_TOGGLE = '[data-testid="live-pointer-toggle"]';

/** Records every whisper this page sends, with whether the pointer switch was in the page when it left. */
function recordWhispers(mixed $page, Thread $thread): void
{
    $page->script("(() => { window.__whispers = []; const channel = window.Echo.connector.pusher.channel('presence-thread-presence.{$thread->public_id}'); const trigger = channel.trigger.bind(channel); channel.trigger = (event, data) => { window.__whispers.push({ event, hasToggle: document.querySelector('[data-testid=\"live-pointer-toggle\"]') !== null, isGone: data !== null && typeof data === 'object' && data.anchor === null }); return trigger(event, data); }; })()");
}

/** @return list<array{event: string, hasToggle: bool, isGone: bool}> */
function whispersOf(mixed $page, string $event): array
{
    return $page->script("window.__whispers.filter((whisper) => whisper.event === '{$event}')");
}

/** Waits up to six seconds for a live element: whispers and the frame's measurements travel in separate hops. */
function waitForLive(mixed $page, string $selector): mixed
{
    for ($attempt = 0; $attempt < 24; $attempt++) {
        if ($page->script("document.querySelector('" . str_replace("'", "\\'", $selector) . "') !== null") === true) {
            break;
        }

        usleep(250_000);
    }

    return $page->assertPresent($selector);
}

function hoverLiveCard(mixed $page): void
{
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->hover(SHARED_PREVIEW_CARD));
    $page->wait(0.6);
}

/** Priya and Jonas both on board.html; each page is returned already on the file. */
function bothOnLiveFile(Artifact $file, User $priya, User $jonas, string $url, array $widths = [1280, 1280], array $options = []): array
{
    $priyaPage = joinAs($priya, $url, 'light', $options)->resize($widths[0], 800);
    $jonasPage = joinAs($jonas, $url, 'light', $options)->resize($widths[1], 800);
    test()->actingAs($priya);
    openLiveFile($priyaPage, $file);
    test()->actingAs($jonas);
    openLiveFile($jonasPage, $file);
    $priyaPage->wait(1);

    return [$priyaPage, $jonasPage];
}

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
        $jonasPage->assertPresent(LIVE_TOGGLE)->assertSeeIn(LIVE_TOGGLE, 'Pointer visible');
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

        $jonasPage->click(LIVE_TOGGLE)->assertSeeIn(LIVE_TOGGLE, 'Pointer hidden')->assertAttribute(LIVE_TOGGLE, 'aria-pressed', 'false');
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

const LIVE_DRAFT = '[data-testid="live-draft"]';

/** Priya turns note mode on, clicks the Meridian Clinics card and types into the editor without saving. */
function startLiveDraft(mixed $page, string $text): void
{
    if ($page->script("document.querySelector('[data-testid=\"note-mode-toggle\"]').getAttribute('aria-pressed')") !== 'true') {
        $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);
    }
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->click(SHARED_PREVIEW_CARD));
    $page->wait(0.5)->type('[data-testid="note-editor-body"]', $text)->wait(1);
}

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
