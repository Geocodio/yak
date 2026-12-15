<?php

namespace App\Jobs;

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Exceptions\PushRightNotTaken;
use App\Models\Thread;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Wakes a thread's sandbox (resume, start or restore) and refreshes its GitHub token, off the request that
 * needed it. Requests answer "waking" at once, queue this job, and read the thread's state when asked again.
 * One job per thread is pending at a time; a request that arrives while it runs relies on that run.
 */
class WakeThreadSandboxJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const REFUSAL_SECONDS = 120;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $threadId)
    {
        $this->onQueue('yak-deployments');
    }

    public function uniqueId(): string
    {
        return (string) $this->threadId;
    }

    /**
     * Queues the wake for a thread whose sandbox is not ready to be used; a ready one only gets its token refreshed.
     */
    public static function request(Thread $thread): void
    {
        self::dispatch($thread->id);
    }

    /**
     * Whether a sandbox can be used right now without waking, restarting or restoring anything. A thread that
     * shares its parent's sandbox is as awake as the parent.
     */
    public static function isAwake(Thread $thread): bool
    {
        $holder = $thread->sharesParentSandbox()
            ? (Thread::query()->withoutGlobalScopes()->find($thread->parent_thread_id) ?? $thread)
            : $thread;

        return $holder->sandbox_state === ThreadSandboxState::Running
            && ! $holder->needs_sandbox_restart
            && $holder->blocked_reason !== ThreadBlockReason::RestoreFailed;
    }

    /**
     * The refusal code a finished wake left for the next request, once: a shell is never opened while it stands.
     */
    public static function takeRefusal(Thread $thread): ?string
    {
        $code = Cache::pull(self::refusalKey($thread->id));

        return is_string($code) ? $code : null;
    }

    public function handle(ThreadSandbox $sandbox): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);

        if ($thread === null) {
            return;
        }

        try {
            $sandbox->ensureAwake($thread);
        } catch (PushRightNotTaken) {
            Cache::put(self::refusalKey($this->threadId), PushRightNotTaken::CODE, self::REFUSAL_SECONDS);
        }
    }

    private static function refusalKey(int $threadId): string
    {
        return "sandbox-wake:refused:{$threadId}";
    }
}
