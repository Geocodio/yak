<?php

use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;

require_once __DIR__ . '/../Feature/Threads/Realtime/RealtimeRedis.php';
require_once __DIR__ . '/RealtimeReverb.php';

function publishAssistantText(ThreadEventPublisher $publisher, int $threadId, string $messageId): void
{
    $publisher->append($threadId, 'entry', ['role' => 'assistant', 'messageId' => $messageId, 'blocks' => [['type' => 'text', 'text' => "text of {$messageId}"]]]);
}

function threadEventStateScript(string $attribute): string
{
    return "document.querySelector('[data-testid=\"thread-event-state\"]').getAttribute('{$attribute}')";
}

it('shows live updates and catches up after a reconnect', function () {
    needRealtimeBundle();
    useThrowawayRedis();
    $reverb = useRealtimeReverb();

    try {
        $user = User::factory()->create();
        $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
        $publisher = app(ThreadEventPublisher::class);
        $this->actingAs($user);

        foreach (['m1', 'm2', 'm3'] as $messageId) {
            publishAssistantText($publisher, $thread->id, $messageId);
        }

        $page = visit("/threads/{$thread->public_id}");
        waitUntilPresent($page, '[data-testid="thread-event-state"]');
        settled($page, threadEventStateScript('data-status') . " === 'live'", 'true');
        $page->assertScript(threadEventStateScript('data-item-keys'), 'm1:0,m2:0,m3:0')
            ->assertScript(threadEventStateScript('data-last-sequence'), '3')
            ->assertScript(threadEventStateScript('data-status'), 'live');

        publishAssistantText($publisher, $thread->id, 'm4');
        settled($page, threadEventStateScript('data-last-sequence') . " === '4'", 'true');
        $page->assertScript(threadEventStateScript('data-item-keys'), 'm1:0,m2:0,m3:0,m4:0');

        // The poll over HTTP would make the feed live again while the socket is down, so the event requests fail until the reconnect and the page stays offline.
        $page->script("window.realFetch = window.fetch; window.fetch = (url, options) => String(url).includes('/events') ? Promise.reject(new TypeError('Failed to fetch')) : window.realFetch(url, options); window.Echo.connector.pusher.disconnect()");
        settled($page, threadEventStateScript('data-status') . " === 'offline'", 'true');
        $page->assertScript(threadEventStateScript('data-status'), 'offline');

        foreach (['m5', 'm6', 'm7'] as $messageId) {
            publishAssistantText($publisher, $thread->id, $messageId);
        }

        $page->script('window.fetch = window.realFetch; window.Echo.connector.pusher.connect()');
        settled($page, threadEventStateScript('data-last-sequence') . " === '7' && " . threadEventStateScript('data-status') . " === 'live'", 'true');
        $page->assertScript(threadEventStateScript('data-last-sequence'), '7')
            ->assertScript(threadEventStateScript('data-item-keys'), 'm1:0,m2:0,m3:0,m4:0,m5:0,m6:0,m7:0')
            ->assertScript(threadEventStateScript('data-status'), 'live')
            ->assertNoJavaScriptErrors();
    } finally {
        proc_terminate($reverb);
        app(ThreadEventWindow::class)->forget($thread->id ?? 0);
        stopThrowawayRedis();
    }
});
