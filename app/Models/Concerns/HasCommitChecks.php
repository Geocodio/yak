<?php

namespace App\Models\Concerns;

use App\DataTransferObjects\RepositorySettings;
use App\Jobs\Threads\CheckCommitChecksStartedJob;
use App\Models\Thread;
use App\Services\RepositoryConfig;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * What is known about the checks of the one commit that GitHub has on the branch. `last_pushed_sha` is that commit,
 * `last_commit_sha` the commit the checks judged last, and `ci_status` the answer for the branch now: `running` while
 * nobody knows yet, null when the repository has no checks or when its checks never answered. `ci_finished_at` beside a
 * null answer is the moment Yak stopped waiting for one.
 *
 * The answer belongs to the commit. Another commit on the branch makes it unknown again, whoever pushed it, so nothing
 * that records a push has to think of the checks. The plan board draws the checks from the two times.
 */
trait HasCommitChecks
{
    protected static function bootHasCommitChecks(): void
    {
        // A wait on the default branch belongs to the answer it came with, whoever records the next one.
        static::saving(function (self $row): void {
            if ($row->waiting_on_default_branch_at !== null && ! $row->isDirty('waiting_on_default_branch_at') && $row->isDirty(['ci_status', 'last_commit_sha', 'last_pushed_sha'])) {
                $row->forceFill(['waiting_on_default_branch_at' => null, 'default_branch_wait_checks' => null]);
            }
        });

        static::saving(function (self $row): void {
            $isOtherCommit = $row->exists && $row->last_pushed_sha !== null && $row->isDirty('last_pushed_sha') && ! $row->isDirty('ci_status');

            // Fast checks can judge a commit before its push is recorded.
            if ($isOtherCommit && $row->last_pushed_sha !== $row->last_commit_sha) {
                $hasChecks = $row->hasChecks();
                $row->forceFill([
                    'ci_status' => $hasChecks ? 'running' : null,
                    'ci_checks' => null,
                    'ci_started_at' => $hasChecks ? now() : null,
                    'ci_finished_at' => null,
                ]);

                return;
            }

            if (! $row->isDirty('ci_status')) {
                return;
            }

            if ($row->ci_status === 'running') {
                $row->forceFill(['ci_started_at' => now(), 'ci_finished_at' => null]);
            } elseif (in_array($row->ci_status, ['passing', 'failing'], true) && $row->ci_started_at !== null) {
                $row->forceFill(['ci_finished_at' => now()]);
            }
        });

        static::saved(function (self $row): void {
            if ($row->ci_status === 'running' && $row->last_pushed_sha !== null && $row->wasChanged(['ci_started_at', 'last_pushed_sha'])) {
                CheckCommitChecksStartedJob::dispatch($row->id, $row->last_pushed_sha)->afterCommit();
            }
        });
    }

    /**
     * Keeps the commit that GitHub has on the branch now. A row with such a commit waits for a pull request, so the row
     * of a sub-thread whose parent takes its branch in gets none. The sandbox of the thread has the commit too, so its
     * work is saved up to there.
     */
    public function recordPush(Thread $thread, string $commitSha): void
    {
        if ($commitSha === '') {
            return;
        }

        if ($this->isTakenInByParent($thread)) {
            self::recordSavedWork($thread->id, now());

            return;
        }

        $this->leaveEndedPullRequest($thread, $commitSha);
        // GitHub can name the commit before Yak hears of the push, with a CI result or on the pull request. It came then.
        $cameAt = match (true) {
            $this->last_pushed_sha !== $commitSha => now(),
            $this->pull_request_head_sha === $commitSha => $this->ci_started_at ?? $this->pull_request_head_moved_at,
            default => $this->ci_started_at,
        };
        $this->forceFill(['last_pushed_sha' => $commitSha])->save();

        if ($cameAt !== null) {
            self::recordSavedWork($thread->id, $cameAt);
        }
    }

