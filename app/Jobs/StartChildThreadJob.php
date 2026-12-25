<?php

namespace App\Jobs;

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Models\Thread;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\ThreadBusy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Builds a child thread's sandbox and starts its first turn, off the tool
 * call that spawned it. A child that must wait for a sandbox or a busy thread
 * is released for 30 seconds and tried again.
 *
 * ChildSpawner::requestStart stamps start_requested_at on the child before it
 * queues this job, and no second job is queued while the stamp is set. The
 * stamp is durable, so it holds however long the job lives. The job clears it
 * when it finishes or fails for good. A child that gets no place stays queued
 * and its job ends: each place that becomes free and the minute sweep ask again,
 * so waiting is never a failure.
 * ChildSpawner::start also holds a per-child cache lock, so a redelivered job
 * never builds the same sandbox twice at once.
 */
class StartChildThreadJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    /** Copying the files of a brief from the parent's sandbox can take longer than the default of its worker. */
    public int $timeout = 120;

    public function __construct(public readonly int $childThreadId) {}

    public function handle(ChildSpawner $spawner): void
    {
        $child = Thread::query()->withoutGlobalScopes()->find($this->childThreadId);

        if ($child !== null && $child->isOpen() && $child->rootThread()->stack_stopped_at === null) {
            try {
                $spawner->start($child);
            } catch (ThreadBusy) {
                $child->refresh()->forceFill(['queued_for_slot_at' => $child->queued_for_slot_at ?? now()])->save();
            }
        }

        $spawner->finishStartRequest($this->childThreadId);
    }

    public function failed(Throwable $exception): void
    {
        app(ChildSpawner::class)->finishStartRequest($this->childThreadId);
        Log::error('A child thread could not start', ['thread' => $this->childThreadId, 'error' => $exception->getMessage()]);

        $child = Thread::query()->withoutGlobalScopes()->find($this->childThreadId);

        if ($child !== null && $child->isOpen()) {
            // It failed, so it waits for a person or its parent and no longer for a place.
            $child->forceFill([
                'queued_for_slot_at' => null,
                ...($child->blocked_reason === null && $child->kind !== ThreadKind::Research && ! $child->runs()->exists() ? ['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()] : []),
            ])->save();
            app(ChildOutcomeRecorder::class)->recordStartFailed($child, $exception->getMessage());
        }
    }
}
