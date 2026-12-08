<?php

use App\Models\Thread;
use App\Models\ThreadView;
use App\Models\User;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Facades\DB;

function appendReadPositionEvents(Thread $thread, int $count): void
{
    foreach (range(1, $count) as $index) {
        app(ThreadEventPublisher::class)->append($thread->id, 'thread', ['index' => $index]);
    }
}

function readPositionThread(User $owner): Thread
{
    return Thread::factory()->create(['created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id]);
}

it("stores the thread's event sequence when the page says seen", function () {
    $owner = User::factory()->create();
    $thread = readPositionThread($owner);
    appendReadPositionEvents($thread, 3);

    $this->actingAs($owner)->postJson(route('threads.seen', $thread))->assertNoContent();

    expect(ThreadView::query()->where('user_id', $owner->id)->where('thread_id', $thread->id)->value('last_read_sequence'))->toBe(3);
});

it('stores it when the phone says seen', function () {
    $owner = User::factory()->create();
    $thread = readPositionThread($owner);
    appendReadPositionEvents($thread, 3);

    $response = $this->postJson(route('app.threads.seen', $thread), [], phoneHeadersFor($owner));

    $response->assertNoContent();
    expect($response->getContent())->toBe('')
        ->and(ThreadView::query()->where('user_id', $owner->id)->value('last_read_sequence'))->toBe(3);
});

it('moves it forward on the next seen', function () {
    $owner = User::factory()->create();
    $thread = readPositionThread($owner);
    appendReadPositionEvents($thread, 3);
    $this->actingAs($owner)->postJson(route('threads.seen', $thread))->assertNoContent();

    appendReadPositionEvents($thread, 2);
    $this->actingAs($owner)->postJson(route('threads.seen', $thread))->assertNoContent();

    expect(ThreadView::query()->where('user_id', $owner->id)->value('last_read_sequence'))->toBe(5);
});

it('writes seen with no more queries than before', function () {
    $owner = User::factory()->create();
    $thread = readPositionThread($owner);
    appendReadPositionEvents($thread, 2);
    $this->freezeTime();
    $this->actingAs($owner)->postJson(route('threads.seen', $thread))->assertNoContent();

    DB::enableQueryLog();
    $this->actingAs($owner)->postJson(route('threads.seen', $thread))->assertNoContent();
    $queries = count(DB::getQueryLog());
    DB::flushQueryLog();

    expect($queries)->toBe(2);
});

it('writes seen with the same number of queries in a shared thread', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $thread = readPositionThread($owner);
    app(ThreadParticipants::class)->record($thread, $owner);
    app(ThreadParticipants::class)->record($thread, $other);
    appendReadPositionEvents($thread, 2);
    $this->freezeTime();
    $this->actingAs($owner)->postJson(route('threads.seen', $thread))->assertNoContent();

    DB::enableQueryLog();
    $this->actingAs($owner)->postJson(route('threads.seen', $thread))->assertNoContent();
    $queries = count(DB::getQueryLog());
    DB::flushQueryLog();

    expect($queries)->toBe(2);
});
