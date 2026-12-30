<?php

use App\Enums\TeleportState;
use App\Enums\ThreadOwnerSide;
use App\Exceptions\TeleportError;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Device;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Services\Teleport\OwnershipMover;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;

function deviceOwnedThreadWithTeleport(?Device $device = null): array
{
    $device ??= Device::factory()->create();
    $thread = Thread::factory()->create(['owner_side' => 'device', 'owner_device_id' => $device->id]);
    $teleport = Teleport::factory()->up()->inState(TeleportState::Preparing)->create(['thread_id' => $thread->id, 'device_id' => $device->id]);

    return [$thread, $teleport, $device];
}

it('moves a device thread to Yak and finishes the teleport in one step', function () {
    [$thread, $teleport, $device] = deviceOwnedThreadWithTeleport();
    $thread->update(['waiting_for_computer_at' => now()]);

    app(OwnershipMover::class)->toYak($thread, $teleport);

    expect($thread->refresh())
        ->owner_side->toBe(ThreadOwnerSide::Yak)
        ->owner_device_id->toBeNull()
        ->waiting_for_computer_at->toBeNull()
        ->first_teleported_at->not->toBeNull();
    expect($teleport->refresh())->state->toBe(TeleportState::Completed)->completed_at->not->toBeNull();
    expect($device->refresh())->last_teleport_thread_id->toBe($thread->id);
});

it('keeps the first teleport time on a later move', function () {
    [$thread, $teleport] = deviceOwnedThreadWithTeleport();
    $first = now()->subDay()->startOfSecond();
    $thread->update(['first_teleported_at' => $first]);

    app(OwnershipMover::class)->toYak($thread, $teleport);

    expect($thread->refresh()->first_teleported_at->equalTo($first))->toBeTrue();
});

it('moves a Yak thread to a device', function () {
    $device = Device::factory()->create();
    $thread = Thread::factory()->create();
    $teleport = Teleport::factory()->down()->inState(TeleportState::Ready)->create(['thread_id' => $thread->id, 'device_id' => $device->id]);

    app(OwnershipMover::class)->toDevice($thread, $device, $teleport);

    expect($thread->refresh())->owner_side->toBe(ThreadOwnerSide::Device)->owner_device_id->toBe($device->id);
    expect($teleport->refresh()->state)->toBe(TeleportState::Completed);
});

it('changes nothing when the teleport turned terminal in the meantime', function () {
    [$thread, $teleport, $device] = deviceOwnedThreadWithTeleport();
    Teleport::query()->whereKey($teleport->id)->update(['state' => TeleportState::Cancelled]);

    expect(fn () => app(OwnershipMover::class)->toYak($thread, $teleport))->toThrow(TeleportError::class);

    expect($thread->refresh())->owner_side->toBe(ThreadOwnerSide::Device)->owner_device_id->toBe($device->id);
    expect($teleport->refresh()->state)->toBe(TeleportState::Cancelled);
});

it('refuses a move that does not fit who owns the thread or which way the teleport goes', function (string $direction, string $move, string $owner, string $message) {
    [$thread, $teleport, $device] = deviceOwnedThreadWithTeleport();
    Teleport::query()->whereKey($teleport->id)->update(['direction' => $direction]);
    Thread::query()->whereKey($thread->id)->update(match ($owner) {
        'yak' => ['owner_side' => 'yak', 'owner_device_id' => null],
        'another device' => ['owner_device_id' => Device::factory()->create()->id],
        default => [],
    });
    $before = Thread::query()->findOrFail($thread->id)->only(['owner_side', 'owner_device_id']);
    $mover = app(OwnershipMover::class);

    expect(fn () => $move === 'toYak' ? $mover->toYak($thread, $teleport) : $mover->toDevice($thread, $device, $teleport))
        ->toThrow(TeleportError::class, $message);
    expect($thread->refresh()->only(['owner_side', 'owner_device_id']))->toBe($before)
        ->and($teleport->refresh()->state)->toBe(TeleportState::Preparing);
})->with([
    'up when Yak owns the thread already' => ['up', 'toYak', 'yak', 'changed hands'],
    'up when another device owns it' => ['up', 'toYak', 'another device', 'changed hands'],
    'down when a device owns it' => ['down', 'toDevice', 'the same device', 'changed hands'],
    'up with a down teleport' => ['down', 'toYak', 'the same device', 'no longer'],
    'down with an up teleport' => ['up', 'toDevice', 'yak', 'no longer'],
]);

it('no-ops the second of two concurrent moves', function () {
    [$thread, $teleport] = deviceOwnedThreadWithTeleport();
    $mover = app(OwnershipMover::class);
    $stale = Teleport::query()->find($teleport->id);

    $mover->toYak($thread, $teleport);

    expect(fn () => $mover->toYak($thread, $stale))->toThrow(TeleportError::class, 'no longer');
    expect($thread->refresh()->owner_side)->toBe(ThreadOwnerSide::Yak);
});

it('appends a thread state event carrying the new owner side', function () {
    [$thread, $teleport] = deviceOwnedThreadWithTeleport();

    app(OwnershipMover::class)->toYak($thread, $teleport);

    $event = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'thread')->latest('sequence')->firstOrFail();
    expect($event->payload['ownerSide'])->toBe('yak');
});

it('refreshes the sidebar when a computer takes the thread', function () {
    $device = Device::factory()->create();
    $thread = Thread::factory()->create();
    $teleport = Teleport::factory()->down()->inState(TeleportState::Ready)->create(['thread_id' => $thread->id, 'device_id' => $device->id]);
    // Creating the thread already queued a pass, which holds the unique lock.
    Cache::lock('laravel_unique_job:' . RecordThreadStatesJob::class . ':' . $thread->id)->forceRelease();
    Bus::fake([RecordThreadStatesJob::class]);

    app(OwnershipMover::class)->toDevice($thread, $device, $teleport);

    Bus::assertDispatched(RecordThreadStatesJob::class, fn (RecordThreadStatesJob $job): bool => $job->rootThreadId === $thread->id);
});
