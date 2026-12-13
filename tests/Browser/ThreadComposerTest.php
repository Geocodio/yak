<?php

use App\Enums\ThreadOwnerSide;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDraft;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Cache;

function composerThread(): array
{
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    YakTask::factory()->create(['thread_id' => $thread->id]);

    return [$user, $thread];
}

it('sends with the picked model', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);
    $this->mock(ThreadTurns::class, function ($mock) {
        $mock->shouldReceive('start')->once()->withArgs(fn ($task, $text, $sender, $model) => $text === 'Hello' && $model === 'opus')->andReturn(new TaskRun);
    });

    $page = visit("/threads/{$thread->public_id}");
    clickWhenReady($page, '[data-testid="composer-model"]')
        ->click('[data-testid="composer-model-opus"]')
        ->assertSeeIn('[data-testid="composer-model"]', 'Opus 5.5')
        ->fill('[data-testid="thread-composer-input"]', 'Hello')
        ->click('[data-testid="thread-send"]');
    $page->wait(3)->assertNoJavaScriptErrors();
});

it('picks a family, then pins an older version from the expanded family', function () {
    Cache::forever(ClaudeModelCatalog::CACHE_KEY, [
        ['id' => 'claude-opus-5-5', 'family' => 'opus', 'label' => 'Opus 5.5', 'createdAt' => '2026-05-01T00:00:00Z'],
        ['id' => 'claude-opus-5', 'family' => 'opus', 'label' => 'Opus 5', 'createdAt' => '2026-02-01T00:00:00Z'],
        ['id' => 'claude-sonnet-5-5', 'family' => 'sonnet', 'label' => 'Sonnet 5.5', 'createdAt' => '2026-05-01T00:00:00Z'],
        ['id' => 'claude-sonnet-5', 'family' => 'sonnet', 'label' => 'Sonnet 5', 'createdAt' => '2026-02-01T00:00:00Z'],
    ]);
    [$user, $thread] = composerThread();
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}");
    clickWhenReady($page, '[data-testid="composer-model"]')
        ->click('[data-testid="composer-model-opus"]')
        ->assertSeeIn('[data-testid="composer-model"]', 'Opus 5.5')
        ->click('[data-testid="composer-model"]')
        ->click('[data-testid="composer-model-expand-sonnet"]')
        ->assertPresent('[data-testid="composer-model-claude-sonnet-5"]')
        ->assertMissing('[data-testid="composer-model-claude-opus-5"]')
        ->click('[data-testid="composer-model-expand-opus"]')
        ->assertMissing('[data-testid="composer-model-claude-sonnet-5"]')
        ->click('[data-testid="composer-model-claude-opus-5"]')
        ->assertSeeIn('[data-testid="composer-model"]', 'Opus 5')
        ->assertSeeIn('[data-testid="composer-model"]', 'pinned')
        ->assertNoJavaScriptErrors();
});

it('Send looks enabled with text and dimmed when empty', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}");
    $page->assertScript("getComputedStyle(document.querySelector('[data-testid=\"thread-send\"]')).opacity !== '1'", true);
    $page->fill('[data-testid="thread-composer-input"]', 'Hello');
    $page->assertScript("getComputedStyle(document.querySelector('[data-testid=\"thread-send\"]')).opacity", '1');
});

