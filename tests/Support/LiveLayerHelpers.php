<?php

use App\Enums\ThreadSandboxState;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/../Browser/RealtimeReverb.php';
require_once __DIR__ . '/SharedPreviewHelpers.php';
require_once __DIR__ . '/LiveSourceSandbox.php';
require_once __DIR__ . '/../Feature/Threads/Notes/NoteTestHelpers.php';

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

const LIVE_DRAFT = '[data-testid="live-draft"]';

/** Priya turns note mode on, clicks the Meridian Clinics card and types into the editor without saving. */
function startLiveDraft(mixed $page, string $text): void
{
    if ($page->script("document.querySelector('[data-testid=\"note-mode-toggle\"]').getAttribute('aria-pressed')") !== 'true') {
        $page->click('[data-testid="note-mode-toggle"]')->wait(0.3);
    }
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => clickWhenReady($frame, SHARED_PREVIEW_CARD));
    $page->wait(0.5)->type('[data-testid="note-editor-body"]', $text)->wait(1);
}

const LIVE_CODE_PATH = 'resources/js/board/DealCard.tsx';

/**
 * A team thread with one changed file, built through the product's own entry points, and the two people who work in it.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: string}
 */
function liveCodeWorld(): array
{
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    app()->singleton(SandboxManager::class, FakeSandboxManager::class);

    [$thread, $priya, $jonas] = recapWorld();
    $diff = ThreadDiff::factory()->for($thread)->create(['files_count' => 1, 'additions' => 3, 'deletions' => 0]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => LIVE_CODE_PATH, 'additions' => 3, 'deletions' => 0, 'patch' => implode("\n", [
        '@@ -20,5 +20,8 @@',
        ' const first = 1;',
        ' const second = 2;',
        "+const stamp = toLocaleDateString('en-US', {",
        "+  month: 'short',",
        '+});',
        ' const third = 3;',
        ' const fourth = 4;',
        ' const fifth = 5;',
        '',
    ])]);

    return [$thread->refresh(), $priya, $jonas, "/threads/{$thread->public_id}"];
}

/** Opens the Changed view of Files and makes one file the active one, as a click on it in the tree does. */
function openLiveChanges(mixed $page, string $path = LIVE_CODE_PATH): mixed
{
    return $page->click('[data-testid="thread-dock-toggle-files"]')->wait(1)->click("[data-testid=\"changes-file-{$path}\"] button")->wait(1);
}

/** Selects the lines `from` to `to` on one side of the diff, with a click and a shift click. */
function selectLiveLines(mixed $page, string $side, int $from, int $to): mixed
{
    $page->click("[data-testid=\"diff-line-{$side}-{$from}\"]");

    return $to === $from ? $page : $page->withKeyDown('Shift', fn () => $page->click("[data-testid=\"diff-line-{$side}-{$to}\"]"));
}

/** Selects lines 22 to 24 of the new side, opens the note box and types without saving. */
function startLiveLinesDraft(mixed $page, string $text): void
{
    selectLiveLines($page, 'new', 22, 24);
    $page->click('[data-testid="note-add-button"]')->type('[data-testid="note-editor-body"]', $text)->wait(1);
}

/**
 * A team thread with a running sandbox that holds the given source files (`a.txt` by default).
 *
 * @param  list<string>  $paths
 * @return array{0: Thread, 1: User, 2: User, 3: string}
 */
function liveSourceWorld(array $paths = ['a.txt']): array
{
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    app()->instance(SandboxManager::class, new LiveSourceSandbox($paths));
    $thread = Thread::factory()->private($priya)->create(['visibility' => 'team', 'sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/widgets']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets']);

    return [$thread->refresh(), $priya, $jonas, "/threads/{$thread->public_id}"];
}

function openLiveSource(mixed $page): mixed
{
    return $page->click('[data-testid="thread-dock-toggle-files"]')->click('[data-testid="files-tree-item"]')->wait(1);
}

const LIVE_FOLLOW_CHIP = '[data-testid="live-follow-chip"]';
const LIVE_DOCK = '[data-testid="thread-dock"]';

/** A person's face in the header stack. */
function liveFace(User $person): string
{
    return "[data-testid=\"thread-presence\"] [data-person-id=\"{$person->id}\"]";
}

/** How far the shared file's frame is scrolled, from 0 (top) to 1 (end), as the frame measures it. */
function liveScrollFraction(mixed $page): float
{
    $fraction = 0.0;
    $page->withinFrame(SHARED_PREVIEW_FRAME, function ($frame) use (&$fraction): void {
        $fraction = (float) $frame->script('window.scrollY / (document.documentElement.scrollHeight - window.innerHeight)');
    });

    return $fraction;
}

function scrollLiveFrameTo(mixed $page, float $fraction): void
{
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->script("window.scrollTo(0, {$fraction} * (document.documentElement.scrollHeight - window.innerHeight)); true"));
}

/** Priya has the file open, scrolled to 60 percent; Jonas is on the conversation. */
function priyaScrolledOnLiveFile(Artifact $file, User $priya, User $jonas, string $url): array
{
    $priyaPage = joinAs($priya, $url)->resize(1280, 800);
    $jonasPage = joinAs($jonas, $url)->resize(1280, 800);
    test()->actingAs($priya);
    openLiveFile($priyaPage, $file);
    scrollLiveFrameTo($priyaPage, 0.6);
    $priyaPage->wait(1.5);

    return [$priyaPage, $jonasPage];
}

const LIVE_LAYER_ELEMENTS = ['live-join-chip', 'live-pointer-toggle', 'live-cursor', 'live-draft', 'live-follow-chip'];

/** Counts the pointer reports the frame sends to the page, from now on. */
function recordPointerReports(mixed $page): void
{
    $page->script("(() => { window.__pointerReports = 0; window.addEventListener('message', (event) => { if (event.data && event.data.type === 'yak.notes.pointer') { window.__pointerReports++; } }); })()");
}

/** Asserts that none of the live layer's elements is on the page. */
function assertNoLiveLayer(mixed $page): void
{
    foreach (LIVE_LAYER_ELEMENTS as $testId) {
        $page->assertMissing("[data-testid=\"{$testId}\"]");
    }
    $page->assertMissing('[data-followable]');
}

/** Hovers the card of the shared file forty times, the way a person moves over it. */
function hoverLiveCardRepeatedly(mixed $page, int $times = 40): void
{
    $page->withinFrame(SHARED_PREVIEW_FRAME, function ($frame) use ($times): void {
        for ($count = 0; $count < $times; $count++) {
            $frame->hover($count % 2 === 0 ? SHARED_PREVIEW_CARD : '.cards article:nth-of-type(1) h3');
        }
    });
    $page->wait(0.6);
}
