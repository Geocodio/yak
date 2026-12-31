<?php

use App\Enums\TeleportState;
use App\Models\Device;
use App\Models\HeldThreadEvent;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSession;
use App\Services\Teleport\ThreadApiPayload;
use Illuminate\Support\Str;

function payloadFor(Thread $thread, Device $device): array
{
    return app(ThreadApiPayload::class)->build($thread->fresh(), $device);
}

it('has no owner device for a Yak-owned thread', function () {
    [$device] = makeDevice();
    $thread = Thread::factory()->create();

    expect(payloadFor($thread, $device)['owner_device'])->toBeNull();
});

it('flags whether the owner device is this one', function () {
    [$device] = makeDevice();
    $other = Device::factory()->create();
    $mine = Thread::factory()->ownedByDevice($device->id)->create();
    $theirs = Thread::factory()->ownedByDevice($other->id)->create();

    expect(payloadFor($mine, $device)['owner_device'])->toBe(['id' => $device->id, 'name' => $device->name, 'is_this_device' => true])
        ->and(payloadFor($theirs, $device)['owner_device']['is_this_device'])->toBeFalse();
});

it('fills last_teleport_up from the latest completed up teleport', function () {
    [$device] = makeDevice();
    $thread = Thread::factory()->create(['branch' => 'yak/x', 'repo' => 'acme/web']);
    expect(payloadFor($thread, $device)['last_teleport_up'])->toBeNull();

    Teleport::factory()->up()->inState(TeleportState::Failed)->create(['thread_id' => $thread->id]);
    Teleport::factory()->down()->inState(TeleportState::Completed)->create(['thread_id' => $thread->id]);
    $up = Teleport::factory()->up()->inState(TeleportState::Completed)->create([
        'thread_id' => $thread->id,
        'device_id' => $device->id,
        'completed_at' => now(),
        'branch_heads' => ['acme/web' => 'abc123', 'acme/api' => 'def456'],
    ]);

    expect(payloadFor($thread, $device)['last_teleport_up'])->toMatchArray([
        'teleport_id' => $up->id,
        'branch' => 'yak/x',
        'head_sha' => 'abc123',
        'device_id' => $device->id,
    ])->toHaveKey('at');
});

it('counts only undelivered held events', function () {
    [$device] = makeDevice();
    $thread = Thread::factory()->create();
    HeldThreadEvent::factory()->count(2)->create(['thread_id' => $thread->id]);
    HeldThreadEvent::factory()->create(['thread_id' => $thread->id, 'delivered_at' => now()]);

    expect(payloadFor($thread, $device)['held_event_count'])->toBe(2);
});

it('returns the thread shape over the API', function () {
    [$device, $token] = makeDevice();
    $thread = Thread::factory()->create(['branch' => 'yak/fix']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets', 'branch' => 'yak/fix', 'sandbox_path' => '/workspace']);
    ThreadSession::factory()->create(['thread_id' => $thread->id]);

    $response = $this->getJson("/api/cli/v1/threads/{$thread->public_id}", cliHeaders($token))->assertOk();

    foreach (['id', 'public_id', 'title', 'repo', 'branch', 'status', 'visibility', 'owner_side', 'owner_device', 'waiting_for_computer', 'turn_running', 'teleport', 'claude_account', 'active_session_id', 'last_teleport_up', 'held_event_count', 'repos', 'url'] as $key) {
        expect($response->json('thread'))->toHaveKey($key);
    }
    expect($response->json('thread.id'))->toBe($thread->id)
        ->and($response->json('thread.owner_side'))->toBe('yak')
        ->and($response->json('thread.repos.0.sandbox_path'))->toBe('/workspace')
        ->and($response->json('thread.url'))->toBe(route('threads.show', $thread));
    $response->assertHeader('X-Yak-Protocol', (string) config('yak.cli.protocol'));
});

it('finds a thread by session id', function () {
    [, $token] = makeDevice();
    $thread = Thread::factory()->create();
    $session = ThreadSession::factory()->create(['thread_id' => $thread->id]);

    $this->getJson("/api/cli/v1/threads/by-session/{$session->session_id}", cliHeaders($token))
        ->assertOk()->assertJsonPath('thread.id', $thread->id);
    $this->getJson('/api/cli/v1/threads/by-session/' . Str::uuid(), cliHeaders($token))->assertNotFound();
});

it('reports the waiting mark and the open teleport', function () {
    [$device, $token] = makeDevice();
    $thread = Thread::factory()->create(['waiting_for_computer_at' => now()]);
    $teleport = Teleport::factory()->down()->inState(TeleportState::WaitingForTurn)->create(['thread_id' => $thread->id, 'device_id' => $device->id]);

    $this->getJson("/api/cli/v1/threads/{$thread->public_id}", cliHeaders($token))
        ->assertOk()
        ->assertJsonPath('thread.waiting_for_computer', true)
        ->assertJsonPath('thread.teleport', ['teleport_id' => $teleport->id, 'direction' => 'down', 'device_id' => $device->id, 'state' => 'waiting_for_turn']);
});
