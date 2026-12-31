<?php

use App\Models\Device;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

it('refuses to start or steer a turn on a device-owned thread', function () {
    [$thread, $task] = threadWithTask();
    fakeTurnCollaborators();
    $thread->forceFill(['owner_side' => 'device', 'owner_device_id' => Device::factory()->create()->id])->save();
    $turns = app(ThreadTurns::class);

    expect(fn () => $turns->start($task, 'go', null, null))->toThrow(ThreadNotOwnedByYak::class)
        ->and(fn () => $turns->steer($thread, 'hey', null, null))->toThrow(ThreadNotOwnedByYak::class)
        ->and($thread->runs()->count())->toBe(0);
});
