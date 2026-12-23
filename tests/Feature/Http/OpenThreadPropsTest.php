<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->withoutVite();
    $this->user = User::factory()->create(['has_seen_setup_card_at' => now()]);
    $this->thread = Thread::factory()->create(['created_by_user_id' => $this->user->id]);
    Thread::factory()->count(5)->create(['created_by_user_id' => $this->user->id]);
    $this->actingAs($this->user);

    // What Inertia sends when a page that has the sidebar opens another page.
    $this->visitHeaders = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'X-Inertia-Except-Once-Props' => 'threadList,nav'];
    $this->opening = [...$this->visitHeaders, HandleInertiaRequests::KEEPS_SIDEBAR_HEADER => '1'];
});

function queriesOf(Closure $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('opens a thread without building the sidebar that the browser already has', function () {
    $opening = fn () => $this->get(route('threads.show', $this->thread), $this->opening)->assertOk();
    $whole = fn () => $this->get(route('threads.show', $this->thread), $this->visitHeaders)->assertOk();

    $props = $opening()->json('props');

    expect($props)->not->toHaveKeys(['threadList', 'nav'])
        ->and($props['thread']['id'])->toBe($this->thread->public_id)
        ->and($opening()->json('onceProps'))->toHaveKeys(['threadList', 'nav'])
        ->and(queriesOf($opening))->toBeLessThan(queriesOf($whole));
});

it('sends the sidebar with every other answer', function (string $path, array $headers) {
    $this->get(str_replace('{thread}', $this->thread->public_id, $path), [...$this->visitHeaders, ...$headers])
        ->assertOk()
        ->assertJsonPath('props.nav.needsYouCount', 0)
        ->assertJsonCount(6, 'props.threadList.threads');
})->with([
    'a reload of the open thread' => ['/threads/{thread}', []],
    'another page' => ['/threads/log', [HandleInertiaRequests::KEEPS_SIDEBAR_HEADER => '1']],
]);

it('sends the sidebar to a browser that does not have it', function () {
    $this->get(route('threads.show', $this->thread), [...$this->opening, 'X-Inertia-Except-Once-Props' => ''])
        ->assertJsonCount(6, 'props.threadList.threads');
});

it('keeps a flashed message for the page the person opens when another page is loaded ahead of it', function () {
    // A message that has had its one request, so only the reflash keeps it.
    $this->withSession(['_flash' => ['old' => ['success'], 'new' => []], 'success' => 'Saved.']);

    $this->get(route('threads.show', $this->thread), [...$this->opening, 'Purpose' => 'prefetch'])->assertJsonPath('props.flash.success', null);
    $this->get(route('threads.log'), $this->visitHeaders)->assertJsonPath('props.flash.success', 'Saved.');
});

it('does not mark a thread as seen when it is loaded ahead', function () {
    $this->get(route('threads.show', $this->thread), [...$this->opening, 'Purpose' => 'prefetch'])->assertOk();

    $this->assertDatabaseCount('thread_views', 0);
});