it('shows Stop only while Claude works and posts the stop', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")->assertMissing('[data-testid="thread-stop"]');

    TaskRun::factory()->create(['yak_task_id' => $thread->tasks()->first()->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    $this->mock(ThreadTurns::class, function ($mock) {
        $mock->shouldReceive('stop')->once();
    });

    $page = visit("/threads/{$thread->public_id}");
    $page->assertVisible('[data-testid="thread-stop"]');
    $page->script("document.querySelector('[data-testid=\"thread-stop\"]').click()");
    $page->wait(3)->assertNoJavaScriptErrors();
});

it('says whose work a stop would end', function (string $theme) {
    $sam = User::factory()->create(['name' => 'Sam Example']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread = Thread::factory()->create(['created_by_user_id' => $sam->id, 'owner_user_id' => $sam->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $sam->id]);
    app(ThreadParticipants::class)->record($thread, $sam);
    app(ThreadParticipants::class)->record($thread, $jonas);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund']);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);
    $this->actingAs($sam);
    $this->mock(ThreadTurns::class, function ($mock) {
        $mock->shouldReceive('stop')->once();
    });

    $page = ($theme === 'dark' ? visit("/threads/{$thread->public_id}")->inDarkMode() : visit("/threads/{$thread->public_id}"))->resize(1280, 800);
    $page->hover('[data-testid="thread-stop"]')->wait(1);
    $page
        ->assertSeeIn('[data-testid="thread-stop-hint"]', "Stops Yak's work for Jonas")
        ->screenshot(filename: "step-2-stop-hint-{$theme}");
    $page->click('[data-testid="thread-stop"]')->wait(2)->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('gives Stop no hint in a thread with one person', function () {
    [$user, $thread] = composerThread();
    TaskRun::factory()->create(['yak_task_id' => $thread->tasks()->first()->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")->hover('[data-testid="thread-stop"]')->wait(1)
        ->assertMissing('[data-testid="thread-stop-hint"]')
        ->assertNoJavaScriptErrors();
});

it('explains why the composer is disabled', function (array $attributes, string $copy) {
    [$user, $thread] = composerThread();
    $thread->update($attributes);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSee($copy)
        ->assertScript("document.querySelector('[data-testid=\"thread-composer-input\"]').disabled", true)
        ->assertScript("document.querySelector('[data-testid=\"thread-send\"]').disabled", true);
})->with([
    'computer owns it' => [['owner_side' => ThreadOwnerSide::Device], 'Your computer is working on this thread'],
]);

it('shows the closed card in place of the composer', function () {
    [$user, $thread] = composerThread();
    $thread->update(['status' => 'closed']);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertSee('It was closed.')
        ->assertMissing('[data-testid="thread-composer-input"]')
        ->assertNoJavaScriptErrors();
});

it('keeps the draft and shows the error for an overlong message', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}");
    $page->script("const t = document.querySelector('[data-testid=\"thread-composer-input\"]'); Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value').set.call(t, 'a'.repeat(20001)); t.dispatchEvent(new Event('input', {bubbles: true}))");
    $page->wait(1)->script("document.querySelector('[data-testid=\"thread-send\"]').click()");
    $page->wait(5)->assertVisible('[data-testid="thread-composer-error"]')
        ->assertScript("document.querySelector('[data-testid=\"thread-composer-input\"]').value.length", 20001);
});

it('keeps the composer enabled on a waiting thread and a sent message waits in the queued list', function () {
    [$user, $thread] = composerThread();
    $thread->update(['blocked_reason' => 'waiting_for_account']);
    TaskRun::factory()->create(['yak_task_id' => $thread->tasks()->first()->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::WaitingForAccount]);
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}");
    $page->assertAttribute('[data-testid="thread-composer-input"]', 'placeholder', 'Message Yak. It reads this when its turn starts.')
        ->assertSeeIn('[data-testid="thread-composer-hint"]', 'Yak reads it when its turn starts.')
        ->fill('[data-testid="thread-composer-input"]', 'Hello')
        ->click('[data-testid="thread-send"]');
    $page->wait(3)->assertSeeIn('[data-testid="thread-queued-messages"]', 'Hello')->assertNoJavaScriptErrors();
});

it('shows a refused message with its reason and puts the text back on Edit', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);
    $this->mock(ThreadTurns::class, function ($mock) {
        $mock->shouldReceive('start')->once()->andThrow(new ThreadNotOwnedByYak('A device owns this thread.'));
    });

    $page = visit("/threads/{$thread->public_id}");
    $page->fill('[data-testid="thread-composer-input"]', 'Hello')
        ->click('[data-testid="thread-send"]');
    $page->wait(2)
        ->assertSeeIn('[data-testid="thread-message-unsent"]', 'Hello')
        ->assertSeeIn('[data-testid="thread-message-unsent-status"]', 'Not sent. Your computer is working on this thread. Hand it back to Yak before sending a message.')
        ->assertScript("document.querySelector('[data-testid=\"thread-composer-input\"]').value", '')
        ->click('[data-testid="thread-message-unsent-edit"]');
    $page->wait(1)
        ->assertMissing('[data-testid="thread-message-unsent"]')
        ->assertScript("document.querySelector('[data-testid=\"thread-composer-input\"]').value", 'Hello')
        ->assertNoJavaScriptErrors();
});

it('keeps a half-written reply through a reload', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}");
    $page->fill('[data-testid="thread-composer-input"]', 'Half a thought')->wait(1.5);

    expect(ThreadDraft::query()->where('user_id', $user->id)->value('body'))->toBe('Half a thought');

    visit("/threads/{$thread->public_id}")
        ->assertValue('[data-testid="thread-composer-input"]', 'Half a thought')
        ->assertNoJavaScriptErrors();
});

