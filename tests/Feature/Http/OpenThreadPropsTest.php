<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->withoutVite();
    $this->user = User::factory()->create(['has_seen_setup_card_at' => now()]);
    $this->thread = Thread::factory()->create(['created_by_user_id' => $this->user->id]);
    $this->actingAs($this->user);

    // What Inertia sends when a page that has the sidebar opens another page.
    $this->visitHeaders = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'X-Inertia-Except-Once-Props' => 'threadList,nav'];
    $this->opening = [...$this->visitHeaders, HandleInertiaRequests::KEEPS_SIDEBAR_HEADER => '1'];
});

it('opens a thread without building the sidebar that the browser already has', function () {
    $queries = function (array $headers): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->get(route('threads.show', $this->thread), $headers)->assertOk();
        DB::disableQueryLog();

        return [$response->json(), count(DB::getQueryLog())];
    };

    // The first request of a test fills caches that the two compared requests then share.
    $queries($this->opening);
    [$opened, $openingCount] = $queries($this->opening);
    [, $wholeCount] = $queries($this->visitHeaders);

    expect($opened['props'])->not->toHaveKey('threadList')
        ->not->toHaveKey('nav')
        ->and($opened['props']['thread']['id'])->toBe($this->thread->public_id)
        ->and($opened['onceProps'])->toHaveKeys(['threadList', 'nav'])
        ->and($openingCount)->toBeLessThan($wholeCount);
});

it('sends the sidebar with every other answer', function (string $path, array $headers) {
    $this->get(str_replace('{thread}', $this->thread->public_id, $path), [...$this->visitHeaders, HandleInertiaRequests::KEEPS_SIDEBAR_HEADER => '1', ...$headers])
        ->assertOk()
        ->assertJsonPath('props.nav.needsYouCount', 0)
        ->assertJsonCount(1, 'props.threadList.threads');
})->with([
    'a browser that does not have it' => ['/threads/{thread}', ['X-Inertia-Except-Once-Props' => '']],
    'another page' => ['/threads/log', []],
]);

it('sends the sidebar again when the open thread is reloaded', function () {
    $this->get(route('threads.show', $this->thread), $this->visitHeaders)->assertJsonCount(1, 'props.threadList.threads');
});

it('keeps a flashed message for the page the person opens when another request comes ahead of it', function (array $headers) {
    // A message that has had its one request, so only the reflash keeps it.
    $this->withSession(['_flash' => ['old' => ['success'], 'new' => []], 'success' => 'Saved.']);

    $ahead = $this->get(route('threads.show', $this->thread), $headers);
    if (isset($headers['Purpose'])) {
        $ahead->assertJsonPath('props.flash.success', null)->assertJsonPath('props.flash.id', null);
    }

    $opened = $this->get(route('threads.log'), $this->visitHeaders)->assertJsonPath('props.flash.success', 'Saved.');
    expect($opened->json('props.flash.id'))->toBeString();
})->with([
    'a page loaded ahead of a click' => [fn () => [...$this->opening, 'Purpose' => 'prefetch']],
    'a background fetch' => [['Sec-Fetch-Mode' => 'cors']],
]);

it('does not mark a thread as seen when it is loaded ahead', function () {
    $this->get(route('threads.show', $this->thread), [...$this->opening, 'Purpose' => 'prefetch'])->assertOk();

    $this->assertDatabaseCount('thread_views', 0);
});

it('reloads a page of an older release, except for the answer to a form on that page', function () {
    $stale = [...$this->visitHeaders, 'X-Inertia-Version' => 'previous-release', 'Referer' => route('threads.log')];

    $this->get(route('threads.log'), $stale)->assertStatus(409)->assertHeader('X-Inertia-Location', route('threads.log'));

    $this->withSession(['_flash' => ['old' => ['success'], 'new' => []], 'success' => 'Saved.'])
        ->get(route('threads.log'), $stale)->assertOk()->assertJsonPath('version', 'previous-release');
});
