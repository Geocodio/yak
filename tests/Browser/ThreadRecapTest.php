<?php

use App\Models\Thread;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use Pest\Browser\Execution;

require_once __DIR__ . '/../Support/RecapHelpers.php';
require_once __DIR__ . '/../Helpers/BrowserHelpers.php';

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

/** Waits until the check passes: the page stores a position a moment after the person acts. */
function waitUntilStored(Closure $check): void
{
    Execution::instance()->waitForExpectation($check);
}

const RECAP_LINE = '[data-testid="thread-unread-line"]';
const RECAP_CARD = '[data-testid="thread-recap"]';

it('shows Priya the line and the card when she comes back to work that went on, and Dismiss hides the card', function () {
    [$thread, $other, $priya, $jonas] = recapBrowserThread();
    recapSeen($thread, $priya);
    $opened = readPositionOf($thread, $priya);
    test()->travel(2)->minutes();

    $page = recapPage("/threads/{$thread->public_id}", $priya);
    waitUntilPresent($page, '[data-testid="thread-conversation-scroller"]');
    $page->click("[data-testid=\"thread-title-{$other->public_id}\"]")
        ->assertPathIs("/threads/{$other->public_id}");
    // The other thread is on screen, so the page has posted where Priya left.
    waitUntilPresent($page, '[data-testid="thread-conversation-scroller"]');

    // Priya has left; the work goes on without her.
    recapFinishedAsk($thread, $jonas, "Renamed the column.\n\nThe Won column is now Closed.");
    recapComment($thread, $jonas, 'Comment 1 for the team.');
    $latest = (int) $thread->refresh()->event_sequence;
    expect($latest)->toBeGreaterThan($opened);
    test()->actingAs($priya);

    $page->click("[data-testid=\"thread-title-{$thread->public_id}\"]");
    waitUntilPresent($page, RECAP_CARD);

    $page->assertSeeIn(RECAP_LINE, 'New since you left at')
        ->assertSeeIn(RECAP_CARD, 'Since you left')
        ->assertSeeIn(RECAP_CARD, 'Jonas asked for “Change something”. Yak: “The Won column is now Closed.”')
        ->assertSeeIn(RECAP_CARD, 'commented: “Comment 1 for the team.')
        ->click('[data-testid="thread-recap-dismiss"]')
        ->assertMissing(RECAP_CARD)
        ->assertPresent(RECAP_LINE)
        ->assertNoJavaScriptErrors();

    // Priya has seen it all now: the page stored where she is.
    waitUntilStored(fn () => expect(readPositionOf($thread, $priya))->toBe($latest));
});
