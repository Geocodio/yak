<?php

use App\Enums\EvictionReason;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\SandboxCapacity;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';

beforeEach(function () {
    config(['yak.threads.awake_cap' => 3, 'yak.threads.person_awake_cap' => 2, 'yak.threads.eviction_grace_minutes' => 10, 'yak.threads.memory_floor_gb' => 8]);
});

function slotPaused(array $attributes = []): Thread
{
    return Thread::factory()->paused()->create(['last_activity_at' => now()->subHour(), ...$attributes]);
}

test('a full host wakes another sandbox only when a paused one is past the grace time', function (?int $pausedMinutes, bool $canWake) {
    previewSandboxThread();
    previewSandboxThread();
    $pausedMinutes === null ? previewSandboxThread() : slotPaused(['last_activity_at' => now()->subMinutes($pausedMinutes)]);
    $thread = Thread::factory()->stopped()->create();

    expect(app(SandboxCapacity::class)->needsEviction($thread))->toBe(EvictionReason::GlobalCap)
        ->and(app(SandboxCapacity::class)->canWake($thread))->toBe($canWake);
})->with(['nothing paused' => [null, false], 'paused for 2 minutes' => [2, false], 'paused for 11 minutes' => [11, true]]);

test('a host with a free place needs no eviction', function () {
    previewSandboxThread();
    previewSandboxThread();
    $thread = Thread::factory()->stopped()->create();

    expect(app(SandboxCapacity::class)->needsEviction($thread))->toBeNull()
        ->and(app(SandboxCapacity::class)->canWake($thread))->toBeTrue();
});

test('the share of one person counts only while another person waits, and then gives up the own oldest sandbox', function () {
    config(['yak.threads.awake_cap' => 10]);
    [$owner, $other] = User::factory()->count(2)->create();
    slotPaused(['owner_user_id' => $other->id, 'last_activity_at' => now()->subDays(2)]);
    $older = slotPaused(['owner_user_id' => $owner->id, 'last_activity_at' => now()->subDay()]);
    slotPaused(['owner_user_id' => $owner->id]);
    $thread = Thread::factory()->stopped()->create(['owner_user_id' => $owner->id]);
    $capacity = app(SandboxCapacity::class);

    expect($capacity->needsEviction($thread))->toBeNull();

    Thread::factory()->create(['owner_user_id' => User::factory()->create()->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);

    expect($capacity->needsEviction($thread))->toBe(EvictionReason::PersonShare)
        ->and($capacity->evictionCandidate($thread, EvictionReason::PersonShare)?->id)->toBe($older->id);
});

test('a child counts against the owner of its main thread and a shared sandbox counts once', function () {
    $owner = User::factory()->create();
    $root = previewSandboxThread(['owner_user_id' => $owner->id]);
    Thread::factory()->child($root)->create(['sandbox_container' => 'yak-thread-child', 'sandbox_state' => ThreadSandboxState::Running, 'owner_user_id' => null]);
    Thread::factory()->child($root)->create(['sandbox_container' => $root->sandbox_container, 'sandbox_state' => ThreadSandboxState::Running]);

    expect(app(SandboxCapacity::class)->awakeCountFor($owner->id))->toBe(2)
        ->and(app(SandboxCapacity::class)->awakeCount())->toBe(2);
});

test('memory under the floor of the main server asks for the oldest paused sandbox', function () {
    $manager = app(SandboxManager::class);
    $manager->memoryBytes = 8 * 1024 ** 3 - 1;
    slotPaused();
    $oldest = slotPaused(['last_activity_at' => now()->subHours(5)]);
    $thread = Thread::factory()->stopped()->create();
    $capacity = app(SandboxCapacity::class);

    expect($capacity->needsEviction($thread))->toBe(EvictionReason::MemoryFloor)
        ->and($capacity->evictionCandidate($thread, EvictionReason::MemoryFloor)?->id)->toBe($oldest->id);

    $manager->memoryBytes = 8 * 1024 ** 3;

    expect($capacity->ramBelowFloor())->toBeFalse();
});

test('a sandbox with a turn is never given up, and only stopped ones can be destroyed, oldest first', function () {
    $busy = slotPaused(['last_activity_at' => now()->subDays(2)]);
    TaskRun::factory()->create(['thread_id' => $busy->id, 'turn_state' => TurnState::Running]);
    $idle = slotPaused();
    $newer = Thread::factory()->stopped()->create(['last_activity_at' => now()->subDay()]);
    $older = Thread::factory()->stopped()->closed()->create(['last_activity_at' => now()->subDays(5)]);

    expect(app(SandboxCapacity::class)->evictionCandidate($newer, EvictionReason::GlobalCap)?->id)->toBe($idle->id)
        ->and(app(SandboxCapacity::class)->destroyCandidates()->modelKeys())->toBe([$older->id, $newer->id]);
});

test('the pool is full above the limit, not at it', function (float $used, bool $isOver) {
    config(['yak.threads.pool_watermark_percent' => 80]);
    app(SandboxManager::class)->poolPercent = $used;

    expect(app(SandboxCapacity::class)->poolOverWatermark())->toBe($isOver);
})->with([[80.0, false], [80.1, true]]);

test('counts, limits and candidates are kept per server', function () {
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.memory_floor_gb' => 1, 'yak.threads.pool_watermark_percent' => 80]);
    reachableServer('runner-1', ['memory_available' => 1024 ** 3 - 1, 'pool_used' => 90]);
    reachableServer('runner-2', ['pool_used' => null, 'pool_total' => null]);
    reachableServer('runner-3', ['memory_available' => 1024 ** 3]);
    previewSandboxThread(['sandbox_host' => null]);
    $onLocal = slotPaused(['sandbox_host' => 'local']);
    // Older than the one on the main server, so only the server filter can pass over it.
    $onRunner = slotPaused(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $stopped = Thread::factory()->stopped()->create(['sandbox_host' => 'runner-1']);
    Thread::factory()->stopped()->create();
    $capacity = app(SandboxCapacity::class);

    expect([$capacity->awakeCount(), $capacity->awakeCount('local'), $capacity->awakeCount('runner-1')])->toBe([3, 2, 1])
        ->and(array_map($capacity->ramBelowFloor(...), ['runner-1', 'runner-3', 'runner-9']))->toBe([true, false, false])
        ->and(array_map($capacity->poolOverWatermark(...), ['runner-1', 'runner-2', 'runner-9']))->toBe([true, false, false])
        ->and($capacity->evictionCandidate($stopped, EvictionReason::GlobalCap, 'runner-1')?->id)->toBe($onRunner->id)
        ->and($capacity->evictionCandidate($stopped, EvictionReason::GlobalCap, 'local')?->id)->toBe($onLocal->id)
        ->and($capacity->evictionCandidate($stopped, EvictionReason::MemoryFloor)?->id)->toBe($onRunner->id)
        ->and($capacity->destroyCandidates('runner-1')->modelKeys())->toBe([$stopped->id])
        ->and($capacity->destroyCandidates()->count())->toBe(2);
});
