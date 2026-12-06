<?php

use App\Models\Thread;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use App\Models\ThreadView;
use App\Models\User;
use App\Services\Threads\ThreadComments;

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
    \App\Models\YakTask::factory()->create(['thread_id' => $other->id, 'started_by_user_id' => $priya->id]);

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
