<?php

use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Helpers/BrowserHelpers.php';
require_once __DIR__ . '/../Support/SharedPreviewHelpers.php';

it('starts a thread without a repository from the first choice of the picker', function () {
    Queue::fake();
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/api', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->type('[data-testid="start-thread-description"]', 'Write a short report on last quarter')
        ->click('[data-testid="start-thread-repo"]')
        ->click('text=None, added when needed')
        ->assertSeeIn('[data-testid="start-thread-repo"]', 'None')
        ->assertSeeIn('[data-testid="start-thread-repo"]', 'Added when needed')
        ->click('[data-testid="start-thread-submit"]')
        ->assertPathBeginsWith('/threads/')
        ->assertSeeIn('[data-testid="thread-no-repository-pill"]', 'No repository');

    expect(Thread::query()->latest('id')->firstOrFail()->repo)->toBe(Repository::WORKSPACE_SLUG);
});

it('adding a repository to a thread without one makes it the repository of the thread', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/api', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    clickWhenReady(visit(route('threads.new')), '[data-testid="start-thread-repo"]')
        ->click('text=None, added when needed')
        ->click('[data-testid="add-repo"]')
        ->click('acme/api')
        ->assertSeeIn('[data-testid="start-thread-repo"]', 'acme/api')
        ->assertCount('[data-testid="repo-chip"]', 1);
});

/** Turns the thread of `sharedPreviewWorld()` into one without a repository. */
function withoutRepository(Thread $thread): Thread
{
    $thread->tasks()->update(['repo' => Repository::WORKSPACE_SLUG]);
    $thread->forceFill(['repo' => Repository::WORKSPACE_SLUG])->save();

    return $thread;
}

it('says that there is no page yet, and leaves the sandbox asleep', function (int $width) {
    [$thread, $priya, , $file] = sharedPreviewWorld();
    $file->delete();
    $page = sharedPreviewPage(withoutRepository($thread), $priya, width: $width);

    clickWhenReady($page, $width < 1024 ? '[data-testid="thread-phone-tab-preview"]' : '[data-testid="thread-dock-toggle-preview"]')
        ->assertSeeIn('[data-testid="preview-empty"]', 'No page yet')
        ->assertDontSee('Waking your preview')
        ->assertDontSee('preview.yml')
        ->assertDontSee('Embedded from')
        ->wait(1)
        ->assertScript("performance.getEntriesByType('resource').some((entry) => entry.name.includes('/preview/'))", false)
        ->assertNoJavaScriptErrors();
})->with(['desktop' => 1300, 'phone' => 390]);

it('opens a shared page in a thread without a repository', function () {
    [$thread, $priya] = sharedPreviewWorld();

    $page = clickWhenReady(sharedPreviewPage(withoutRepository($thread), $priya), '[data-testid="thread-shared-files"] [data-testid="shared-file-open"]');
    waitUntilPresent($page, SHARED_PREVIEW_FRAME);

    $page->wait(1)
        ->assertPresent('[data-testid="shared-file-view"]')
        ->assertMissing('[data-testid="preview-target-picker"]')
        ->assertScript("performance.getEntriesByType('resource').some((entry) => entry.name.includes('/preview/'))", false)
        ->assertNoJavaScriptErrors();
    $page->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->assertSee('Meridian Clinics'));
});
