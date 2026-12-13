<?php

use App\Enums\StopKind;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';
require_once __DIR__ . '/../Support/LiveLayerHelpers.php';
require_once __DIR__ . '/../Support/ReverbBundle.php';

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

/** What a person sees in the frame: the conversation, an output, or both. */
function shownInFrame(mixed $page): array
{
    $shown = [];
    $page->withinFrame(SUB_THREAD_FRAME, function ($frame) use (&$shown): void {
        $shown = $frame->script("['thread-composer-input', 'thread-dock', 'app-shell'].filter((testid) => (document.querySelector(`[data-testid=\"\${testid}\"]`)?.offsetParent ?? null) !== null)");
    });

    return $shown;
}

it('opens a shared page in the frame and brings the conversation back', function () {
    [$parent, $child, $priya] = subThreadWithSharedPage();
    $this->actingAs($priya);

    $page = visit(route('threads.show', $parent) . '#panel=thread:' . $child->public_id)->resize(1440, 900);
    waitUntilPresent($page, SUB_THREAD_FRAME);
    $page->withinFrame(SUB_THREAD_FRAME, fn ($frame) => clickWhenReady($frame, '[data-testid="shared-file-open"]'));

    expect(shownInFrame($page->wait(1)))->toBe(['thread-dock']);

    $page->withinFrame(SUB_THREAD_FRAME, fn ($frame) => $frame->assertPresent('[data-testid="shared-file-view"]')->click('[data-testid="panel-frame-back"]'));
    expect(shownInFrame($page->wait(0.3)))->toBe(['thread-composer-input']);

    // A link to a place on this page stays in the frame, and Escape goes back before it closes the panel.
    $page->withinFrame(SUB_THREAD_FRAME, fn ($frame) => $frame->script("(() => { const link = document.createElement('a'); link.href = '#panel=preview'; document.body.append(link); link.click(); return true; })()"));
    expect(shownInFrame($page->wait(0.5)))->toBe(['thread-dock']);
    $page->withinFrame(SUB_THREAD_FRAME, fn ($frame) => $frame->keys('[data-testid="panel-frame-back"]', 'Escape'));
    expect(shownInFrame($page->wait(0.3)))->toBe(['thread-composer-input']);

    $page->assertPresent(SUB_THREAD_FRAME)->assertNoJavaScriptErrors();
});

it('shows the output beside the conversation when the frame has room for both', function () {
    [$parent, $child, $priya] = subThreadWithSharedPage();
    $this->actingAs($priya);

    $page = visit(route('threads.show', $parent) . '#panel=thread:' . $child->public_id)->resize(2560, 900);
    waitUntilPresent($page, SUB_THREAD_FRAME);
    $page->withinFrame(SUB_THREAD_FRAME, fn ($frame) => clickWhenReady($frame, '[data-testid="shared-file-open"]'));

    expect(shownInFrame($page->wait(1)))->toBe(['thread-composer-input', 'thread-dock']);
});

it('keeps the frame layout after an action that answers with the address of the thread', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    $parent = Thread::factory()->create(['repo' => $repository->slug]);
    $task = YakTask::factory()->failed()->create(['repo' => $repository->slug, 'pr_url' => null, 'source' => 'dashboard', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'CI failed twice on the same test.']);
    $child = Thread::query()->findOrFail($task->thread_id);
    $child->forceFill(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id])->save();
    $this->actingAs(User::factory()->create());

    $page = visit(route('threads.show', $parent) . '#panel=thread:' . $child->public_id)->resize(1440, 900);
    waitUntilPresent($page, SUB_THREAD_FRAME);
    $page->withinFrame(SUB_THREAD_FRAME, fn ($frame) => clickWhenReady($frame, '[data-testid="stop-retry"]')->assertMissing('[data-testid="card-stop"]'));

    expect(shownInFrame($page))->toBe(['thread-composer-input']);
});

it('shows who else is in the sub-thread, and joins them in the frame', function () {
    withReverbBundle(function () {
        [, $child, $priya, $jonas, $file] = subThreadWithSharedPage();

        $priyaPage = joinAs($priya, "/threads/{$child->public_id}")->resize(1280, 800);
        $jonasPage = joinAs($jonas, "/threads/{$child->public_id}?panel=1")->resize(700, 800);
        test()->actingAs($priya);
        openLiveFile($priyaPage, $file);
        $jonasPage->wait(1.5)
            ->assertAttribute(liveFace($priya), 'data-followable', 'true')
            ->click('[data-testid="live-join-chip-button"]')
            ->wait(1.5)
            ->assertVisible('[data-testid="shared-file-view"]')
            ->click('[data-testid="panel-frame-back"]')
            ->assertVisible('[data-testid="thread-composer-input"]')
            ->assertNoJavaScriptErrors();

        $jonasPage->click(liveFace($priya))->wait(2)->assertVisible('[data-testid="shared-file-view"]')->assertPresent(LIVE_FOLLOW_CHIP);
    });
});
