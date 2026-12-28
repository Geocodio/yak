<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AppService;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Decides whether a CI result is about the commit that a thread's branch has on GitHub now. A result of a replaced
 * commit says nothing about the branch, so nobody acts on it. The row keeps the answer itself (HasCommitChecks).
 */
class CommitChecks
{
    public function __construct(private readonly AppService $github) {}

    /**
     * A caller passes no commit only for an answer that Yak itself gives about the commit on the branch (a repository
     * without checks, the CI timeout); every result that comes from a CI system names its commit.
     *
     * A commit that Yak did not see before is the head when a person pushed it, or when GitHub merged the default branch
     * in. GitHub answers that, and a result that GitHub cannot confirm stays out: the CI timeout asks again later.
     */
    public function isAboutBranchHead(?ThreadRepository $row, ?string $commitSha): bool
    {
        if ($row === null || blank($commitSha) || $row->last_pushed_sha === null || $row->last_pushed_sha === $commitSha) {
            return true;
        }

        try {
            $head = $this->github->getBranchHeadSha((int) config('yak.channels.github.installation_id'), Repository::githubNameFor($row->repo), $this->branchOf($row));
        } catch (\Throwable $exception) {
            Log::channel('yak')->warning('Could not read the branch head for a CI result', ['thread_repository_id' => $row->id, 'error' => $exception->getMessage()]);

            return false;
        }

        if ($head !== $commitSha) {
            return false;
        }

        $row->forceFill(['last_pushed_sha' => $commitSha])->save();

        return true;
    }

    /**
     * What the other workflows of the commit say. GitHub reports each workflow in a check suite of its own, so one green
     * suite is not the answer for the commit; the last one is. The suite that just reported counts as done, because
     * GitHub's list can lag behind its event. `unknown` means that GitHub did not answer, or
     * answered about another commit.
     *
     * @param  int|null  $checkSuiteId  the suite that just reported; null reads every workflow of the commit
     * @return 'running'|'failed'|'passed'|'unknown'
     */
    public function otherWorkflows(Repository $repository, string $branch, string $commitSha, ?int $checkSuiteId): string
    {
        try {
            $runs = $this->github->latestCommitWorkflowRunsForBranch((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $branch, isTimeBounded: true);
        } catch (\Throwable $exception) {
            Log::channel('yak')->warning('Could not ask GitHub for the other workflows of a commit', ['repository_id' => $repository->id, 'error' => $exception->getMessage()]);

            return 'unknown';
        }

        $commitRuns = array_filter($runs, fn (array $run): bool => $run['head_sha'] === $commitSha);

        // GitHub lists the runs of the branch head. After a new push those are not the runs of this commit, and right
        // after it there are none. Only a suite that just reported can be missing because the list lags behind.
        if ($commitRuns === [] && ($runs !== [] || $checkSuiteId === null)) {
            return 'unknown';
        }

        $others = array_filter($commitRuns, fn (array $run): bool => $run['check_suite_id'] !== $checkSuiteId);
        // A newer run of the same workflow can cancel the older one, and then the newer one gives the answer.
        // The workflow id 0 stands for an unknown workflow.
        $isReplaced = fn (array $run): bool => $run['conclusion'] === 'cancelled' && $run['workflow_id'] !== 0
            && array_any($commitRuns, fn (array $newer): bool => $newer['workflow_id'] === $run['workflow_id'] && $newer['id'] > $run['id']);

        return match (true) {
            array_any($others, AppService::isUnfinishedWorkflowRun(...)) => 'running',
            array_any($others, fn (array $run): bool => ! in_array($run['conclusion'], AppService::PASSING_CONCLUSIONS, true) && ! $isReplaced($run)) => 'failed',
            default => 'passed',
        };
    }

    /**
     * The rows that wait for a result which no task waits for. A thread's primary repository belongs to its task while
     * the task is not finished.
     *
     * @return Collection<int, ThreadRepository>
     */
    public function waitingRows(): Collection
    {
        $openThreads = Thread::query()->withoutGlobalScopes()->where('status', ThreadStatus::Open->value)->select('id');
        $unfinished = [TaskStatus::Pending, TaskStatus::Running, TaskStatus::AwaitingCi, TaskStatus::Retrying, TaskStatus::AwaitingCoOwner];

        return ThreadRepository::query()
            ->where('ci_status', 'running')
            ->where(fn (Builder $query) => $query->whereNull('pull_request_state')->orWhere('pull_request_state', 'open'))
            ->whereIn('thread_id', $openThreads)
            ->where(fn (Builder $query) => $query->where('role', RepositoryRole::Changes)
                ->orWhere(fn (Builder $primary) => $primary->where('role', RepositoryRole::Primary)
                    ->whereNotIn('thread_id', YakTask::query()->whereNotNull('thread_id')->whereIn('status', $unfinished)->select('thread_id'))))
            ->get();
    }

    /**
     * Answers for the rows that waited too long: the result got lost on its way, or nothing checks the commit, because a
     * workflow can skip one that changes only documents. Without an answer the pull request, the test of all parts and
     * the message that all of it is ready would wait for ever.
     *
     * @return int the number of rows that got an answer
     */
    public function settleOverdue(): int
    {
        return $this->waitingRows()->filter(function (ThreadRepository $row): bool {
            try {
                return $this->settle($row);
            } catch (\Throwable $exception) {
                Log::channel('yak')->warning('Could not ask GitHub for the checks of a commit', ['thread_repository_id' => $row->id, 'error' => $exception->getMessage()]);

                return false;
            }
        })->count();
    }

    /**
     * Answers for a commit that GitHub shows no CI of any kind for. Only GitHub can say that a commit has no checks, and
     * it starts none on a pull request with conflicts. The CI timeout covers every commit this leaves waiting.
     */
    public function settleUnchecked(ThreadRepository $row): void
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $repository = Repository::query()->where('slug', $row->repo)->first();

        if ($installationId === 0 || $repository?->settings()->ciSystem() !== 'github_actions' || $row->pull_request_mergeable_state === 'dirty') {
            return;
        }

        try {
            $head = $this->github->findBranchHeadSha($installationId, $repository->github_full_name, $this->branchOf($row));

            if ($head === null || $head !== $row->last_pushed_sha) {
                return;
            }

            // A commit that skips CI holds unfinished work: no checks started because Yak asked for none.
            if ($this->github->commitSkipsCi($installationId, $repository->github_full_name, $head) || $this->github->commitHasCiActivity($installationId, $repository->github_full_name, $head)) {
                return;
            }
        } catch (\Throwable $exception) {
            Log::channel('yak')->warning('Could not ask GitHub whether checks started for a commit', ['thread_repository_id' => $row->id, 'error' => $exception->getMessage()]);

            return;
        }

        // A result or another push can arrive while GitHub answers, and that one counts.
        if ($row->refresh()->ci_status !== 'running' || $row->last_pushed_sha !== $head) {
            return;
        }

        Log::channel('yak')->info('No checks started for a commit, so nothing waits for them', ['thread_repository_id' => $row->id, 'commit_sha' => $head]);

        app(RepositoryCiRetry::class)->handleResult($row, true, null, $head);
    }

