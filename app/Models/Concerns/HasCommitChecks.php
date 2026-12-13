<?php

namespace App\Models\Concerns;

use App\Models\Repository;
use App\Models\Thread;
use Carbon\CarbonInterface;

/**
 * What is known about the checks of the one commit that GitHub has on the branch. `last_pushed_sha` is that commit,
 * `last_commit_sha` the commit the checks judged last, and `ci_status` the answer for the branch now: `running` while
 * nobody knows yet, null when the repository has no checks.
 *
 * The answer belongs to the commit. Another commit on the branch makes it unknown again, whoever pushed it, so nothing
 * that records a push has to think of the checks. The plan board draws the checks from the two times.
 */
trait HasCommitChecks
{
    protected static function bootHasCommitChecks(): void
    {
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
    }

    /**
     * Keeps the commit that GitHub has on the branch now. A row with such a commit waits for a pull request, so the row
     * of a sub-thread whose parent takes its branch in gets none.
     */
    public function recordPush(Thread $thread, string $commitSha): void
    {
        if ($commitSha === '' || ($this->isPrimary() && $thread->isChild() && ! $thread->opens_pull_request)) {
            return;
        }

        if ($thread->isOpen() && $this->hasEnded() && ! $this->endedWith($commitSha)) {
            $this->leavePullRequest();
        }

        $this->forceFill(['last_pushed_sha' => $commitSha])->save();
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

    /** Whether the commit on the branch passed its checks, or never gets any. */
    public function hasGreenChecks(): bool
    {
        return $this->ci_status === 'passing' || ($this->ci_status === null && ! $this->hasChecks());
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
        return Repository::query()->where('slug', $this->repo)->first()?->settings()->ciSystem() !== 'none';
    }
}
