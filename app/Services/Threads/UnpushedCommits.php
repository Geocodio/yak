<?php

namespace App\Services\Threads;

use App\Enums\RepositoryRole;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Teleport\EnsurePushedBranch;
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
        try {
            if ((blank($thread->branch) || ThreadPublishGuard::holdsBack($thread)) && ThreadPublishGuard::requiresAcknowledgement($thread) && $this->pushedBranch->isWaitingForPrivatePublish($thread)) {
                $thread->forceFill([
                    'unpushed_commits_error' => 'These changes stay in the sandbox until you open the pull request.',
                    'unpushed_commits_attempts' => self::SWEEP_ATTEMPTS,
                    'unpushed_commits_at' => now(),
                ])->save();

                return;
            }

            $isPushed = $this->pushedBranch->pushPrimaryIfBehind($thread);
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('Could not push the thread branch', ['thread_id' => $thread->id, 'error' => $e->getMessage()]);

            $thread->forceFill([
                'unpushed_commits_error' => mb_substr(SecretRedactor::redact($e->getMessage()), 0, 500),
                'unpushed_commits_attempts' => min(255, $thread->unpushed_commits_attempts + 1),
                'unpushed_commits_at' => now(),
            ])->save();

            return;
        }

        // The pushed commit starts a new CI run, so an earlier result no longer describes the branch.
        if ($isPushed) {
            $thread->repositories()->where('role', RepositoryRole::Primary)->whereNotNull('ci_status')->get()->each(fn (ThreadRepository $row) => $row->forceFill(['ci_status' => 'running'])->save());
        }

        if ($thread->unpushed_commits_error !== null) {
            $thread->forceFill(['unpushed_commits_error' => null, 'unpushed_commits_attempts' => 0, 'unpushed_commits_at' => null])->save();
        }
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
                try {
                    $this->sandbox->holdAwake($thread, 300);

                    if ($this->sandbox->ensureAwake($thread)->ready) {
                        $this->push($thread->refresh());
                    }
                } catch (\Throwable $e) {
                    report($e);
                } finally {
                    $this->sandbox->releaseHold($thread);
                    $this->sandbox->pauseIfIdle($thread->refresh());
                }
            });
    }
}
