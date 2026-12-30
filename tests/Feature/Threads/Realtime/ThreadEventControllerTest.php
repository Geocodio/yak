<?php

use App\Events\ThreadActivity;
use App\Events\ThreadEventBroadcast;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Support\Facades\Event;
use Tests\Support\InMemoryThreadEventWindow;

require_once __DIR__ . '/RealtimeRedis.php';

afterEach(fn () => stopThrowawayRedis());

it('catches a reconnecting browser up once from the window and from the database after it expired', function () {
    useThrowawayRedis();
    Event::fake([ThreadEventBroadcast::class]);
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    $sequence = 0;
    $line = function (array $line) use ($thread, &$sequence): void {
        event(new ThreadActivity($thread, 1, ++$sequence, $line));
    };
    $prompt = fn (string $uuid): array => ['type' => 'user', 'uuid' => $uuid, 'message' => ['content' => $uuid]];

    $line($prompt('one'));
    $line(['type' => 'stream_event', 'api_message_id' => 'm1', 'event' => ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Hel']]]);
    $this->travel(60)->milliseconds();
    $line($prompt('two'));
    $line(['type' => 'assistant', 'message' => ['id' => 'm1', 'content' => [['type' => 'text', 'text' => str_repeat('x', 9000)]]]]);

    $this->actingAs($owner);
    $catchUp = $this->getJson(route('threads.events.index', ['thread' => $thread, 'after' => 1]))->assertOk()
        ->assertJsonPath('source', 'window')
        ->assertJsonPath('latestSequence', 4);

    expect(array_column($catchUp->json('events'), 'sequence'))->toBe([2, 3, 4])
        ->and(array_column($catchUp->json('events'), 'type'))->toBe(['delta', 'entry', 'entry']);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->sequence === 4 && $event->broadcastWith() === ['sequence' => 4, 'pointer' => true]);

    $this->getJson(route('threads.events.show', ['thread' => $thread, 'sequence' => 4]))->assertOk()
        ->assertJsonPath('data.role', 'assistant')
        ->assertJsonPath('data.blocks.0.text', str_repeat('x', 9000));
    $this->getJson(route('threads.events.index', ['thread' => $thread, 'after' => 4]))->assertOk()->assertJsonPath('events', []);

    $this->travel(11)->minutes();
    $line($prompt('three'));
    $later = $this->getJson(route('threads.events.index', ['thread' => $thread, 'after' => 1]))->assertOk()->assertJsonPath('source', 'database');

    expect(array_column($later->json('events'), 'sequence'))->toBe([3, 4, 5]);
});

it('leaves out the events from before on, from the window and from the database', function () {
    useThrowawayRedis();
    Event::fake([ThreadEventBroadcast::class]);
    $thread = Thread::factory()->create();
    $publisher = app(ThreadEventPublisher::class);
    $publisher->append($thread->id, 'entry', ['role' => 'user', 'text' => 'one']);
    $publisher->append($thread->id, 'delta', ['blockKey' => 'a:0', 'kind' => 'text', 'text' => 'hi'], isStored: false);
    $publisher->append($thread->id, 'entry', ['role' => 'user', 'text' => 'three']);
    $this->actingAs(User::factory()->create());
    $catchUp = fn () => $this->getJson(route('threads.events.index', ['thread' => $thread, 'after' => 0, 'before' => 3]))->assertOk();

    $window = $catchUp()->assertJsonPath('source', 'window');
    expect(array_column($window->json('events'), 'sequence'))->toBe([1, 2]);

    $this->travel(11)->minutes();
    $publisher->append($thread->id, 'entry', ['role' => 'user', 'text' => 'four']);

    $database = $catchUp()->assertJsonPath('source', 'database');
    expect(array_column($database->json('events'), 'sequence'))->toBe([1]);
});

it('clamps the range a browser asks for', function (string $query, int $first, int $count) {
    $window = new InMemoryThreadEventWindow;
    app()->instance(ThreadEventWindow::class, $window);
    $thread = Thread::factory()->create();
    foreach (range(1, 501) as $sequence) {
        $window->push($thread->id, $sequence, 'note', [], now()->toImmutable());
    }

    $events = $this->actingAs(User::factory()->create())->getJson("/threads/{$thread->public_id}/events{$query}")->assertOk()->json('events');

    expect($events)->toHaveCount($count)->and($events[0]['sequence'])->toBe($first);
})->with([
    'no limit' => ['', 1, 500],
    'limit above the maximum' => ['?limit=501', 1, 500],
    'limit of zero' => ['?limit=0', 1, 1],
    'negative after' => ['?after=-5&limit=2', 1, 2],
]);

it('renders markdown for a stored assistant entry that has no html', function () {
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    $thread = Thread::factory()->create();
    ThreadEvent::query()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'messageId' => 'm1', 'blocks' => [['type' => 'text', 'text' => '## Done']]], 'created_at' => now()]);

    $response = $this->actingAs(User::factory()->create())->getJson(route('threads.events.show', ['thread' => $thread, 'sequence' => 1]))->assertOk();

    expect($response->json('data.blocks.0.html'))->toContain('<h2>Done</h2>');
});
