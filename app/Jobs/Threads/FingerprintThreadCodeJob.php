<?php

namespace App\Jobs\Threads;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Services\Threads\Api\CodeFingerprint;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Takes the code fingerprint at the end of a turn. It runs on the API request queue, whose worker allows 360 seconds,
 * because the `default` worker stops a job after 30 seconds and the fingerprint may need 30 for the lock and 25 for
 * its work (55 in all; the job's limit is 90). A turn end that comes while one runs queues a second job, which takes
 * the lock when the first is done and so reads the newer code. One try; a sandbox that is not running is left alone
 * and never woken, and nothing escapes the job.
 */
class FingerprintThreadCodeJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** A second job of the thread waits in the queue while one runs, then waits here for the lock. */
    public const LOCK_WAIT_SECONDS = 30;

    public int $timeout = 90;

    public int $uniqueFor = 90;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('yak-api-requests');
    }

    public function uniqueId(): string
    {
        return "fingerprint-thread-code:{$this->threadId}";
    }

    public function handle(CodeFingerprint $fingerprint): void
    {
        try {
            $thread = Thread::query()->withoutVisibilityScope()->find($this->threadId);

            if ($thread !== null && $thread->sandbox_state === ThreadSandboxState::Running) {
                $fingerprint->take($thread, self::LOCK_WAIT_SECONDS);
            }
        } catch (Throwable $exception) {
            Log::warning('The code fingerprint at the end of a turn failed.', ['exception' => $exception::class, 'threadId' => $this->threadId]);
        }
    }
}
