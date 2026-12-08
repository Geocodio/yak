<?php

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadWalkthrough;
use App\Models\User;
use App\Models\YakTask;

function walkthroughReply(Thread $thread, int $sequence, string $text): void
{
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'messageId' => "m{$sequence}", 'blocks' => [['type' => 'text', 'text' => $text, 'html' => "<p>{$text}</p>"]]]]);
}

it('shows each walkthrough version where it was recorded', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'branch' => 'yak/junk']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'branch_name' => 'yak/junk', 'pr_url' => 'https://github.com/acme/app/pull/9']);

    walkthroughReply($thread, 1, 'Delete is in the row menu.');
    walkthroughReply($thread, 2, 'Bulk delete now asks first.');

    $earlier = ThreadWalkthrough::factory()->archived()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'number' => 1, 'anchor_sequence' => 1, 'duration_seconds' => 41]);
    Artifact::create(['yak_task_id' => $task->id, 'thread_walkthrough_id' => $earlier->id, 'type' => 'file', 'role' => 'archived_cut', 'filename' => 'walkthrough-1-walkthrough.mp4', 'disk_path' => "{$task->id}/walkthroughs/1/walkthrough.mp4", 'size_bytes' => 1]);
    ThreadWalkthrough::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'number' => 2, 'anchor_sequence' => 2]);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$task->id}/walkthrough.mp4", 'size_bytes' => 1]);

    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}")
        ->assertVisible('[data-testid="earlier-walkthrough"][data-number="1"]')
        ->assertVisible('[data-testid="thread-walkthrough"][data-number="2"]')
        ->assertVisible('[data-testid="walkthrough-latest"]')
        ->assertMissing('[data-testid="earlier-walkthrough-media"]');

    $page->assertScript("(() => {
        const earlier = document.querySelector('[data-testid=\"earlier-walkthrough\"]');
        const latest = document.querySelector('[data-testid=\"thread-walkthrough\"]');
        const reply = [...document.querySelectorAll('[data-testid=\"thread-conversation-scroller\"] p')].find((element) => element.textContent === 'Bulk delete now asks first.');

        return Boolean(earlier.compareDocumentPosition(reply) & Node.DOCUMENT_POSITION_FOLLOWING) && Boolean(reply.compareDocumentPosition(latest) & Node.DOCUMENT_POSITION_FOLLOWING);
    })()", true);

    $page->click('[data-testid="earlier-walkthrough-toggle"]')
        ->assertVisible('[data-testid="earlier-walkthrough-media"] video')
        ->assertNoJavaScriptErrors();
});

it('links the latest walkthrough from the overview sidebar', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'branch' => 'yak/junk']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'branch_name' => 'yak/junk', 'pr_url' => 'https://github.com/acme/app/pull/9']);

    foreach (range(1, 40) as $sequence) {
        walkthroughReply($thread, $sequence, "Reply {$sequence}.");
    }

    $earlier = ThreadWalkthrough::factory()->archived()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'number' => 1, 'anchor_sequence' => 1]);
    Artifact::create(['yak_task_id' => $task->id, 'thread_walkthrough_id' => $earlier->id, 'type' => 'file', 'role' => 'archived_cut', 'filename' => 'walkthrough-1-walkthrough.mp4', 'disk_path' => "{$task->id}/walkthroughs/1/walkthrough.mp4", 'size_bytes' => 1]);
    ThreadWalkthrough::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'number' => 2, 'anchor_sequence' => 2]);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$task->id}/walkthrough.mp4", 'size_bytes' => 1]);

    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}")
        ->assertVisible('[data-testid="environment-walkthrough-play"]')
        ->assertSeeIn('[data-testid="environment-walkthrough"]', 'Version 2')
        ->assertSeeIn('[data-testid="environment-walkthrough-earlier"]', '1 earlier');

    // The smooth scroll takes longer on a busy runner, so the check polls until the card is in view.
    $page->click('[data-testid="environment-walkthrough-show"]')
        ->assertScript("new Promise((resolve) => {
            const startedAt = Date.now();
            const check = () => {
                const rect = document.querySelector('[data-testid=\"thread-walkthrough\"]').getBoundingClientRect();

                if (rect.top >= 0 && rect.bottom <= window.innerHeight) {
                    resolve(true);
                } else if (Date.now() - startedAt > 5000) {
                    resolve(false);
                } else {
                    requestAnimationFrame(check);
                }
            };
            check();
        })", true)
        ->assertNoJavaScriptErrors();
});

