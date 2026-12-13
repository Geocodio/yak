<?php

use App\Enums\EvictionReason;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\User;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Threads\SandboxCapacity;
use Illuminate\Support\Facades\DB;

it('0 means as many as fit and is the default', function () {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 4]);
    $owner = User::factory()->create();
    $parent = Thread::factory()->create(['owner_user_id' => $owner->id, 'sandbox_container' => 'c-parent', 'sandbox_state' => ThreadSandboxState::Running]);
    $limit = app(ChildAwakeLimit::class);

    expect((int) config('yak.threads.child_awake_limit'))->toBe(0)
        ->and($parent->fresh()->child_awake_limit)->toBe(0)
        ->and($limit->hasFreeSlot($parent))->toBeTrue();

    $limit->set($parent, 0);
    expect($parent->fresh()->child_awake_limit)->toBe(0);
});

it('open threads with the old default change with the migration', function () {
    $oldDefault = Thread::factory()->create(['status' => 'open']);
    $chosen = Thread::factory()->create(['status' => 'open']);
    $closed = Thread::factory()->closed()->create();
    DB::table('threads')->whereIn('id', [$oldDefault->id, $closed->id])->update(['child_awake_limit' => 3]);
    DB::table('threads')->where('id', $chosen->id)->update(['child_awake_limit' => 2]);
    $migration = require database_path('migrations/2027_01_01_000101_child_awake_limit_means_as_many_as_fit.php');

    $migration->up();
    $migration->up();

    expect($oldDefault->fresh()->child_awake_limit)->toBe(0)
        ->and($chosen->fresh()->child_awake_limit)->toBe(2)
        ->and($closed->fresh()->child_awake_limit)->toBe(3);
});

it('one person\'s job uses all free places when nobody else waits', function () {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 2]);
    $owner = User::factory()->create();
    $parent = Thread::factory()->create(['owner_user_id' => $owner->id, 'sandbox_container' => 'c-parent', 'sandbox_state' => ThreadSandboxState::Running]);
    foreach (range(1, 4) as $number) {
        Thread::factory()->child($parent)->create(['owner_user_id' => $owner->id, 'sandbox_container' => "c-{$number}", 'sandbox_state' => ThreadSandboxState::Running]);
    }

    expect(app(SandboxCapacity::class)->needsEviction($parent))->toBeNull()
        ->and(app(ChildAwakeLimit::class)->hasFreeSlot($parent))->toBeTrue();
});

it('when another person waits, the next free place is theirs and no running sandbox is stopped', function () {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 2]);
    [$owner, $other] = [User::factory()->create(), User::factory()->create()];
    $parent = Thread::factory()->create(['owner_user_id' => $owner->id, 'sandbox_container' => 'c-parent', 'sandbox_state' => ThreadSandboxState::Running]);
    $child = Thread::factory()->child($parent)->create(['owner_user_id' => $owner->id, 'sandbox_container' => 'c-1', 'sandbox_state' => ThreadSandboxState::Running]);
    Thread::factory()->create(['owner_user_id' => $other->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    $capacity = app(SandboxCapacity::class);

    expect($capacity->needsEviction($parent))->toBe(EvictionReason::PersonShare)
        ->and($capacity->canWake($parent))->toBeFalse()
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});
