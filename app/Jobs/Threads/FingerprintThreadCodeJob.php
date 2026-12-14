<?php

namespace App\Jobs\Threads;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Services\Threads\Api\CodeFingerprint;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Takes the code fingerprint at the end of a turn. It runs on the API request queue, whose worker allows 360 seconds,
 * because the `default` worker stops a job after 30 seconds and the fingerprint may need 10 for the lock and 20 for
 * its work. One try; a sandbox that is not running is left alone and never woken, and nothing escapes the job.
 */
class FingerprintThreadCodeJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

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
                $fingerprint->take($thread);
            }
        } catch (Throwable $exception) {
            Log::warning('The code fingerprint at the end of a turn failed.', ['exception' => $exception::class, 'threadId' => $this->threadId]);
        }
    }
}
