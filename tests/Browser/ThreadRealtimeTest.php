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
    if (! realtimeBundleIsBuilt()) {
        test()->markTestSkipped('The frontend bundle was not built with the realtime E2E variables (see tests/Browser/RealtimeReverb.php).');
    }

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
        $page->wait(2)->assertScript(threadEventStateScript('data-item-keys'), 'm1:0,m2:0,m3:0')
            ->assertScript(threadEventStateScript('data-last-sequence'), '3')
            ->assertScript(threadEventStateScript('data-status'), 'live');

        publishAssistantText($publisher, $thread->id, 'm4');
        $page->wait(1)->assertScript(threadEventStateScript('data-item-keys'), 'm1:0,m2:0,m3:0,m4:0');

        // The next poll over HTTP, at most three seconds away, makes the feed live again, so the page itself watches for the change.
        $page->assertScript('(async () => { window.Echo.connector.pusher.disconnect(); for (let attempt = 0; attempt < 100 && ' . threadEventStateScript('data-status') . ' !== "offline"; attempt++) { await new Promise((resolve) => setTimeout(resolve, 5)); } return ' . threadEventStateScript('data-status') . '; })()', 'offline');

        foreach (['m5', 'm6', 'm7'] as $messageId) {
            publishAssistantText($publisher, $thread->id, $messageId);
        }

        $page->script('window.Echo.connector.pusher.connect()');
        $page->wait(3)
            ->assertScript(threadEventStateScript('data-last-sequence'), '7')
            ->assertScript(threadEventStateScript('data-item-keys'), 'm1:0,m2:0,m3:0,m4:0,m5:0,m6:0,m7:0')
            ->assertScript(threadEventStateScript('data-status'), 'live')
            ->assertNoJavaScriptErrors();
    } finally {
        proc_terminate($reverb);
        app(ThreadEventWindow::class)->forget($thread->id ?? 0);
        stopThrowawayRedis();
    }
});

it('leaves the presence channel when another thread opens', function () {
    if (! realtimeBundleIsBuilt()) {
        test()->markTestSkipped('The frontend bundle was not built with the realtime E2E variables (see tests/Browser/RealtimeReverb.php).');
    }

    useThrowawayRedis();
    $reverb = useRealtimeReverb();

    try {
        $user = User::factory()->create();
        $first = Thread::factory()->create(['created_by_user_id' => $user->id]);
        $second = Thread::factory()->create(['created_by_user_id' => $user->id]);

        $page = joinAs($user, "/threads/{$first->public_id}");
        $page->click("[data-testid=\"thread-row-{$second->public_id}\"]")->wait(2);
        $page->assertScript('window.location.pathname', "/threads/{$second->public_id}");

        $channels = $page->script('Object.keys(window.Echo.connector.channels)');
        expect($channels)->toContain("presence-thread-presence.{$second->public_id}")
            ->not->toContain("presence-thread-presence.{$first->public_id}")
            ->and(array_values(array_filter($channels, fn (string $name) => str_starts_with($name, 'private-thread.'))))->toBe(["private-thread.{$second->public_id}"]);
        $page->assertNoJavaScriptErrors();
    } finally {
        proc_terminate($reverb);
        stopThrowawayRedis();
    }
});
