<?php

use App\Enums\TeleportState;
use App\Exceptions\TeleportError;
use App\Models\Device;
use App\Models\Teleport;
use App\Models\Thread;
use App\Services\Teleport\TeleportAuthorizer;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Teleport\ThreadOwnership;

beforeEach(function () {
    $this->device = Device::factory()->create();
    $this->thread = Thread::factory()->create();
});

function sessionAnswer(Device $device, Thread $thread, bool $write): string
{
    try {
        app(TeleportAuthorizer::class)->forSession($device, $thread, $write);
    } catch (TeleportError $error) {
        return $error->errorCode;
    }

    return 'allowed';
}

it('opens the session files by direction and state of the teleport', function () {
    $cases = [
        ['up', TeleportState::Open, 'allowed', 'allowed'],
        ['up', TeleportState::Preparing, 'allowed', 'no_open_teleport'],
        ['up', TeleportState::Ready, 'no_open_teleport', 'no_open_teleport'],
        ['up', TeleportState::Completed, 'no_open_teleport', 'no_open_teleport'],
        ['down', TeleportState::Open, 'no_open_teleport', 'no_open_teleport'],
        ['down', TeleportState::Preparing, 'no_open_teleport', 'no_open_teleport'],
        ['down', TeleportState::Ready, 'allowed', 'no_open_teleport'],
        ['down', TeleportState::Cancelled, 'no_open_teleport', 'no_open_teleport'],
        ['up', TeleportState::Expired, 'teleport_expired', 'teleport_expired'],
    ];
    $teleport = Teleport::factory()->create(['thread_id' => $this->thread->id, 'device_id' => $this->device->id]);
    $answers = [];

    foreach ($cases as [$direction, $state]) {
        $teleport->forceFill(['direction' => $direction, 'state' => $state])->save();
        $answers[] = [$direction, $state, sessionAnswer($this->device, $this->thread, write: false), sessionAnswer($this->device, $this->thread, write: true)];
    }

    expect($answers)->toBe($cases);
});

it('opens the session files only to the device and the thread of the teleport', function (TeleportState $state) {
    Teleport::factory()->up()->inState($state)->create(['thread_id' => $this->thread->id, 'device_id' => $this->device->id]);
    $otherDevice = Device::factory()->create(['user_id' => $this->device->user_id]);

    expect(sessionAnswer($otherDevice, $this->thread, write: false))->toBe('no_open_teleport')
        ->and(sessionAnswer($this->device, Thread::factory()->create(), write: false))->toBe('no_open_teleport');
})->with([TeleportState::Open, TeleportState::Expired]);

it('says how long a teleport lasts when it expired', function () {
    config(['yak.teleport.expiry_minutes' => 45]);
    Teleport::factory()->up()->inState(TeleportState::Expired)->create(['thread_id' => $this->thread->id, 'device_id' => $this->device->id]);

    expect(fn () => app(TeleportAuthorizer::class)->forSession($this->device, $this->thread, false))
        ->toThrow(fn (TeleportError $error) => expect($error->details)->toBe(['minutes' => 45]));
});

it('lets Yak run turns and finish replies only on a thread it holds', function (string $owner, ?TeleportState $state, bool $mayRun, bool $mayFinish) {
    if ($owner === 'device') {
        $this->thread->forceFill(['owner_side' => 'device', 'owner_device_id' => $this->device->id])->save();
    }

    if ($state !== null) {
        Teleport::factory()->down()->inState($state)->create(['thread_id' => $this->thread->id, 'device_id' => $this->device->id]);
    }

    // A teleport of another thread changes nothing.
    Teleport::factory()->down()->inState(TeleportState::Ready)->create(['device_id' => $this->device->id]);
    $ownership = app(ThreadOwnership::class);

    expect($ownership->yakMayRunTurns($this->thread))->toBe($mayRun)
        ->and($ownership->yakMayFinishReply($this->thread))->toBe($mayFinish);

    if (! $mayRun) {
        expect(fn () => $ownership->assertYakMayRunTurns($this->thread))->toThrow(ThreadNotOwnedByYak::class);
    }
})->with([
    'no teleport' => ['yak', null, true, true],
    'a finished teleport' => ['yak', TeleportState::Completed, true, true],
    'a teleport that prepares' => ['yak', TeleportState::Preparing, false, true],
    'a teleport that is ready' => ['yak', TeleportState::Ready, false, false],
    'on a computer' => ['device', null, false, false],
]);
