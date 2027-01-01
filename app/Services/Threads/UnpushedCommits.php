<?php

namespace App\Services\Threads;

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\GitOperations;
use App\Jobs\Threads\PublishHeldWorkJob;
use App\Models\Thread;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Pushes the commits a thread's turns left in its sandbox, and remembers on the thread when the push fails so the
 * sweep retries it and the thread shows a notice until the remote has the commits.
 */
class UnpushedCommits
{
    /** Failed pushes the sweep retries; the next turn's push tries again after that and starts the count anew. */
    public const SWEEP_ATTEMPTS = 6;

    private const SWEEP_BACKOFF_MINUTES = 5;

    public function __construct(private readonly EnsurePushedBranch $pushedBranch, private readonly ThreadSandbox $sandbox) {}

    /**
     * {@see push()} at the end of a turn, up to three times in all while the network fails. Only here: the sweep pushes
     * thread after thread, so a wait there would hold up every other thread. Each turn gets its own retries by the
     * sweep, also when those of an earlier one ran out.
     */
    public function pushAfterTurn(Thread $thread, bool $commitsLooseFiles = true): void
    {
        foreach ([2, 5, null] as $waitSeconds) {
            $thread->refresh()->forceFill(['unpushed_commits_attempts' => 0])->save();

            $this->push($thread, $commitsLooseFiles);

            if ($waitSeconds === null || ! GitOperations::isNetworkError((string) $thread->unpushed_commits_error)) {
                return;
            }

            Sleep::for($waitSeconds)->seconds();
        }
    }

    /**
     * Pushes the thread's branch when it is behind, and records the outcome. The sandbox must be awake. The files that a
     * held thread left uncommitted are committed, unless its turn was stopped halfway (`$commitsLooseFiles` false).
     */
    public function push(Thread $thread, bool $commitsLooseFiles = true): void
    {
        // A publish after the turn may have flagged a changes repository on another copy of the thread.
        $thread->refresh();

        $isHeld = ThreadPublishGuard::holdsBack($thread);

        // Held commits were never tried, so their first push counts as the first attempt.
        if ($thread->unpushed_commits_error === ThreadPublishGuard::HELD_MESSAGE) {
            $thread->unpushed_commits_attempts = 0;
        }

        // What an earlier push left behind counts no more; the gate or a failure below writes it again.
        $thread->unpushed_commits_error = null;

        try {
            $this->pushedBranch->pushPrimaryIfBehind($thread);
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('Could not push the thread branch', ['thread_id' => $thread->id, 'error' => $e->getMessage()]);

            $thread->forceFill([
                'unpushed_commits_error' => mb_substr(SecretRedactor::redact($e->getMessage()), 0, 500),
                'unpushed_commits_attempts' => min(255, $thread->unpushed_commits_attempts + 1),
                'unpushed_commits_at' => now(),
            ])->save();
        }

        // A turn on a task that had already ended publishes nothing itself, so its commits in the changes repositories go out
        // here. Its loose files stay: the turn may have failed or stopped for a question halfway.
        app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread, isRetry: ! $isHeld, commitsLooseFiles: $isHeld && $commitsLooseFiles);

        if ($thread->unpushed_commits_error === null && $thread->unpushed_commits_at !== null) {
            $thread->forceFill(['unpushed_commits_attempts' => 0, 'unpushed_commits_at' => null])->save();
        }
    }

    /**
     * Publishes what waited for the owner of a private thread once the owner agreed or opened the thread to the team. A
     * teleport is neither. The job runs once for each thread, so a lost one is found again here.
     */
    public function publishReleased(): void
    {
        Thread::query()->withoutGlobalScopes()
            ->where('status', ThreadStatus::Open->value)
            ->where('unpushed_commits_error', ThreadPublishGuard::HELD_MESSAGE)
            ->get()
            ->reject(fn (Thread $thread): bool => ThreadPublishGuard::waitsForOwner($thread))
            ->each(fn (Thread $thread) => PublishHeldWorkJob::dispatch($thread->id));
    }

    /**
     * Retries the flagged threads whose sandbox is running or paused, waking a paused one just for the push.
     */
    public function retryDue(): void
    {
        Thread::query()->withoutGlobalScopes()
            ->whereNotNull('unpushed_commits_error')
            ->where('unpushed_commits_attempts', '<', self::SWEEP_ATTEMPTS)
            ->where('unpushed_commits_at', '<=', now()->subMinutes(self::SWEEP_BACKOFF_MINUTES))
            ->whereIn('sandbox_state', [ThreadSandboxState::Running->value, ThreadSandboxState::Paused->value])
            ->whereNotNull('sandbox_container')
            ->get()
            ->each(function (Thread $thread): void {
                // A turn may have started while the sweep pushed the threads before this one.
                if (ThreadTurns::activeTurn($thread) !== null) {
                    return;
                }

                try {
                    $this->sandbox->holdAwake($thread, 300, 'unpushed-commits');

                    if ($this->sandbox->ensureAwake($thread)->ready) {
                        $this->push($thread);

                        app(OpenPullRequest::class)->openAfterRecoveredPush($thread);
                    }
                } catch (\Throwable $e) {
                    report($e);
                } finally {
                    $this->sandbox->releaseHold($thread, 'unpushed-commits');
                    // A server that went silent refuses the pause, and the other threads still need their turn.
                    rescue(fn () => $this->sandbox->pauseIfIdle($thread->refresh()));
                }
            });
    }
}
