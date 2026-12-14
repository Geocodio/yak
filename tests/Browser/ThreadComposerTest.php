<?php

use App\Models\Thread;
use App\Models\ThreadDraft;
use App\Models\User;
use App\Models\YakTask;

function composerThread(): array
{
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    YakTask::factory()->create(['thread_id' => $thread->id]);

    return [$user, $thread];
}

it('keeps a half-written reply through a reload', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}");
    $page->fill('[data-testid="thread-composer-input"]', 'Half a thought');

    // The draft is on the server once the page has seen the answer to its save.
    expect(settled($page, "performance.getEntriesByType('resource').some((entry) => entry.name.endsWith('/draft'))", 'true'))->toBeTrue()
        ->and(ThreadDraft::query()->where('user_id', $user->id)->value('body'))->toBe('Half a thought');

    // Without the browser's own copy, only the server's draft can bring the text back.
    $page->script('localStorage.clear()');
    reloadUntilPresent($page, '[data-testid="thread-composer-input"]')
        ->assertValue('[data-testid="thread-composer-input"]', 'Half a thought')
        ->assertNoJavaScriptErrors();
});