    private function isTakenInByParent(Thread $thread): bool
    {
        return $this->isPrimary() && $thread->isChild() && ! $thread->opens_pull_request;
    }

    /** Takes a pull request that ended without this commit off the row of an open thread. The caller saves the row. */
    public function leaveEndedPullRequest(Thread $thread, string $commitSha): void
    {
        if (! $this->isTakenInByParent($thread) && $thread->isOpen() && $this->hasEnded() && ! $this->endedWith($commitSha)) {
            $this->leavePullRequest();
        }
    }

    /**
     * The thread names this time when its server is lost, as the state that a new sandbox starts from. A commit that
     * somebody else pushed changes the row too, but saves nothing of the sandbox.
     */
    private static function recordSavedWork(int $threadId, CarbonInterface $savedAt): void
    {
        Thread::query()->withoutGlobalScopes()->whereKey($threadId)
            ->where(fn (Builder $query) => $query->whereNull('work_saved_at')->orWhere('work_saved_at', '<', $savedAt))
            ->update(['work_saved_at' => $savedAt]);
    }

    /**
     * @param  'running'|'passing'|'failing'  $status
     * @param  string|null  $commitSha  the commit the answer is about; null when the CI system does not say, which means the one on the branch
     */
    public function recordChecks(string $status, ?string $commitSha = null): void
    {
        $this->forceFill([
            'ci_status' => $status,
            'last_commit_sha' => $status === 'running' ? $this->last_commit_sha : ($commitSha ?? $this->last_pushed_sha),
        ])->save();
    }

    /**
     * The commit on the branch has no final answer after all. No new commit came, so the start of the checks stays:
     * `receivedCommitSince` reads it as the moment the commit came to the branch.
     */
    public function reopenChecks(): void
    {
        $startedAt = $this->ci_started_at;

        $this->recordChecks('running');
        $this->forceFill(['ci_started_at' => $startedAt])->saveQuietly();
    }

    /** Whether the commit on the branch passed its checks, or never gets any. */
    public function hasGreenChecks(): bool
    {
        return $this->ci_status === 'passing' || ($this->ci_status === null && ! $this->hasChecks());
    }

    /** Whether the repository has checks and they never answered for the commit on the branch: it is not green, and nobody waits for it. */
    public function hasUnansweredChecks(): bool
    {
        return $this->ci_status === null && $this->ci_finished_at !== null && $this->hasChecks();
    }

    /**
     * Reads what `hasUnansweredChecks` asks the repositories in two queries for a whole list, and in none when Yak waits for no answer in vain.
     *
     * @param  iterable<array-key, self>  $rows
     */
    public static function loadChecksSettings(iterable $rows): void
    {
        (new EloquentCollection($rows))->whereNull('ci_status')->whereNotNull('ci_finished_at')->loadMissing('repository.configFiles');
    }

    /** Whether the CI passed after the given moment, which answers a failure of that moment. */
    public function passedChecksSince(?CarbonInterface $moment): bool
    {
        return $moment !== null && $this->ci_status === 'passing' && $this->ci_finished_at?->greaterThan($moment) === true;
    }

    /**
     * Whether this commit came to the branch after the given moment. The work of a sub-thread is pushed when its turn
     * ends, before the after-turn work compares the sandbox with GitHub.
     */
    public function receivedCommitSince(string $commitSha, ?CarbonInterface $moment): bool
    {
        return $moment !== null && $commitSha !== '' && $commitSha === $this->last_pushed_sha && $this->ci_started_at?->getTimestamp() >= $moment->getTimestamp();
    }

    private function hasChecks(): bool
    {
        // Only a list keeps the repository on its rows, so a row that lives longer sees a change of the settings.
        $repository = $this->relationLoaded('repository') ? $this->repository : $this->repository()->first();

        return $repository === null || (new RepositorySettings($repository, app(RepositoryConfig::class)->fromStorage($repository)))->ciSystem() !== 'none';
    }
}
