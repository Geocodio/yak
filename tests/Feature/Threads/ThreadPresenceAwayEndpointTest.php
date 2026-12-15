<?php

use App\Enums\ThreadVisibility;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\ThreadPresence;
use Illuminate\Support\Facades\Cache;

function awayKey(User $user, Thread $thread): string
{
    return "thread-presence-away:{$thread->id}:{$user->id}";
}

it('needs a signed-in person', function () {
    $thread = Thread::factory()->create();

    $this->putJson(route('threads.presence-away.update', $thread), ['away' => true])->assertUnauthorized();
});

it('sets and clears the away flag of the person for the thread', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();

    $this->actingAs($user)->putJson(route('threads.presence-away.update', $thread), ['away' => true])->assertNoContent();
    expect(Cache::get(awayKey($user, $thread)))->toBeTrue();

    $this->actingAs($user)->putJson(route('threads.presence-away.update', $thread), ['away' => false])->assertNoContent();
    expect(Cache::has(awayKey($user, $thread)))->toBeFalse();
});

it('needs a boolean away', function () {
    $this->actingAs(User::factory()->create())
        ->putJson(route('threads.presence-away.update', Thread::factory()->create()), ['away' => 'maybe'])
        ->assertUnprocessable();
});

it('cannot flag a thread the person cannot see', function () {
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Private]);
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->putJson(route('threads.presence-away.update', $thread), ['away' => true])->assertNotFound();
    expect(Cache::has(awayKey($stranger, $thread)))->toBeFalse();
});

it('is read by the presence check through the same key', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();

    $this->actingAs($user)->putJson(route('threads.presence-away.update', $thread), ['away' => true])->assertNoContent();

    expect(Cache::get(awayKey($user, $thread)))->toBeTrue();
    app(ThreadPresence::class)->setAway($user, $thread, false);
    expect(Cache::has(awayKey($user, $thread)))->toBeFalse();
});
