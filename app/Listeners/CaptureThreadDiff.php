<?php

namespace App\Listeners;

use App\Enums\ThreadSandboxState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\Api\CodeFingerprint;
use App\Services\Threads\ThreadDiffCapture;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Stores the sandbox diff when a turn ends. A sandbox that is not running keeps
 * the previous diff, and so does a thread whose other turn is still running,
 * because that turn's end captures. A thread with API requests also gets its code fingerprint.
 */
class CaptureThreadDiff implements ShouldBeUnique, ShouldQueue
{
    public string $queue = 'default';

    public function __construct(private readonly ThreadDiffCapture $capture, private readonly CodeFingerprint $fingerprint) {}

    public function uniqueId(TurnCompleted|TurnFailed $event): string
    {
        return 'capture-thread-diff:' . $event->run->thread_id;
    }

    public function handleCompleted(TurnCompleted $event): void
    {
        $this->captureAfter($event->run);
    }

    public function handleFailed(TurnFailed $event): void
    {
        $this->captureAfter($event->run);
    }

    private function captureAfter(TaskRun $run): void
    {
        if ($run->thread_id === null) {
            return;
        }

        $thread = Thread::query()->withoutVisibilityScope()->find($run->thread_id);

        if ($thread === null || $thread->sandbox_state !== ThreadSandboxState::Running) {
            return;
        }

        if (ThreadTurns::runningTurn($thread) !== null) {
            return;
        }

        $this->capture->capture($thread);
        $this->fingerprintCode($thread);
    }

    /** Only a thread with API requests needs the value, and a failure never reaches the diff capture. */
    private function fingerprintCode(Thread $thread): void
    {
        try {
            if ($thread->apiRequests()->exists()) {
                $this->fingerprint->take($thread);
            }
        } catch (Throwable $exception) {
            Log::warning('The code fingerprint at the end of a turn failed.', ['exception' => $exception::class, 'threadId' => $thread->id]);
        }
    }
}
