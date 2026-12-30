<?php

use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Threads\ThreadEventFeed;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\InMemoryThreadEventWindow;

/**
 * @param  array<string, mixed>  $payload
 */
function threadRuntimeStoredEvent(Thread $thread, int $sequence, array $payload = []): void
{
    ThreadEvent::query()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'note', 'payload' => $payload, 'created_at' => now()]);
}

beforeEach(function (): void {
    // In memory, so no Redis server is needed.
    $this->window = new InMemoryThreadEventWindow;
    app()->instance(ThreadEventWindow::class, $this->window);
});

it('answers an event without fields as an empty object and the database sequence as latest', function (): void {
    $thread = Thread::factory()->create(['event_sequence' => 3]);
    threadRuntimeStoredEvent($thread, 1);
    $feed = app(ThreadEventFeed::class);

    expect($feed->one($thread, 1)['data'])->toEqual((object) [])
        ->and(json_encode($feed->one($thread, 1)))->toContain('"data":{}')
        ->and(json_encode($feed->since($thread, 0, 10)['events']))->toContain('"data":{}')
        ->and($feed->since($thread, 0, 10))->toMatchArray(['source' => 'database', 'latestSequence' => 3]);
});

it('reports the newest event of the window as latest while the database is ahead of it', function (): void {
    $thread = Thread::factory()->create(['event_sequence' => 3]);
    foreach ([1, 2] as $sequence) {
        threadRuntimeStoredEvent($thread, $sequence, ['n' => $sequence]);
        $this->window->push($thread->id, $sequence, 'note', ['n' => $sequence], now()->toImmutable());
    }
    // Event 3 is committed but not in the window yet.
    threadRuntimeStoredEvent($thread, 3, ['n' => 3]);

    $page = app(ThreadEventFeed::class)->since($thread, 0, 10);

    expect($page['source'])->toBe('window')
        ->and(array_column($page['events'], 'sequence'))->toBe([1, 2])
        ->and($page['latestSequence'])->toBe(2);
});

it('does not serve the events of a private thread to a stranger', function (): void {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['event_sequence' => 1]);
    threadRuntimeStoredEvent($thread, 1);
    $urls = [route('threads.events.index', ['thread' => $thread, 'after' => 0]), route('threads.events.show', [$thread, 1])];

    $this->actingAs(User::factory()->create());
    foreach ($urls as $url) {
        expect($this->getJson($url)->status())->toBeIn([403, 404], $url);
    }

    $this->actingAs($owner);
    foreach ($urls as $url) {
        expect($this->getJson($url)->status())->toBe(200, $url);
    }
});

it('locks the thread row before it reads the thread state', function (): void {
    $thread = Thread::factory()->create();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $event = app(ThreadEventPublisher::class)->appendThreadState($thread->id);

    // On MariaDB a plain read before the lock fixes the snapshot, and the lock then fails with 1020 once another event bumped the row.
    expect($queries[0])->toBe(DB::table('threads')->select('id')->where('id', $thread->id)->lockForUpdate()->limit(1)->toSql())
        ->and($event['type'])->toBe('thread')
        ->and($event['data']['status'])->toBe($thread->status->value);
});
