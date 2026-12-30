<?php

use App\Enums\TeleportState;
use App\Models\Device;
use App\Models\Teleport;
use App\Models\Thread;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Teleport\ThreadOwnership;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

it('lets Yak run and finish a turn only on a thread it holds', function (string $side, ?TeleportState $state, bool $mayRun, bool $mayFinish) {
    $thread = Thread::factory()->create(['owner_side' => $side]);

    if ($state !== null) {
        Teleport::factory()->down()->inState($state)->create(['thread_id' => $thread->id]);
    }

    $ownership = app(ThreadOwnership::class);

    expect($ownership->yakMayRunTurns($thread))->toBe($mayRun)
        ->and($ownership->yakMayFinishReply($thread))->toBe($mayFinish);
})->with([
    'on Yak' => ['yak', null, true, true],
    'on a computer' => ['device', null, false, false],
    'teleport preparing' => ['yak', TeleportState::Preparing, false, true],
    'teleport ready' => ['yak', TeleportState::Ready, false, false],
    'teleport completed' => ['yak', TeleportState::Completed, true, true],
]);

it('refuses to start or steer a turn on a device-owned thread', function () {
    [$thread, $task] = threadWithTask();
    fakeTurnCollaborators();
    $thread->forceFill(['owner_side' => 'device', 'owner_device_id' => Device::factory()->create()->id])->save();
    $turns = app(ThreadTurns::class);

    expect(fn () => $turns->start($task, 'go', null, null))->toThrow(ThreadNotOwnedByYak::class)
        ->and(fn () => $turns->steer($thread, 'hey', null, null))->toThrow(ThreadNotOwnedByYak::class)
        ->and($thread->runs()->count())->toBe(0);
});
