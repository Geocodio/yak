<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Jobs\RetryThreadRestoreJob;
use App\Models\Device;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

it('queues one restore for the owner of a private thread, however often the button is pressed', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create(['blocked_reason' => ThreadBlockReason::RestoreFailed]);

    $this->actingAs($owner)->post(route('threads.restore.retry', $thread))->assertSessionHas('success', 'Retrying the restore.');
    $this->post(route('threads.restore.retry', $thread))->assertSessionHas('error', 'The restore is already running.');

    expect($thread->fresh()->restore_requested_at?->toIso8601String())->toBe(now()->toIso8601String());
    Queue::assertPushed(RetryThreadRestoreJob::class, 1);
    Queue::assertPushed(RetryThreadRestoreJob::class, fn (RetryThreadRestoreJob $job) => $job->thread->is($thread) && $job->requestedAt?->equalTo(now()) === true);
});

it('restores a removed sandbox for a teammate and leaves it marked as removed until the job runs', function () {
    $thread = Thread::factory()->destroyed()->create();

    $this->actingAs(User::factory()->create())->post(route('threads.restore.retry', $thread))->assertSessionHas('success', 'Retrying the restore.');

    Queue::assertPushed(RetryThreadRestoreJob::class, 1);
    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($thread->fresh()->restore_requested_at)->not->toBeNull();
});

it('hides a private thread from a second user and from an admin', function (bool $isAdmin) {
    $thread = Thread::factory()->private()->create(['blocked_reason' => ThreadBlockReason::RestoreFailed]);
    $user = User::factory()->create(['is_admin' => $isAdmin]);

    $this->actingAs($user)->post(route('threads.restore.retry', $thread))->assertNotFound();

    Queue::assertNothingPushed();
})->with(['second user' => [false], 'admin' => [true]]);

it('refuses and queues nothing', function (array $threadState, string $sentence) {
    if (isset($threadState['owner_side'])) {
        $threadState['owner_device_id'] = Device::factory()->create()->id;
    }
    $thread = Thread::factory()->create($threadState);

    $this->actingAs(User::factory()->create())->post(route('threads.restore.retry', $thread))->assertSessionHas('error', $sentence);

    Queue::assertNothingPushed();
})->with([
    'nothing to restore' => [[], 'Nothing needs restoring.'],
    'a restore holds the sandbox' => [['blocked_reason' => ThreadBlockReason::RestoreFailed, 'lock_holder' => ThreadLockHolder::Sandbox, 'lock_turn_id' => 'restore'], 'The restore is already running.'],
    'the sandbox is busy and no restore failed' => [['lock_holder' => ThreadLockHolder::Sandbox, 'lock_turn_id' => 'restore'], 'The restore is already running.'],
    'a closed thread' => [['blocked_reason' => ThreadBlockReason::RestoreFailed, 'status' => 'closed'], 'This thread is closed.'],
    'a computer owns the thread' => [['blocked_reason' => ThreadBlockReason::RestoreFailed, 'owner_side' => 'device'], 'Your computer is working on this thread. Hand it back to Yak before continuing.'],
]);

it('retries while a turn waits for the sandbox, but not while one runs', function (TurnState $state, string $flash, int $jobs) {
    $thread = Thread::factory()->create(['blocked_reason' => ThreadBlockReason::RestoreFailed]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => $state, 'finished_at' => null]);
    $thread->update(['lock_holder' => ThreadLockHolder::Sandbox, 'lock_turn_id' => (string) $run->id]);

    $this->actingAs(User::factory()->create())->post(route('threads.restore.retry', $thread))->assertSessionHas($flash);

    Queue::assertPushed(RetryThreadRestoreJob::class, $jobs);
})->with([
    'waiting' => [TurnState::Pending, 'success', 1],
    'running' => [TurnState::Running, 'error', 0],
]);

it('restores the sandbox of the thread when the job runs', function () {
    $thread = Thread::factory()->create(['blocked_reason' => ThreadBlockReason::RestoreFailed]);
    $this->mock(ThreadSandbox::class)->shouldReceive('restoreIfNeeded')->once()->withArgs(fn (Thread $restored) => $restored->is($thread))->andReturn(SandboxWake::ready());

    (new RetryThreadRestoreJob($thread))->handle(app(ThreadSandbox::class));
});
