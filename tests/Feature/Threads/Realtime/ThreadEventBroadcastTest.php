<?php

use App\Events\ThreadEventBroadcast;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Threads\ThreadEventFeed;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Broadcasting\PrivateChannel;
use Tests\Support\InMemoryThreadEventWindow;

function threadEventWithData(string $type, array $data): ThreadEventBroadcast
{
    return new ThreadEventBroadcast(5, 3, $type, $data, '2026-11-13T10:00:00+00:00', 'public01');
}

it('broadcasts on the private channel of its thread as thread.event', function () {
    $thread = Thread::factory()->create();
    $event = new ThreadEventBroadcast($thread->id, 3, 'entry', ['text' => 'hi'], '2026-11-13T10:00:00+00:00');

    expect($event->broadcastAs())->toBe('thread.event')
        ->and($event->broadcastOn())->toEqual([new PrivateChannel('thread.' . $thread->public_id)])
        ->and($event->broadcastWith())->toBe(['sequence' => 3, 'type' => 'entry', 'data' => ['text' => 'hi'], 'createdAt' => '2026-11-13T10:00:00+00:00']);
});

it('sends an empty payload as a JSON object', function () {
    expect(json_encode(threadEventWithData('stream.reset', [])->broadcastWith()['data']))->toBe('{}');
});

it('sends a pointer once the payload is over 8 KB', function () {
    $room = ThreadEventBroadcast::MAX_BYTES - strlen(json_encode(threadEventWithData('entry', ['text' => ''])->broadcastWith()));

    expect(threadEventWithData('entry', ['text' => str_repeat('x', $room)])->broadcastWith())->toHaveKey('data')
        ->and(threadEventWithData('entry', ['text' => str_repeat('x', $room + 1)])->broadcastWith())->toBe(['sequence' => 3, 'pointer' => true]);
});

it('broadcasts the card of a separate thread as a pointer only', function () {
    expect(threadEventWithData('separate_thread', ['threadId' => 9, 'state' => 'started', 'files' => 1, 'missing' => [], 'names' => ['plan.md']])->broadcastWith())
        ->toBe(['sequence' => 3, 'pointer' => true]);
});

it('names the calling thread of an action only to a reader who can see it', function () {
    [$owner, $stranger] = User::factory()->count(2)->create();
    $thread = Thread::factory()->create();
    $caller = Thread::factory()->private($owner)->create(['title' => 'Hidden work']);
    $data = ['kind' => 'thread.message', 'via' => ['source' => 'thread', 'threadId' => $caller->id]];

    expect(threadEventWithData('action', $data)->broadcastWith()['data']['via'])->toBe(['source' => 'thread']);

    $window = new InMemoryThreadEventWindow;
    app()->instance(ThreadEventWindow::class, $window);
    $window->push($thread->id, 1, 'action', $data, now()->toImmutable());
    $feed = app(ThreadEventFeed::class);

    expect($feed->since($thread, 0, 10, $stranger)['events'][0]['data']['via'])->toBe(['source' => 'thread'])
        ->and($feed->since($thread, 0, 10, $owner)['events'][0]['data']['via'])->toBe(['source' => 'thread', 'threadId' => $caller->public_id, 'title' => 'Hidden work']);
});

it('gives the card of a separate thread no title, link or files to a reader who cannot see it', function () {
    [$owner, $stranger] = User::factory()->count(2)->create();
    $from = Thread::factory()->create();
    $started = Thread::factory()->private($owner)->create(['title' => 'Hidden work']);
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    ThreadEvent::query()->create(['thread_id' => $from->id, 'sequence' => 1, 'type' => 'separate_thread', 'payload' => ['threadId' => $started->id, 'state' => 'started', 'files' => 2, 'missing' => ['notes.md: too large'], 'names' => ['plan.md']], 'created_at' => now()]);
    $feed = app(ThreadEventFeed::class);

    expect($feed->one($from, 1, $stranger)['data'])->toBe(['key' => (string) $started->id, 'state' => 'started', 'files' => 0, 'missing' => [], 'thread' => null])
        ->and($feed->since($from, 0, 10, $stranger)['events'][0]['data']['thread'])->toBeNull()
        ->and($feed->one($from, 1, $owner)['data']['thread']['title'])->toBe('Hidden work');
});