it('opens with the reply started on another device', function () {
    [$user, $thread] = composerThread();
    ThreadDraft::factory()->create(['user_id' => $user->id, 'thread_id' => $thread->id, 'body' => 'Typed on the phone']);
    $this->actingAs($user);

    visit("/threads/{$thread->public_id}")
        ->assertValue('[data-testid="thread-composer-input"]', 'Typed on the phone')
        ->assertNoJavaScriptErrors();
});

/** Makes every draft save from the page fail, as when the network is down, until `window.allowDraftSaves()` runs. */
const FAIL_DRAFT_SAVES = <<<'JS'
(() => {
    const realFetch = window.fetch;
    let isBlocked = true;
    window.allowDraftSaves = () => { isBlocked = false; };
    window.fetch = (input, init) => isBlocked && String(input).endsWith('/draft') ? Promise.reject(new TypeError('Failed to fetch')) : realFetch(input, init);
})()
JS;

it('retries a draft save that failed until the server takes it', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}")->wait(1);
    $page->script(FAIL_DRAFT_SAVES);
    $page->fill('[data-testid="thread-composer-input"]', 'Written offline')->wait(1.5);

    expect(ThreadDraft::query()->exists())->toBeFalse();

    $page->script('window.allowDraftSaves()');
    $page->wait(5);

    expect(ThreadDraft::query()->where('user_id', $user->id)->value('body'))->toBe('Written offline');
});

it('brings back a reply the server never got after a reload, and saves it then', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}")->wait(1);
    $page->script(FAIL_DRAFT_SAVES);
    $page->fill('[data-testid="thread-composer-input"]', 'Not saved yet')->wait(1.5);
    reloadUntilPresent($page, '[data-testid="thread-composer-input"]')
        ->assertValue('[data-testid="thread-composer-input"]', 'Not saved yet')
        ->assertNoJavaScriptErrors();
    $page->wait(2.5);

    expect(ThreadDraft::query()->where('user_id', $user->id)->value('body'))->toBe('Not saved yet');
});

it('says so when the draft has not saved for a while, and when it saves again', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}")->wait(1);
    $page->script(FAIL_DRAFT_SAVES);
    $page->fill('[data-testid="thread-composer-input"]', 'Written while the server is down')->wait(2);
    $page->assertMissing('[data-testid="thread-composer-draft-status"]')
        ->assertPresent('[data-testid="thread-composer-hint"]');

    $page->wait(5)
        ->assertSeeIn('[data-testid="thread-composer-draft-status"]', 'Draft not saved yet. Retrying…')
        ->assertMissing('[data-testid="thread-composer-hint"]');

    // Coming back online retries at once.
    $page->script("window.allowDraftSaves(); window.dispatchEvent(new Event('online'))");
    $page->wait(0.8)->assertSeeIn('[data-testid="thread-composer-draft-status"]', 'Draft saved');

    expect(ThreadDraft::query()->where('user_id', $user->id)->value('body'))->toBe('Written while the server is down');

    $page->wait(2.5)
        ->assertMissing('[data-testid="thread-composer-draft-status"]')
        ->assertPresent('[data-testid="thread-composer-hint"]')
        ->assertNoJavaScriptErrors();
});

it('says the draft is kept on this device while the browser is offline', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}")->wait(1);
    $page->script(FAIL_DRAFT_SAVES);
    $page->script("Object.defineProperty(navigator, 'onLine', { configurable: true, get: () => false }); window.dispatchEvent(new Event('offline'))");
    $page->fill('[data-testid="thread-composer-input"]', 'On the train')->wait(7)
        ->assertSeeIn('[data-testid="thread-composer-draft-status"]', 'Offline. Your draft is kept on this device and saves when you reconnect.');
});

it('drops the warning when the unsaved text is deleted', function () {
    [$user, $thread] = composerThread();
    $this->actingAs($user);

    $page = visit("/threads/{$thread->public_id}")->wait(1);
    $page->script(FAIL_DRAFT_SAVES);
    $page->fill('[data-testid="thread-composer-input"]', 'Never mind')->wait(7)
        ->assertPresent('[data-testid="thread-composer-draft-status"]');

    $page->fill('[data-testid="thread-composer-input"]', '')->wait(0.5)
        ->assertMissing('[data-testid="thread-composer-draft-status"]');
});
