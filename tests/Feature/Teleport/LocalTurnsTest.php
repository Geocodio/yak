<?php

use App\Enums\TeleportState;
use App\Enums\ThreadVisibility;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\User;
use App\Services\SessionStore\SessionStore;
use App\Services\Teleport\LocalTurns;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config([
        'yak.threads.session_store_path' => storage_path('framework/testing/session-store-' . uniqid()),
        'yak.threads.session_store_key' => base64_encode(sodium_crypto_secretbox_keygen()),
    ]);
});

afterEach(fn () => File::deleteDirectory(config('yak.threads.session_store_path')));

const LOCAL_SESSION = '11111111-2222-3333-4444-555555555555';

/**
 * @param  list<array<string, mixed>>  $lines
 */
function jsonl(array $lines): string
{
    return implode("\n", array_map(fn (array $line): string => json_encode($line), $lines)) . "\n";
}

function localTranscript(int $extraTurns = 0): string
{
    $lines = [
        ['type' => 'user', 'timestamp' => '2026-11-13T16:12:00Z', 'message' => ['role' => 'user', 'content' => 'Find the **duplicate** plan']],
        ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'It is here.']]]],
        ['type' => 'user', 'timestamp' => '2026-11-14T09:00:00Z', 'message' => ['role' => 'user', 'content' => 'Fix it']],
    ];

    for ($i = 0; $i < $extraTurns; $i++) {
        $lines[] = ['type' => 'user', 'timestamp' => '2026-11-14T10:00:00Z', 'message' => ['role' => 'user', 'content' => "Extra {$i}"]];
    }

    return jsonl($lines);
}

/**
 * A thread whose owner teleported this session up, with the transcript stored and a Yak turn appended after it.
 *
 * @return array{0: Thread, 1: User}
 */
function teleportedThread(int $extraTurns = 0): array
{
    $user = User::factory()->create(['name' => 'Alex Morgan']);
    $thread = Thread::factory()->create(['owner_user_id' => $user->id]);
    $store = app(SessionStore::class);
    $body = localTranscript($extraTurns);
    $path = LOCAL_SESSION . '.jsonl';
    $store->append($thread, LOCAL_SESSION, $path, 0, $body, hash('sha256', $body), hash('sha256', ''));
    $yakTurn = jsonl([['type' => 'user', 'timestamp' => '2026-11-14T11:00:00Z', 'message' => ['role' => 'user', 'content' => 'Yak turn']]]);
    Teleport::factory()->up()->inState(TeleportState::Completed)->create([
        'thread_id' => $thread->id,
        'user_id' => $user->id,
        'session_id' => LOCAL_SESSION,
        'completed_at' => now(),
        'payload' => ['uploaded_files' => [['rel_path' => $path, 'length' => strlen($body), 'sha256' => null]]],
    ]);
    $store->append($thread, LOCAL_SESSION, $path, strlen($body), $yakTurn, hash('sha256', $yakTurn), hash('sha256', substr($body, -256)));

    return [$thread, $user];
}

it('puts the uploaded turns on the thread page and stops at the teleport', function () {
    $this->withoutVite();
    [$thread, $user] = teleportedThread();

    $this->actingAs($user)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('localTurnStints.0.count', 2)
        ->where('localTurnStints.0.firstPromptText', 'Find the **duplicate** plan')
        ->where('localTurnStints.0.startedAt', '2026-11-13T16:12:00Z')
        ->where('localTurnStints.0.endedAt', '2026-11-14T09:00:00Z')
        ->where('localTurnStints.0.hasMore', false)
        ->where('localTurnStints.0.authorInitials', 'AM')
        ->has('localTurnStints.0.turns', 2)
        ->where('localTurnStints.0.turns.1.text', 'Fix it')
        // Protocol 1 clients keep reading the first stint under the old key.
        ->where('localTurns.count', 2)
        ->where('localTurns.firstPromptText', 'Find the **duplicate** plan'));
});