    /** The primary row of an older thread leaves its branch to the thread. */
    public function branchOf(ThreadRepository $row): string
    {
        return (string) (filled($row->branch) ? $row->branch : $row->thread?->branch);
    }

    private function settle(ThreadRepository $row): bool
    {
        $system = Repository::query()->where('slug', $row->repo)->first()?->settings()->ciSystem();
        $isOnGitHub = $system === 'github_actions';

        // Only GitHub can say that a commit has no checks; another system gets the longest wait instead.
        $minutes = (int) ($isOnGitHub ? config('yak.ci_timeout_minutes', 30) : config('yak.ci_max_wait_minutes', 180));

        if (($row->ci_started_at ?? $row->updated_at)?->gt(now()->subMinutes($minutes)) !== false) {
            return false;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $name = Repository::githubNameFor($row->repo);
        $runs = $isOnGitHub ? $this->github->latestCommitWorkflowRunsForBranch($installationId, $name, $this->branchOf($row)) : [];

        $unfinished = array_filter($runs, AppService::isUnfinishedWorkflowRun(...));

        if ($unfinished !== []) {
            $longestWait = max($minutes, (int) config('yak.ci_max_wait_minutes', 180));

            // The start of the run counts and not that of the row, because a workflow can start long after the push.
            if (array_any($unfinished, fn (array $run): bool => Carbon::parse($run['run_started_at'] ?? $row->ci_started_at)->gt(now()->subMinutes($longestWait)))) {
                return false;
            }

            app(RepositoryCiRetry::class)->handleNoResult($row, $longestWait);

            return true;
        }

        // GitHub starts no checks on a pull request with conflicts. They start with the commit that resolves them.
        if ($runs === [] && $isOnGitHub && $row->pull_request_mergeable_state === 'dirty') {
            return false;
        }

        // No answer is not a pass: only GitHub can say that a commit has no checks, and only for the commit on the branch.
        if ($runs === [] && $system !== 'none') {
            $head = $isOnGitHub ? $this->github->getBranchHeadSha($installationId, $name, $this->branchOf($row)) : null;

            if ($head === null || $head !== $row->last_pushed_sha) {
                app(RepositoryCiRetry::class)->handleNoResult($row, $minutes);

                return true;
            }
        }

        $commitSha = $runs[0]['head_sha'] ?? null;
        $hasPassed = array_all($runs, fn (array $run): bool => in_array($run['conclusion'], AppService::PASSING_CONCLUSIONS, true));

        Log::channel('yak')->info('Answered for checks that never reported', ['thread_repository_id' => $row->id, 'passed' => $hasPassed, 'runs' => count($runs)]);

        $output = $hasPassed || $commitSha === null ? null : $this->github->getFailedCheckRunOutput($installationId, $name, $commitSha);
        // The push cleared the checks of the row. Who fixes a failure is told from them, and the panel counts the passed ones.
        app(RepositoryCiRetry::class)->handleResult($row, $hasPassed, $output, $commitSha, $output === null ? null : CiCheckDetails::collect($this->github, $name, (string) $commitSha, $output));

        return true;
    }
}
