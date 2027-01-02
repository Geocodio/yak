<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\EvictionReason;
use App\Enums\RestoreStepStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Jobs\RetryThreadRestoreJob;
use App\Jobs\Threads\RestoreThreadPreviewJob;
use App\Models\Thread;
use App\Models\ThreadRestoreStep;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewRestore;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadSandbox;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-16 10:14:00'));
    $user = User::factory()->create(['name' => 'Test person']);
    $this->thread = privateThreadOf($user, ['repo' => 'example/api', 'sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null]);
    $headers = phoneHeadersFor($user);
    $this->retry = fn () => $this->postJson(appThreadPath($this->thread, '/restore/retry'), [], $headers);
    $this->previewRestore = fn () => $this->postJson(appThreadPath($this->thread, '/preview/restore'), [], $headers);
});

/** The job of the restore the thread asked for, run as its `$attempt`th try. It may be released only as `$release` says. */
function phoneRestoreJob(Thread $thread, ?CarbonImmutable $requestedAt = null, int $attempt = 1, ?int $release = null): RetryThreadRestoreJob
{
    $queueJob = Mockery::mock(QueueJob::class);
    $queueJob->shouldReceive('attempts')->andReturn($attempt);
    $release === null ? $queueJob->shouldNotReceive('release') : $queueJob->shouldReceive('release')->once()->with($release);
    $job = new RetryThreadRestoreJob($thread, $requestedAt ?? $thread->restore_requested_at);
    $job->setJob($queueJob);

    return $job;
}

/** No sandbox slot is free and nothing can make room. */
function phoneRestoreWithoutSlot(): void
{
    $capacity = test()->mock(SandboxCapacity::class);
    $capacity->shouldReceive('takePlace')->andReturn(EvictionReason::GlobalCap);
    $capacity->shouldReceive('evictionCandidate')->andReturnNull();
}

it('restores a removed sandbox once until the last request is 30 minutes old', function () {
    Queue::fake();

    foreach ([0, 0, 5, 24] as $minutes) {
        $this->travel($minutes)->minutes();
        ($this->retry)()->assertOk()->assertExactJson(['status' => 'restoring']);
    }

    Queue::assertPushed(RetryThreadRestoreJob::class, 1);
    expect($this->thread->fresh()->restore_requested_at->toDateTimeString())->toBe('2026-11-16 10:14:00');
    Queue::assertPushed(RetryThreadRestoreJob::class, fn (RetryThreadRestoreJob $job) => $job->requestedAt?->toDateTimeString() === '2026-11-16 10:14:00');

    // The job of that request died. A sandbox that is still being removed is restored too.
    $this->travel(2)->minutes();
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroying]);
    ($this->retry)()->assertOk();

    Queue::assertPushed(RetryThreadRestoreJob::class, 2);
    expect($this->thread->fresh()->restore_requested_at->toDateTimeString())->toBe('2026-11-16 10:45:00');
});

it('refuses to restore a sandbox that was not removed or runs on a computer', function () {
    Queue::fake();

    foreach ([ThreadSandboxState::Running, ThreadSandboxState::Paused, ThreadSandboxState::Stopped, ThreadSandboxState::None] as $state) {
        $this->thread->update(['sandbox_state' => $state]);
        ($this->retry)()->assertStatus(409)->assertJsonPath('error', 'nothing_to_restore')->assertJsonPath('message', 'Nothing needs restoring.');
    }

    $this->thread->update(['sandbox_state' => ThreadSandboxState::Destroyed, 'owner_side' => ThreadOwnerSide::Device]);
    ($this->retry)()->assertStatus(409)->assertJsonPath('error', 'thread_owned_by_device')->assertJsonPath('message', ThreadRecovery::DEVICE_SENTENCE);

    Queue::assertNotPushed(RetryThreadRestoreJob::class);
    expect($this->thread->fresh()->restore_requested_at)->toBeNull();
});

it('answers busy when the thread row is locked too long', function () {
    Queue::fake();
    $timeout = new QueryException('sqlite', 'select 1', [], new PDOException('lock wait timeout'));
    $timeout->errorInfo = [null, 1205, 'Lock wait timeout exceeded'];
    Thread::retrieved(fn () => throw $timeout);

    expect(fn () => app(ThreadRecovery::class)->retryRestore($this->thread))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(503)->and($exception->getMessage())->toBe('Yak is still handling another request for this thread. Try again in a moment.'));

    Queue::assertNothingPushed();
});

it('clears its own guard when the job ends and leaves a newer one', function (bool $throws) {
    $this->thread->update(['restore_requested_at' => now()]);
    $sandbox = $this->mock(ThreadSandbox::class);
    $expectation = $sandbox->shouldReceive('restoreIfNeeded')->twice();
    $throws ? $expectation->andThrow(new RuntimeException('boom')) : $expectation->andReturn(SandboxWake::ready());
    $run = function (RetryThreadRestoreJob $job) use ($sandbox, $throws): void {
        $throws ? expect(fn () => $job->handle($sandbox))->toThrow(RuntimeException::class) : $job->handle($sandbox);
    };

    $run(phoneRestoreJob($this->thread, now()->subMinutes(31)));
    expect($this->thread->fresh()->restore_requested_at->toDateTimeString())->toBe('2026-11-16 10:14:00');

    $run(phoneRestoreJob($this->thread));
    expect($this->thread->fresh()->restore_requested_at)->toBeNull();
})->with([false, true]);

