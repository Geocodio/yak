<?php

use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/../Support/RecapHelpers.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';

/**
 * Priya's thread A and a second thread B she can also see, built through the product's own entry points. Jonas has not
 * acted yet.
 *
 * @return array{0: Thread, 1: Thread, 2: User, 3: User}
 */
function recapBrowserThread(): array
{
    // The turn helpers push runner lines through the in-memory broker the feature suite binds.
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    app()->singleton(SandboxManager::class, FakeSandboxManager::class);

    [$thread, $priya, $jonas] = recapWorld();
    $other = Thread::factory()->create(['created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id, 'visibility' => 'team', 'title' => 'Another thread']);
    YakTask::factory()->create(['thread_id' => $other->id, 'started_by_user_id' => $priya->id]);

    return [$thread, $other, $priya, $jonas];
}

function recapPage(string $url, User $user, string $theme = 'light', int $width = 1100): mixed
{
    test()->actingAs($user);
    $pending = visit($url);

    return ($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize($width, 800);
}

/** The sequence a person's stored position holds for a thread. */
function readPositionOf(Thread $thread, User $person): ?int
{
    $stored = ThreadView::query()->where('thread_id', $thread->id)->where('user_id', $person->id)->value('last_read_sequence');

    return $stored === null ? null : (int) $stored;
}

it('stores where Priya left when she opens another thread', function () {
    [$thread, $other, $priya, $jonas] = recapBrowserThread();

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(1);
    $opened = (int) ThreadView::query()->where('thread_id', $thread->id)->where('user_id', $priya->id)->value('last_read_sequence');
    app(ThreadComments::class)->add($thread, $jonas, 'First thought.');
    app(ThreadComments::class)->add($thread, $jonas, 'Second thought.');
    $latest = (int) $thread->refresh()->event_sequence;
    expect($latest)->toBeGreaterThan($opened);

    $page->click("[data-testid=\"thread-title-{$other->public_id}\"]")->wait(2);

    expect(readPositionOf($thread, $priya))->toBe($latest);
});

it('stores where Priya left when she hides the tab', function () {
    [$thread, , $priya, $jonas] = recapBrowserThread();

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(1);
    app(ThreadComments::class)->add($thread, $jonas, 'First thought.');
    app(ThreadComments::class)->add($thread, $jonas, 'Second thought.');
    $latest = (int) $thread->refresh()->event_sequence;

    $page->script("Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' }); document.dispatchEvent(new Event('visibilitychange'));");

    $page->wait(2);

    expect(readPositionOf($thread, $priya))->toBe($latest);
});

it('posts nothing while Priya scrolls', function () {
    [$thread, , $priya] = recapBrowserThread();

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(1);
    $page->script("window.__seenPosts = 0; const original = window.fetch; window.fetch = (input, init) => { if (String(input?.url ?? input).includes('/seen')) { window.__seenPosts += 1; } return original(input, init); };");

    for ($round = 0; $round < 10; $round++) {
        $page->script("const scroller = document.querySelector('[data-testid=\"thread-conversation-scroller\"]'); scroller.scrollTop = {$round} % 2 === 0 ? 0 : scroller.scrollHeight;");
    }

    $page->wait(1);

    expect($page->script('window.__seenPosts'))->toBe(0);
});

/** Sends a comment from the composer; the page then reloads its props the way every delivered message does. */
function sendCommentFrom(mixed $page, string $text): mixed
{
    return $page->click('[data-testid="composer-mode-comment"]')
        ->type('[data-testid="thread-composer-input"]', $text)
        ->keys('[data-testid="thread-composer-input"]', 'Enter')
        ->wait(2);
}

const RECAP_LINE = '[data-testid="thread-unread-line"]';
const RECAP_CARD = '[data-testid="thread-recap"]';

/**
 * Priya has seen the thread; then Jonas asks Claude (finished with a closing line) and comments. Priya opens it next.
 *
 * @return array{0: Thread, 1: Thread, 2: User, 3: User}
 */
function returningRecapWorld(int $comments = 1): array
{
    [$thread, $other, $priya, $jonas] = recapBrowserThread();
    recapSeen($thread, $priya);
    test()->travel(2)->minutes();
    recapFinishedAsk($thread, $jonas, "Renamed the column.\n\nThe Won column is now Closed.");

    for ($number = 1; $number <= $comments; $number++) {
        recapComment($thread, $jonas, "Comment {$number} for the team, long enough to take some room in the conversation so that the page needs to scroll.");
    }

    return [$thread->refresh(), $other, $priya, $jonas];
}

it('shows Priya the line and the card when she comes back', function (string $theme) {
    [$thread, , $priya] = returningRecapWorld();

    $page = recapPage("/threads/{$thread->public_id}", $priya, $theme)->wait(1)
        ->assertPresent(RECAP_LINE)
        ->assertSeeIn(RECAP_LINE, 'New since you left at')
        ->assertSeeIn(RECAP_CARD, 'Since you left')
        ->assertSeeIn(RECAP_CARD, 'Jonas asked for “Change something”. Claude: “The Won column is now Closed.”')
        ->assertSeeIn(RECAP_CARD, 'commented: “Comment 1 for the team')
        ->assertSeeIn('[data-testid="thread-recap-now"]', 'Nothing queued. Waiting for the next request.')
        ->screenshot(filename: "step-5-returning-{$theme}")
        ->assertNoJavaScriptErrors();

    expect($page->script("[...document.querySelectorAll('[data-testid=\"thread-recap-item\"]')].map((row) => row.dataset.kind).join(',')"))->toBe('request,comment');
})->with(['light', 'dark']);

it('jumps to the first unread item', function () {
    [$thread, , $priya] = returningRecapWorld(25);

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(1)->click('[data-testid="thread-recap-jump"]')->wait(1);

    expect($page->script("(() => { const line = document.querySelector('[data-testid=\"thread-unread-line\"]').getBoundingClientRect(); const box = document.querySelector('[data-testid=\"thread-conversation-scroller\"]').getBoundingClientRect(); return line.top >= box.top && line.bottom <= box.bottom; })()"))->toBeTrue();
});

it('keeps the card and the line after the page says seen and reloads its props', function () {
    [$thread, , $priya] = returningRecapWorld();

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(2);
    expect(readPositionOf($thread, $priya))->toBe((int) $thread->event_sequence);

    sendCommentFrom($page, 'A note from Priya that reloads the page props.')
        ->assertPresent(RECAP_LINE)
        ->assertPresent(RECAP_CARD)
        ->assertNoJavaScriptErrors();
});

it('does not open a card when a comment arrives while Priya reads', function () {
    [$thread, , $priya, $jonas] = recapBrowserThread();
    recapSeen($thread, $priya);
    recapComment($thread, $jonas, 'Before Priya came back.');
    recapSeen($thread, $priya);

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(1)->assertMissing(RECAP_CARD);
    app(ThreadComments::class)->add($thread, $jonas, 'While Priya reads.');
    sendCommentFrom($page, 'A note from Priya that reloads the page props.')
        ->assertMissing(RECAP_CARD)
        ->assertMissing(RECAP_LINE)
        ->assertNoJavaScriptErrors();
});

it('hides the card on Dismiss and keeps it hidden after a reload and after Back', function (string $theme) {
    [$thread, $other, $priya] = returningRecapWorld();

    $page = recapPage("/threads/{$thread->public_id}", $priya, $theme)->wait(1)
        ->click('[data-testid="thread-recap-dismiss"]')
        ->assertMissing(RECAP_CARD)
        ->assertPresent(RECAP_LINE);
    $page->script("document.getElementById('thread-unread-line').scrollIntoView({ block: 'center' })");
    $page->wait(1)->screenshot(filename: "step-5-dismissed-{$theme}");

    sendCommentFrom($page, 'A note from Priya that reloads the page props.')->assertMissing(RECAP_CARD)->assertPresent(RECAP_LINE);

    // The page left A and comes back to it: the position was stored on leave, so Back finds nothing new and no card.
    $page->click("[data-testid=\"thread-title-{$other->public_id}\"]")->wait(2);
    $page->script('history.back()');
    $page->wait(2)->assertMissing(RECAP_CARD)->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('catches Elena up on her first visit', function (string $theme) {
    [$thread, , , $jonas] = recapBrowserThread();
    recapComment($thread, $jonas, 'Hello from Jonas.');
    $elena = User::factory()->create(['name' => 'Elena Costa']);

    recapPage("/threads/{$thread->public_id}", $elena, $theme)->wait(1)
        ->assertSeeIn(RECAP_CARD, 'Catch up, Elena')
        ->assertSeeIn(RECAP_CARD, 'Only you see this')
        ->assertMissing(RECAP_LINE)
        ->assertMissing('[data-testid="thread-recap-jump"]')
        ->assertPresent('[data-testid="thread-recap-dismiss"]')
        ->screenshot(filename: "step-5-catch-up-{$theme}")
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('shows the live queue row', function (string $theme) {
    [$thread, , $priya, $jonas] = recapBrowserThread();
    recapSeen($thread, $priya);
    test()->travel(2)->minutes();
    recapComment($thread, $jonas, 'Something new for Priya.');
    $run = recapAsk($thread->refresh(), $priya, 'Add the export');
    startRecapTurn($thread, $run);
    PendingSteeringMessage::queueFor($thread->headTask(), 'Show the full name on each card', 'slack', authorName: 'Sam Example');
    app(ThreadTurns::class)->stop($thread->refresh(), $priya);

    recapPage("/threads/{$thread->public_id}", $priya, $theme)->wait(1)
        ->assertSeeIn('[data-testid="thread-recap-now"]', 'Paused by Priya. 1 request waiting.')
        ->screenshot(filename: "step-5-paused-now-{$theme}")
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('shows nothing new to a person alone', function () {
    [$thread, , $priya] = recapBrowserThread();
    recapSeen($thread, $priya);
    ThreadView::query()->update(['last_seen_at' => now()->subDay()]);
    test()->travel(2)->minutes();
    recapFinishedAsk($thread, $priya, 'Done for you.');

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(1)
        ->assertMissing(RECAP_LINE)
        ->assertMissing(RECAP_CARD)
        ->assertNoJavaScriptErrors();

    // The page posts seen when it opens, and once more when the sidebar row of a thread with new turns arrives unread.
    expect($page->script("performance.getEntriesByType('resource').map((entry) => entry.name).filter((name) => /\\/seen/.test(name)).length"))->toBeLessThanOrEqual(2);
});

it('reads well in the app\'s embedded conversation at phone width', function (string $theme) {
    [$thread, , , $jonas] = recapBrowserThread();
    [$user, , $headers] = embedPhone();
    $thread->forceFill(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id])->save();
    recapSeen($thread->refresh(), $user);
    test()->travel(2)->minutes();
    recapFinishedAsk($thread, $jonas, "Renamed the column.\n\nThe Won column is now Closed.");
    recapComment($thread, $jonas, 'A comment for the team that is long enough to wrap onto a second line on a narrow phone screen.');

    $page = visitEmbedThread($thread, $headers, 375, 812, $theme === 'dark')->wait(1)
        ->assertPresent(RECAP_CARD)
        ->assertPresent(RECAP_LINE)
        ->screenshot(filename: "step-5-embed-phone-{$theme}")
        ->assertNoJavaScriptErrors();

    expect($page->script('document.documentElement.scrollWidth <= document.documentElement.clientWidth'))->toBeTrue();

    $page->click('[data-testid="thread-recap-dismiss"]')->assertMissing(RECAP_CARD);
})->with(['light', 'dark']);

/** Forces the tab's visibility the way the browser reports it and tells the page. */
function setTabVisibility(mixed $page, string $state): mixed
{
    $page->script("Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => '{$state}' }); document.dispatchEvent(new Event('visibilitychange'));");

    return $page;
}

/** Counts, from now on, the props reloads that ask the server for the recap. */
function countRecapReloads(mixed $page): mixed
{
    $page->script("window.__recapReloads = 0; const setHeader = XMLHttpRequest.prototype.setRequestHeader; XMLHttpRequest.prototype.setRequestHeader = function (name, value) { if (name.toLowerCase() === 'x-inertia-partial-data' && String(value).split(',').includes('recap')) { window.__recapReloads += 1; } return setHeader.call(this, name, value); }; true;");

    return $page;
}

it('keeps the position while the tab is hidden and a teammate\'s turn finishes', function () {
    [$thread, , $priya, $jonas] = recapBrowserThread();

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(1);
    setTabVisibility($page, 'hidden')->wait(1);
    $hidden = readPositionOf($thread, $priya);
    recapFinishedAsk($thread, $jonas, 'The Won column is now Closed.');
    expect((int) $thread->refresh()->event_sequence)->toBeGreaterThan($hidden);

    // The sidebar list refreshes every 5 seconds, in a hidden tab too, and brings the open thread's row back unread.
    $page->wait(8);

    expect(readPositionOf($thread, $priya))->toBe($hidden);
});

it('keeps the position when a hidden tab is closed', function () {
    [$thread, , $priya, $jonas] = recapBrowserThread();

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(1);
    setTabVisibility($page, 'hidden')->wait(1);
    $hidden = readPositionOf($thread, $priya);
    app(ThreadComments::class)->add($thread, $jonas, 'First thought.');
    app(ThreadComments::class)->add($thread, $jonas, 'Second thought.');

    $page->script("window.dispatchEvent(new PageTransitionEvent('pagehide'))");
    $page->wait(2);

    expect(readPositionOf($thread, $priya))->toBe($hidden);
});

it('shows the line and the card when Priya comes back to a tab hidden while Jonas\'s request finished', function () {
    [$thread, , $priya, $jonas] = recapBrowserThread();
    recapComment($thread, $jonas, 'Welcome to the thread.');
    recapSeen($thread, $priya);

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(1)->assertMissing(RECAP_CARD);
    countRecapReloads(setTabVisibility($page, 'hidden'))->wait(1);
    recapFinishedAsk($thread, $jonas, "Renamed the column.\n\nThe Won column is now Closed.");
    $page->wait(7);

    setTabVisibility($page, 'visible')->wait(2)
        ->assertPresent(RECAP_LINE)
        ->assertSeeIn(RECAP_CARD, 'Since you left')
        ->assertSeeIn(RECAP_CARD, 'Jonas asked for “Change something”. Claude: “The Won column is now Closed.”')
        ->assertNoJavaScriptErrors();
    expect($page->script('window.__recapReloads'))->toBe(1);

    setTabVisibility($page, 'hidden')->wait(2);

    expect(readPositionOf($thread, $priya))->toBe((int) $thread->refresh()->event_sequence);
});

it('sends no extra request when Priya comes back to a thread she works in alone', function () {
    [$thread, , $priya] = recapBrowserThread();

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(1);
    countRecapReloads(setTabVisibility($page, 'hidden'))->wait(1);

    setTabVisibility($page, 'visible')->wait(2)->assertNoJavaScriptErrors();

    expect($page->script('window.__recapReloads'))->toBe(0);
});

/** Makes the next props reload that asks for the recap fail the way a dead network reports it. */
function failNextRecapReload(mixed $page): mixed
{
    $page->script("window.__recapFailures = 0; const setHeaderForFailure = XMLHttpRequest.prototype.setRequestHeader; XMLHttpRequest.prototype.setRequestHeader = function (name, value) { if (name.toLowerCase() === 'x-inertia-partial-data' && String(value).split(',').includes('recap')) { this.__asksForRecap = true; } return setHeaderForFailure.call(this, name, value); }; const send = XMLHttpRequest.prototype.send; XMLHttpRequest.prototype.send = function (body) { if (this.__asksForRecap && window.__recapFailures === 0) { window.__recapFailures = 1; setTimeout(() => this.onerror && this.onerror(new ProgressEvent('error')), 50); return; } return send.call(this, body); }; window.__sawNetworkToast = false; new MutationObserver(() => { if (document.body.textContent.includes('Could not reach the server')) { window.__sawNetworkToast = true; } }).observe(document.body, { childList: true, subtree: true, characterData: true }); true;");

    return $page;
}

it('tries the recap again without a toast when the request on Priya\'s return fails', function () {
    [$thread, , $priya, $jonas] = recapBrowserThread();
    recapComment($thread, $jonas, 'Welcome to the thread.');
    recapSeen($thread, $priya);

    $page = recapPage("/threads/{$thread->public_id}", $priya)->wait(1)->assertMissing(RECAP_CARD);
    failNextRecapReload(countRecapReloads(setTabVisibility($page, 'hidden')))->wait(1);
    $hidden = readPositionOf($thread, $priya);
    recapFinishedAsk($thread, $jonas, "Renamed the column.\n\nThe Won column is now Closed.");
    $page->wait(7);

    setTabVisibility($page, 'visible')->wait(1);
    expect($page->script('window.__recapFailures'))->toBe(1);
    expect($page->script('window.__sawNetworkToast'))->toBeFalse();
    expect(readPositionOf($thread, $priya))->toBe($hidden);

    $page->wait(5)
        ->assertPresent(RECAP_LINE)
        ->assertSeeIn(RECAP_CARD, 'Jonas asked for “Change something”. Claude: “The Won column is now Closed.”')
        ->assertNoJavaScriptErrors();
    expect($page->script('window.__sawNetworkToast'))->toBeFalse();
    expect($page->script('window.__recapReloads'))->toBe(2);
});
