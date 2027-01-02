<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\DefaultBranchCi;
use App\Services\Teleport\ThreadOwnership;
use App\Services\Threads\ThreadCiChecks;
use App\Services\Threads\ThreadTasks;
use App\Services\Threads\ThreadTurns;
use Throwable;

/**
 * "Sync with main" on the CI card: merges the base branch into the thread's branch on GitHub, which makes CI run again.
 * The page tells a conflict from another refusal by the reason `ci_sync_conflict`.
 */
class SyncThreadBranchJob extends ThreadActionJob
{
    public const KIND = 'ci.sync-branch';

    public const CONFLICT = 'ci_sync_conflict';

    public const REFUSED = 'ci_sync_refused';

    public function __construct(int $actionRunId, public readonly int $threadId)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'GitHub could not be reached. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $task = ThreadTasks::head($thread);
        $repository = $task === null ? null : Repository::query()->where('slug', $task->repo)->first();

        if (! $thread->isOpen() || $task?->branch_name === null || $repository === null || $task->pr_merged_at !== null || $task->pr_closed_at !== null || (int) config('yak.channels.github.installation_id') === 0) {
            throw self::refused('This thread has no branch to sync.');
        }

        // Their next push would meet a branch that moved under it.
        if (ThreadTurns::activeTurn($thread) !== null) {
            throw self::refused('Yak is working on this branch. Sync when it is done.');
        }

        if (! app(ThreadOwnership::class)->yakMayRunTurns($thread)) {
            throw self::refused('This thread is on a computer now, so sync the branch there.');
        }

        $baseBranch = ThreadCiChecks::baseBranch($task, $repository);
        $run->heartbeat("Merging {$baseBranch} into the branch");

        match (app(DefaultBranchCi::class)->syncBranch($task, $repository)) {
            true => ThreadCiChecks::markSynced($thread),
            null => throw self::refused('GitHub did not answer. Nothing changed.'),
            false => $this->refuseUnlessCurrent($task, $repository, $baseBranch),
        };

        ThreadCiChecks::sync($thread);
    }

    /**
     * GitHub gives a conflict and a branch that already has everything the same answer.
     */
    private function refuseUnlessCurrent(YakTask $task, Repository $repository, string $baseBranch): void
    {
        try {
            $behindBy = app(GitHubAppService::class)->commitsBehind((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $baseBranch, (string) $task->branch_name, isTimeBounded: true);
        } catch (Throwable) {
            throw self::refused('GitHub did not accept the sync. Nothing changed.');
        }

        if ($behindBy === 0) {
            return;
        }

        // GitHub reports the conflict of a pull request later; the request to fix it needs to know now.
        ThreadRepository::query()->where('thread_id', $task->thread_id)->where('repo', $task->repo)->first()
            ?->update(['pull_request_mergeable_state' => 'dirty']);

        throw self::refused("This branch conflicts with {$baseBranch}. Nothing changed.", self::CONFLICT);
    }

    private static function refused(string $message, string $reason = self::REFUSED): ThreadActionRefused
    {
        return new ThreadActionRefused($reason, $message, [], 422);
    }
}
