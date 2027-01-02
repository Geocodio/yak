<?php

use App\Enums\ThreadShareMode;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\ThreadSharing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\ContractFixture;
use Tests\Support\InMemoryThreadEventWindow;

beforeEach(function () {
    $this->window = new InMemoryThreadEventWindow;
    app()->instance(ThreadEventWindow::class, $this->window);
});

/** A thread owned by the user with an entry at sequence 1 and a turn at sequence 2. */
function appThreadWithEvents(User $user): Thread
{
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'event_sequence' => 2]);
    $now = CarbonImmutable::parse('2026-11-15 12:00:00');
    ThreadEvent::query()->create(['thread_id' => $thread->id, 'sequence' => 1, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'messageId' => 'm1', 'blocks' => [['type' => 'text', 'text' => 'Done']]], 'created_at' => $now]);
    ThreadEvent::query()->create(['thread_id' => $thread->id, 'sequence' => 2, 'type' => 'turn', 'payload' => ['turnId' => 1, 'state' => 'completed'], 'created_at' => $now]);

    return $thread;
}

it('reads events and one event from the database when the window is empty, also for a share recipient', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    $user = User::factory()->create();
    $thread = appThreadWithEvents($user);
    $headers = phoneHeadersFor($user);

    $response = $this->getJson(appThreadPath($thread, '/events?after=0'), $headers)->assertOk()
        ->assertJsonPath('source', 'database')
        ->assertJsonPath('latestSequence', 2)
        ->assertJsonPath('events.0.sequence', 1)
        ->assertJsonPath('events.1.type', 'turn')
        ->assertJsonPath('events.0.data.blocks.0.html', fn ($html) => str_contains($html, 'Done'));
    ContractFixture::assertMatches('app', 'thread-events', $response->json(), ['events.*.data.turnId']);

    $one = $this->getJson(appThreadPath($thread, '/events/1'), $headers)->assertOk()->assertJsonPath('sequence', 1);
    ContractFixture::assertMatches('app', 'thread-event', $one->json(), []);
    $this->getJson(appThreadPath($thread, '/events/9'), $headers)->assertNotFound()->assertJsonPath('error', 'not_found');
    $this->getJson(appThreadPath($thread, '/events/99999999999'), $headers)->assertNotFound()->assertJsonPath('error', 'not_found');

    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $user, ThreadShareMode::People, [$recipient->id]);
    $theirs = phoneHeadersFor($recipient);
    // The change of sharing is an event too, so that open pages read again.
    $this->getJson(appThreadPath($thread, '/events'), $theirs)->assertOk()->assertJsonCount(3, 'events')->assertJsonPath('events.2.type', 'thread');
    $this->getJson(appThreadPath($thread, '/events/1'), $theirs)->assertOk()->assertJsonPath('sequence', 1);
});

it('reads events from the window when it covers the range', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'event_sequence' => 3]);

    foreach ([1, 2, 3] as $sequence) {
        $this->window->push($thread->id, $sequence, 'entry', ['role' => 'user', 'text' => "m{$sequence}"], CarbonImmutable::parse('2026-11-15 12:00:00'));
    }

    $this->getJson(appThreadPath($thread, '/events?after=1&limit=1'), phoneHeadersFor($user))->assertOk()
        ->assertJsonPath('source', 'window')
        ->assertJsonCount(1, 'events')
        ->assertJsonPath('events.0.sequence', 2)
        ->assertJsonPath('latestSequence', 3);
});

it('falls back to the database and reports it when Redis fails', function () {
    Exceptions::fake();
    app()->instance(ThreadEventWindow::class, new class extends InMemoryThreadEventWindow
    {
        public function since(int $threadId, int $after, int $limit, ?int $before = null): ?array
        {
            throw new RedisException('down');
        }
    });
    $user = User::factory()->create();
    $thread = appThreadWithEvents($user);

    $this->getJson(appThreadPath($thread, '/events'), phoneHeadersFor($user))->assertOk()
        ->assertJsonPath('source', 'database')
        ->assertJsonCount(2, 'events');
    Exceptions::assertReported(RedisException::class);
});

it('returns an empty list for a thread with no events and refuses a bad range', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $headers = phoneHeadersFor($user);

    $this->getJson(appThreadPath($thread, '/events'), $headers)->assertOk()
        ->assertExactJson(['events' => [], 'latestSequence' => 0, 'source' => 'database']);

    foreach (['after=-1' => 'after', 'after=abc' => 'after', 'limit=0' => 'limit', 'limit=501' => 'limit'] as $query => $field) {
        $this->getJson(appThreadPath($thread, "/events?{$query}"), $headers)->assertStatus(422)->assertJsonStructure(['details' => ['errors' => [$field]]]);
    }
});

it('gives event requests their own limit of 1200 a minute beside the 240 of other routes', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    [$device, $headers] = phoneWithHeaders(['user_id' => $user->id]);

    foreach (range(1, 240) as $ignored) {
        RateLimiter::hit(md5('app-device' . 'device:' . $device->id));
    }

    $this->getJson('/api/app/v1/threads', $headers)->assertStatus(429)->assertJsonPath('error', 'rate_limited');
    $this->getJson(appThreadPath($thread, '/events'), $headers)->assertOk();

    foreach (range(1, 1198) as $ignored) {
        RateLimiter::hit(md5('app-events' . 'events:' . $device->id));
    }

    $this->getJson(appThreadPath($thread, '/events'), $headers)->assertOk();
    $this->getJson(appThreadPath($thread, '/events'), $headers)->assertStatus(429)->assertJsonPath('error', 'rate_limited');
    $this->getJson(appThreadPath($thread, '/events/1'), $headers)->assertStatus(429)->assertJsonPath('error', 'rate_limited');
});
