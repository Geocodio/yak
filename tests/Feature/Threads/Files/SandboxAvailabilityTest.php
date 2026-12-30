<?php

use App\DataTransferObjects\Files\SandboxUnavailable;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Files\SandboxFileAvailability;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->private($this->owner)->create(['sandbox_state' => ThreadSandboxState::Running]);
    $this->check = function (ThreadSandboxState $state, array $attributes = [], ?User $user = null): ?SandboxUnavailable {
        $this->thread->forceFill(['sandbox_state' => $state, 'blocked_reason' => null, 'restore_requested_at' => null, 'status' => ThreadStatus::Open, ...$attributes])->save();

        return app(SandboxFileAvailability::class)->check($this->thread->fresh(), $user ?? $this->owner);
    };
});

it('serves a running sandbox and sends a thread on a computer there', function () {
    expect(($this->check)(ThreadSandboxState::Running))->toBeNull()
        ->and(($this->check)(ThreadSandboxState::Running, ['owner_side' => ThreadOwnerSide::Device]))->toEqual(new SandboxUnavailable('on_device'));
});

it('says why a sandbox is gone and whether it can be restored', function () {
    $closed = ['status' => ThreadStatus::Closed];
    $waiting = ['blocked_reason' => ThreadBlockReason::WaitingForSandbox];

    foreach ([ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed] as $state) {
        expect(($this->check)($state))->toEqual(new SandboxUnavailable('destroyed', canRestore: true))
            ->and(($this->check)($state, $closed))->toEqual(new SandboxUnavailable('closed_destroyed'));
    }

    expect(($this->check)(ThreadSandboxState::None))->toEqual(new SandboxUnavailable('destroyed', isNotCreated: true))
        ->and(($this->check)(ThreadSandboxState::None, $waiting))->toEqual(new SandboxUnavailable('destroyed', waitingForSlot: true, isNotCreated: true))
        ->and(($this->check)(ThreadSandboxState::None, ['blocked_reason' => ThreadBlockReason::RestoreFailed]))->toEqual(new SandboxUnavailable('destroyed', canRestore: true))
        ->and(($this->check)(ThreadSandboxState::None, $closed))->toEqual(new SandboxUnavailable('closed_destroyed'));

    YakTask::factory()->create(['thread_id' => $this->thread->id, 'status' => TaskStatus::Running]);

    expect(($this->check)(ThreadSandboxState::None))->toEqual(new SandboxUnavailable('destroyed', isNotCreated: true, isAboutToBeCreated: true));
});

it('says a queued or running restore is under way until the guard is old', function () {
    $queued = ['restore_requested_at' => now()];

    expect(($this->check)(ThreadSandboxState::Destroyed, $queued))->toEqual(new SandboxUnavailable('waking', restoring: true))
        ->and(($this->check)(ThreadSandboxState::Destroyed, [...$queued, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox]))->toEqual(new SandboxUnavailable('waking', waitingForSlot: true, restoring: true))
        ->and(($this->check)(ThreadSandboxState::Destroyed, [...$queued, 'status' => ThreadStatus::Closed]))->toEqual(new SandboxUnavailable('closed_destroyed'))
        ->and(($this->check)(ThreadSandboxState::Destroyed, ['restore_requested_at' => now()->subMinutes(31)]))->toEqual(new SandboxUnavailable('destroyed', canRestore: true))
        ->and(($this->check)(ThreadSandboxState::Starting))->toEqual(new SandboxUnavailable('waking', restoring: true));
});

it('answers waking at once for a sleeping sandbox and queues the wake', function (ThreadSandboxState $state) {
    Queue::fake();
    $this->thread->update(['sandbox_container' => 'yak-thread-files']);

    expect(($this->check)($state))->toEqual(new SandboxUnavailable('waking'))
        ->and(($this->check)($state, ['blocked_reason' => ThreadBlockReason::WaitingForSandbox]))->toEqual(new SandboxUnavailable('waking', waitingForSlot: true))
        ->and($this->thread->fresh()->sandbox_state)->toBe($state)
        ->and($this->sandboxes->calls)->toBe([])
        // The open session stops a settling cold start from pausing the sandbox again.
        ->and(app(ThreadSandbox::class)->hasOpenSession($this->thread->fresh()))->toBeTrue();

    Queue::assertPushed(WakeThreadSandboxJob::class, fn (WakeThreadSandboxJob $job): bool => $job->threadId === $this->thread->id);
})->with([ThreadSandboxState::Paused, ThreadSandboxState::Stopped]);

it('wakes and offers a restore for a person a private thread is shared with, like its owner', function () {
    Queue::fake();
    $shared = shareThreadWith($this->thread, $this->owner);

    expect(($this->check)(ThreadSandboxState::Paused, [], $shared))->toEqual(new SandboxUnavailable('waking'))
        ->and(($this->check)(ThreadSandboxState::Destroyed, [], $shared))->toEqual(new SandboxUnavailable('destroyed', canRestore: true));

    Queue::assertPushed(WakeThreadSandboxJob::class);
});

it('never wakes or restores for a person who cannot drive the thread', function () {
    Queue::fake();
    $stranger = User::factory()->create();

    foreach ([ThreadSandboxState::Paused, ThreadSandboxState::Stopped] as $state) {
        expect(($this->check)($state, [], $stranger))->toEqual(new SandboxUnavailable('asleep'));
    }

    expect(($this->check)(ThreadSandboxState::Destroyed, [], $stranger))->toEqual(new SandboxUnavailable('destroyed'))
        ->and($this->sandboxes->calls)->toBe([]);

    Queue::assertNotPushed(WakeThreadSandboxJob::class);
});