it('shows the latest ten turns and pages earlier ones', function () {
    [$thread, $user] = teleportedThread(10);

    $stint = app(LocalTurns::class)->summaries($thread)[0];

    expect($stint['count'])->toBe(12)
        ->and($stint['hasMore'])->toBeTrue()
        ->and($stint['turns'])->toHaveCount(10)
        ->and($stint['turns'][0]['id'])->toBe(3);

    $page = fn (int $before) => $this->actingAs($user)->getJson(route('threads.local-turns', ['thread' => $thread, 'stint' => $stint['stintId'], 'before' => $before, 'limit' => 4]))->assertOk();

    $page(11)->assertJsonCount(4, 'turns')->assertJsonPath('turns.0.id', 7)->assertJsonPath('hasMore', true);
    $page(3)->assertJsonCount(2, 'turns')->assertJsonPath('hasMore', false);
});

it('shows nothing without a completed teleport up', function () {
    expect(app(LocalTurns::class)->summaries(Thread::factory()->create()))->toBe([]);
});

it('gives nothing to a person who cannot read the thread', function () {
    $this->withoutVite();
    [$thread] = teleportedThread();
    $thread->update(['visibility' => ThreadVisibility::Private]);
    $this->actingAs(User::factory()->create());

    $this->getJson(route('threads.local-turns', ['thread' => $thread, 'stint' => Teleport::query()->where('thread_id', $thread->id)->value('id'), 'before' => 3]))->assertNotFound();
    $this->get(route('threads.show', $thread))->assertForbidden();
});

it('shows the stretch from every later move to the computer, cut at each side', function () {
    [$thread, $user] = teleportedThread();
    $path = LOCAL_SESSION . '.jsonl';
    $store = app(SessionStore::class);
    $yakEnd = (int) $store->files($thread, LOCAL_SESSION)[0]['length'];

    Teleport::factory()->down()->inState(TeleportState::Completed)->create([
        'thread_id' => $thread->id,
        'user_id' => $user->id,
        'session_id' => LOCAL_SESSION,
        'completed_at' => '2026-11-14 12:00:00',
        'manifest' => ['session' => ['session_id' => LOCAL_SESSION, 'files' => [['rel_path' => $path, 'length' => $yakEnd, 'sha256' => null]]]],
    ]);
    $laptop = jsonl([['type' => 'user', 'timestamp' => '2026-11-14T13:00:00Z', 'message' => ['role' => 'user', 'content' => 'Laptop again']], ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => 'Sure']]]]]);
    $store->append($thread, LOCAL_SESSION, $path, $yakEnd, $laptop, hash('sha256', $laptop), hash('sha256', substr($store->read($thread, LOCAL_SESSION, $path), -256)));
    Teleport::factory()->up()->inState(TeleportState::Completed)->create([
        'thread_id' => $thread->id,
        'user_id' => $user->id,
        'session_id' => LOCAL_SESSION,
        'completed_at' => '2026-11-14 14:00:00',
        'payload' => ['uploaded_files' => [['rel_path' => $path, 'length' => $yakEnd + strlen($laptop), 'sha256' => null]]],
    ]);

    $stints = app(LocalTurns::class)->summaries($thread->fresh());

    expect($stints)->toHaveCount(2)
        ->and($stints[0]['movedAt'])->toBeNull()
        ->and($stints[0]['count'])->toBe(2)
        ->and($stints[1]['movedAt'])->toBe('2026-11-14T12:00:00+00:00')
        ->and($stints[1]['count'])->toBe(1)
        ->and($stints[1]['turns'][0]['text'])->toBe('Laptop again');
});

it('answers the earlier turns like a missing thread when the policy hides it', function () {
    [$thread, $user] = teleportedThread();
    $stint = app(LocalTurns::class)->summaries($thread)[0]['stintId'];
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'view' ? false : null);

    $this->actingAs($user)->getJson(route('threads.local-turns', ['thread' => $thread, 'stint' => $stint, 'before' => 3]))->assertNotFound();
});
