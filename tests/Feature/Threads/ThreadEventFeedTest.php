<?php

use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Services\Threads\ThreadEventFeed;
use App\Services\Threads\ThreadEventWindow;
use Tests\Support\InMemoryThreadEventWindow;

it('answers an event without fields as an empty object from both database reads', function () {
    $thread = Thread::factory()->create();
    // An empty window, so both reads come from the database, with no Redis server needed.
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    ThreadEvent::query()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'note', 'payload' => [], 'created_at' => now()]);
    $feed = app(ThreadEventFeed::class);

    expect($feed->one($thread, 1)['data'])->toEqual((object) [])
        ->and(json_encode($feed->one($thread, 1)))->toContain('"data":{}')
        ->and(json_encode($feed->since($thread, 0, 10)['events']))->toContain('"data":{}');
});

it('reports the newest event of the window as latest while the database is ahead of it', function () {
    $thread = Thread::factory()->create(['event_sequence' => 3]);
    $window = new InMemoryThreadEventWindow;
    app()->instance(ThreadEventWindow::class, $window);

    foreach ([1, 2] as $sequence) {
        ThreadEvent::query()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'note', 'payload' => ['n' => $sequence], 'created_at' => now()]);
        $window->push($thread->id, $sequence, 'note', ['n' => $sequence], now()->toImmutable());
    }

    // Event 3 is committed but not in the window yet.
    ThreadEvent::query()->create(['thread_id' => $thread->id, 'sequence' => 3, 'type' => 'note', 'payload' => ['n' => 3], 'created_at' => now()]);

    $page = app(ThreadEventFeed::class)->since($thread, 0, 10);

    expect($page['source'])->toBe('window')
        ->and(array_column($page['events'], 'sequence'))->toBe([1, 2])
        ->and($page['latestSequence'])->toBe(2);
});

it('reports the database sequence as latest when the database answers', function () {
    $thread = Thread::factory()->create(['event_sequence' => 3]);
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);

    expect(app(ThreadEventFeed::class)->since($thread, 0, 10))->toMatchArray(['source' => 'database', 'latestSequence' => 3]);
});