/**
 * A thread with 40 replies and two walkthroughs, the earlier one after reply 1 and the latest after reply 2.
 *
 * @return array{0: User, 1: Thread}
 */
function longThreadWithWalkthroughs(): array
{
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'branch' => 'yak/junk']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'branch_name' => 'yak/junk', 'pr_url' => 'https://github.com/acme/app/pull/9']);

    foreach (range(1, 40) as $sequence) {
        walkthroughReply($thread, $sequence, "Reply {$sequence}.");
    }

    $earlier = ThreadWalkthrough::factory()->archived()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'number' => 1, 'anchor_sequence' => 1]);
    Artifact::create(['yak_task_id' => $task->id, 'thread_walkthrough_id' => $earlier->id, 'type' => 'file', 'role' => 'archived_cut', 'filename' => 'walkthrough-1-walkthrough.mp4', 'disk_path' => "{$task->id}/walkthroughs/1/walkthrough.mp4", 'size_bytes' => 1]);
    ThreadWalkthrough::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'number' => 2, 'anchor_sequence' => 2]);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$task->id}/walkthrough.mp4", 'size_bytes' => 1]);

    return [$user, $thread];
}

/**
 * Opens the thread link the way a pasted link arrives: a full page load from elsewhere. `visit()` drops the fragment,
 * so the test starts on another page and navigates with it.
 */
function openSharedLink(Thread $thread, string $fragment): mixed
{
    $page = visit('/settings');
    $page->script("window.location.assign('/threads/{$thread->public_id}#{$fragment}')");

    return $page->wait(1);
}

/** Waits until the element the selector names sits inside the viewport. */
function isScrolledIntoView(string $selector): string
{
    return "new Promise((resolve) => {
        const startedAt = Date.now();
        const check = () => {
            const element = document.querySelector('{$selector}');
            const rect = element?.getBoundingClientRect();

            if (rect && rect.top >= 0 && rect.bottom <= window.innerHeight) {
                resolve(true);
            } else if (Date.now() - startedAt > 5000) {
                resolve(false);
            } else {
                requestAnimationFrame(check);
            }
        };
        check();
    })";
}

it('opens a shared message link scrolled to that message', function () {
    [$user, $thread] = longThreadWithWalkthroughs();
    $this->actingAs($user);

    openSharedLink($thread, 'message-m5:0')
        ->assertVisible('#message-m5\\:0')
        ->assertAttribute('#message-m5\\:0 [data-testid="thread-message-link"]', 'href', '#message-m5:0')
        ->assertScript(isScrolledIntoView('#message-m5\\\\:0'), true)
        ->assertNoJavaScriptErrors();
});

it('unfolds the earlier walkthrough a shared link names', function () {
    [$user, $thread] = longThreadWithWalkthroughs();
    $this->actingAs($user);

    openSharedLink($thread, 'walkthrough-1')
        ->assertVisible('[data-testid="earlier-walkthrough-media"] video')
        ->assertScript(isScrolledIntoView('#walkthrough-1'), true)
        ->assertNoJavaScriptErrors();
});

it('opens a latest-walkthrough link at the newest version', function () {
    [$user, $thread] = longThreadWithWalkthroughs();
    $this->actingAs($user);

    openSharedLink($thread, 'walkthrough-latest')
        ->assertScript(isScrolledIntoView('#walkthrough-2'), true)
        ->click('[data-testid="walkthrough-link-menu"]')
        ->assertSee('Copy link to walkthrough 2')
        ->assertSee('Copy link to the latest walkthrough')
        ->assertNoJavaScriptErrors();
});
