<?php

namespace App\Services\Threads;

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Jobs\Threads\PublishHeldWorkJob;
use App\Models\Thread;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Log;

/**
 * Pushes the commits a thread's turns left in its sandbox, and remembers on the thread when the push fails so the
 * sweep retries it and the thread shows a notice until the remote has the commits.
 */
class UnpushedCommits
{
    /** Failed pushes the sweep retries; the next turn's push still tries again after that. */
    public const SWEEP_ATTEMPTS = 6;

    private const SWEEP_BACKOFF_MINUTES = 5;

    public function __construct(private readonly EnsurePushedBranch $pushedBranch, private readonly ThreadSandbox $sandbox) {}

    /**
     * Pushes the thread's branch when it is behind, and records the outcome. The sandbox must be awake.
     */
    public function push(Thread $thread): void
    {
        // A publish after the turn may have flagged a changes repository on another copy of the thread.
        $thread->refresh();
        $retriesChangesRepositories = $thread->unpushed_commits_error !== null && $thread->unpushed_commits_error !== ThreadPublishGuard::HELD_MESSAGE;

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

        if (ThreadPublishGuard::holdsBack($thread)) {
            app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);
        } elseif ($retriesChangesRepositories) {
            app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread, isRetry: true);
        }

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
            ->reject(fn (Thread $thread): bool => ThreadTurns::activeTurn($thread) !== null)
            ->each(function (Thread $thread): void {
                try {
                    $this->sandbox->holdAwake($thread, 300, 'unpushed-commits');

                    if ($this->sandbox->ensureAwake($thread)->ready) {
                        $this->push($thread);

                        // A flagged push kept the pull request from opening after the turn.
                        if ($thread->unpushed_commits_error === null && (! $thread->isChild() || $thread->opens_pull_request)) {
                            app(OpenPullRequest::class)->openAfterTurn($thread);
                        }
                    }
                } catch (\Throwable $e) {
                    report($e);
                } finally {
                    $this->sandbox->releaseHold($thread, 'unpushed-commits');
                    $this->sandbox->pauseIfIdle($thread->refresh());
                }
            });
    }
}
