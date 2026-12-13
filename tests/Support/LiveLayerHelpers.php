<?php

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/../Browser/RealtimeReverb.php';
require_once __DIR__ . '/SharedPreviewHelpers.php';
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

/** Waits until a live element is on the page: whispers and the frame's measurements travel in separate hops. */
function waitForLive(mixed $page, string $selector): mixed
{
    waitUntilPresent($page, $selector);

    return $page->assertPresent($selector);
}

/**
 * Moves the pointer over the card until `$watcher` has `$selector`: the first moves can come before the frame reports its
 * pointer, so the pointer moves between two elements while the poll pauses a quarter of a second.
 */
function hoverLiveCardUntil(mixed $page, mixed $watcher, string $selector): void
{
    for ($attempt = 0; $attempt < 40; $attempt++) {
        $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->hover($attempt % 2 === 0 ? '.cards article:nth-of-type(1) h3' : SHARED_PREVIEW_CARD));

        if ($watcher->script("document.querySelector('" . str_replace("'", "\\'", $selector) . "') !== null") === true) {
            return;
        }

        usleep(250_000);
    }

    test()->fail("{$selector} did not appear for the teammate.");
}

const LIVE_DRAFT = '[data-testid="live-draft"]';

/** Priya turns note mode on, clicks the Meridian Clinics card and types into the editor without saving. */
function startLiveDraft(mixed $page, string $text): void
{
    if ($page->script("document.querySelector('[data-testid=\"note-mode-toggle\"]').getAttribute('aria-pressed')") !== 'true') {
        $page->click('[data-testid="note-mode-toggle"]')->assertAttribute('[data-testid="note-mode-toggle"]', 'aria-pressed', 'true');
    }
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->click(SHARED_PREVIEW_CARD));
    waitUntilPresent($page, '[data-testid="note-editor-body"]');
    $page->type('[data-testid="note-editor-body"]', $text);
}

const LIVE_FOLLOW_CHIP = '[data-testid="live-follow-chip"]';
const LIVE_DOCK = '[data-testid="thread-dock"]';

/** A person's face in the header stack. */
function liveFace(User $person): string
{
    return "[data-testid=\"thread-presence\"] [data-person-id=\"{$person->id}\"]";
}

/** A person's face in the header stack once they have an output open, which a follower can click. */
function liveFaceFollowable(User $person): string
{
    return liveFace($person) . '[data-followable="true"]';
}
