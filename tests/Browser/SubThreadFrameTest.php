<?php

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';
require_once __DIR__ . '/../Support/SharedPreviewHelpers.php';

const SUB_THREAD_FRAME = '[data-testid="sub-thread-frame"]';

/**
 * A main thread with one sub-thread that shared an HTML page, and the two people who work in it.
 *
 * @return array{0: Thread, 1: Thread, 2: User, 3: User, 4: Artifact}
 */
function subThreadWithSharedPage(): array
{
    [$child, $priya, $jonas, $file] = sharedPreviewWorld();
    $parent = Thread::factory()->create(['title' => 'Add team invites', 'repo' => $child->repo, 'owner_user_id' => $priya->id]);
    $child->forceFill(['title' => 'Mention team invites', 'parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id])->save();

    return [$parent, $child->refresh(), $priya, $jonas, $file];
}

/** The script that tells what a person sees in the frame: the conversation, an output, or both. */
const SHOWN_IN_FRAME = <<<'JS'
    (() => {
        const frame = document.querySelector('[data-testid="sub-thread-frame"]')?.contentDocument;
        return ['thread-composer-input', 'thread-dock', 'app-shell'].filter((testid) => (frame?.querySelector(`[data-testid="${testid}"]`)?.offsetParent ?? null) !== null);
    })()
    JS;

/**
 * Waits until the frame shows exactly these parts.
 *
 * @param  list<string>  $expected
 */
function waitUntilFrameShows(mixed $page, array $expected): void
{
    $shown = settled($page, 'JSON.stringify(' . SHOWN_IN_FRAME . ') === ' . json_encode(json_encode($expected)), SHOWN_IN_FRAME);

    expect($shown)->toBe($expected);
}

it('opens a shared page in the frame and brings the conversation back', function () {
    [$parent, $child, $priya] = subThreadWithSharedPage();
    $this->actingAs($priya);

    $page = visit(route('threads.show', $parent) . '#panel=thread:' . $child->public_id)->resize(1440, 900);
    waitUntilPresent($page, SUB_THREAD_FRAME);
    $page->withinFrame(SUB_THREAD_FRAME, fn ($frame) => $frame->click('[data-testid="shared-file-open"]'));
    waitUntilFrameShows($page, ['thread-dock']);

    $page->withinFrame(SUB_THREAD_FRAME, fn ($frame) => $frame->assertPresent('[data-testid="shared-file-view"]')->click('[data-testid="panel-frame-back"]'));
    waitUntilFrameShows($page, ['thread-composer-input']);

    // A link to a place on this page stays in the frame, and Escape goes back before it closes the panel.
    $page->withinFrame(SUB_THREAD_FRAME, fn ($frame) => $frame->script("(() => { const link = document.createElement('a'); link.href = '#panel=preview'; document.body.append(link); link.click(); return true; })()"));
    waitUntilFrameShows($page, ['thread-dock']);
    $page->withinFrame(SUB_THREAD_FRAME, fn ($frame) => $frame->keys('[data-testid="panel-frame-back"]', 'Escape'));
    waitUntilFrameShows($page, ['thread-composer-input']);

    $page->assertPresent(SUB_THREAD_FRAME)->assertNoJavaScriptErrors();
});