it('does nothing in a job for a sandbox that is still there', function () {
    Queue::fake();
    $step = ThreadRestoreStep::query()->forceCreate(['thread_id' => $this->thread->id, 'position' => 1, 'step' => 'create_sandbox', 'status' => 'succeeded', 'finished_at' => now()->subHour()]);
    $before = $step->fresh()->toArray();

    foreach ([ThreadSandboxState::Running, ThreadSandboxState::Paused, ThreadSandboxState::Stopped] as $state) {
        $this->thread->update(['sandbox_state' => $state, 'sandbox_container' => 'yak-thread-1', 'restore_requested_at' => now()]);

        phoneRestoreJob($this->thread)->handle(app(ThreadSandbox::class));

        expect($this->thread->fresh()->restore_requested_at)->toBeNull();
    }

    expect(app(SandboxManager::class)->calls)->toBe([])
        ->and($step->fresh()->toArray())->toBe($before)
        ->and(ThreadRestoreStep::query()->count())->toBe(1);
});

it('waits for a removal that still holds the sandbox', function () {
    $this->thread->update(['restore_requested_at' => now()]);
    $sandbox = $this->mock(ThreadSandbox::class);
    $sandbox->shouldReceive('restoreIfNeeded')->once()->andReturnNull();

    phoneRestoreJob($this->thread, release: 15)->handle($sandbox);

    expect($this->thread->fresh()->restore_requested_at)->not->toBeNull();
});

it('keeps the guard of a restore that waits for a slot', function () {
    Queue::fake();
    $this->thread->update(['restore_requested_at' => now()]);
    phoneRestoreWithoutSlot();

    phoneRestoreJob($this->thread, release: 30)->handle(app(ThreadSandbox::class));

    expect($this->thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox)
        ->and($this->thread->fresh()->restore_requested_at)->not->toBeNull();
    ($this->retry)()->assertOk();
    Queue::assertNothingPushed();
});

it('gives up on a slot after its releases', function () {
    $this->thread->update(['restore_requested_at' => now()]);
    phoneRestoreWithoutSlot();

    phoneRestoreJob($this->thread, attempt: 21)->handle(app(ThreadSandbox::class));

    $thread = $this->thread->fresh();
    expect($thread->restore_requested_at)->toBeNull()
        ->and($thread->blocked_reason)->toBeNull()
        ->and($thread->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

it('clears the guard when the worker kills the job', function () {
    $this->thread->update(['restore_requested_at' => now()]);

    phoneRestoreJob($this->thread)->failed(new RuntimeException('timed out'));

    expect($this->thread->fresh()->restore_requested_at)->toBeNull();
});

it('runs on the deployments queue, within the life of the sandbox lock', function () {
    $job = new RetryThreadRestoreJob($this->thread, now());

    expect([$job->queue, $job->timeout, $job->tries, $job->maxExceptions, $job->failOnTimeout])->toBe(['yak-deployments', 900, 21, 1, true])
        ->and((new ReflectionClassConstant(ThreadSandbox::class, 'LOCK_SECONDS'))->getValue())->toBeGreaterThanOrEqual($job->timeout);
});

it('runs the restorer for a failed restore on a running sandbox', function () {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-1', 'blocked_reason' => ThreadBlockReason::RestoreFailed]);
    $this->mock(SandboxRestorer::class)->shouldReceive('restore')->once()->andReturnTrue();

    expect(app(ThreadSandbox::class)->restoreIfNeeded($this->thread)?->ready)->toBeTrue();
});

it('starts no terminal restore while a preview restore runs or was just sent', function () {
    Queue::fake();
    ThreadRestoreStep::factory()->create(['thread_id' => $this->thread->id, 'status' => RestoreStepStatus::Running, 'started_at' => now()->subMinute()]);

    ($this->retry)()->assertOk();
    ThreadRestoreStep::query()->delete();
    Cache::put(ThreadPreviewRestore::dispatchKey($this->thread), true, 300);
    ($this->retry)()->assertOk();

    Queue::assertNothingPushed();
    expect($this->thread->fresh()->restore_requested_at)->toBeNull();
});

it('starts no preview restore while a terminal restore is queued, until that one is stale', function () {
    Queue::fake();

    ($this->retry)()->assertOk();
    ($this->previewRestore)()->assertStatus(202);

    Queue::assertPushed(RetryThreadRestoreJob::class, 1);
    Queue::assertNotPushed(RestoreThreadPreviewJob::class);

    $this->travel(ThreadRecovery::RESTORE_GUARD_SECONDS + 5)->seconds();
    ($this->previewRestore)()->assertStatus(202);

    Queue::assertPushed(RestoreThreadPreviewJob::class, 1);
});
