<?php

namespace App\Services;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\CIBuildFailure;
use App\Enums\TaskStatus;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\CiJobFailure;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * How a task branch's failing checks relate to the same checks on the default
 * branch, and how a branch gets updated from the default branch.
 */
class DefaultBranchCi
{
    /** How long a task waits for the default branch before giving up. */
    public const int WAIT_LIMIT_HOURS = 24;

    public const string RESYNCED_LOG_MESSAGE = 'Branch updated from the default branch, waiting for CI';

    private const array PASSING_CONCLUSIONS = ['success', 'skipped', 'neutral'];

    /** Enough lines of a job log to hold every failed test of a run. */
    private const int LOG_LINES = 5000;

    /** Logs are read inside short jobs, so a commit with more failed checks than this is not compared by test. */
    private const int MOST_LOGS = 4;

    public function __construct(private readonly GitHubAppService $gitHub, private readonly TestFailureParser $testFailureParser) {}

    /**
     * The names of the checks failing and passing on a ref (a branch name or commit sha). Checks that
     * have not finished are in neither list. Throws when GitHub cannot be read.
     *
     * @return array{failing: list<string>, passing: list<string>}
     */
    public function checksOn(Repository $repository, string $ref, bool $isTimeBounded = false): array
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $failing = [];
        $passing = [];

        foreach ($this->gitHub->getCheckRunSummaries($installationId, $repository->github_full_name, $ref, $isTimeBounded) as $check) {
            if ($check['conclusion'] === null) {
                continue;
            }

            if (in_array($check['conclusion'], self::PASSING_CONCLUSIONS, true)) {
                $passing[] = $check['name'];
            } else {
                $failing[] = $check['name'];
            }
        }

        return ['failing' => array_values(array_unique($failing)), 'passing' => array_values(array_unique($passing))];
    }

    /**
     * The branch's failing checks next to the default branch's. Throws when GitHub cannot be read.
     *
     * @return array{branchFailing: list<string>, defaultFailing: list<string>, defaultPassing: list<string>, defaultHasChecks: bool}
     */
    public function compare(Repository $repository, string $branch, bool $isTimeBounded = false): array
    {
        $onBranch = $this->checksOn($repository, $branch, $isTimeBounded);
        $onDefault = $this->checksOn($repository, $repository->default_branch, $isTimeBounded);

        return [
            'branchFailing' => $onBranch['failing'],
            'defaultFailing' => $onDefault['failing'],
            'defaultPassing' => $onDefault['passing'],
            'defaultHasChecks' => $onDefault['failing'] !== [] || $onDefault['passing'] !== [],
        ];
    }

    /**
     * The checks of the default branch that hold the failures of a commit, when the branch caused none of them: every
     * failed test is failing there now, or, where no test is named, the same job is failing there. These are what to wait
     * for, and a split run can name them differently from the branch's. Null when anything is new, when nothing failed,
     * and when it cannot be told.
     *
     * @return list<string>|null
     */
    public function failuresSharedWithDefaultBranch(Repository $repository, string $ref): ?array
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId === 0) {
            return null;
        }

        try {
            $failed = array_values(array_filter(
                $this->gitHub->getCheckRunSummaries($installationId, $repository->github_full_name, $ref, isTimeBounded: true),
                fn (array $check): bool => $check['conclusion'] !== null && ! in_array($check['conclusion'], self::PASSING_CONCLUSIONS, true),
            ));

            if ($failed === []) {
                return null;
            }

            $onDefault = $this->checksOn($repository, $repository->default_branch, isTimeBounded: true);
            // The default branch passing a job now wins over an older record of it.
            $recorded = CiJobFailure::query()->unresolved()->where('repo', $repository->slug)->where('branch', $repository->default_branch)->get()
                ->reject(fn (CiJobFailure $failure): bool => in_array($failure->job_name, $onDefault['passing'], true));
            $failingTests = $recorded->flatMap(fn (CiJobFailure $failure): array => $failure->test_names ?? [])->all();

            if ($failingTests !== [] && count($failed) > self::MOST_LOGS) {
                return null;
            }

            $holders = [];

            foreach ($failed as $check) {
                // A branch's own failures are not recorded, so its test names come from the log of the job.
                $tests = $failingTests === [] ? [] : $this->failingTests($repository, $check['id']);
                // A test is the same test in whichever job of a split run it lands.
                $isShared = $tests !== []
                    ? array_diff($tests, $failingTests) === []
                    : in_array($check['name'], $onDefault['failing'], true) || $recorded->contains('job_name', $check['name']);

                if (! $isShared) {
                    return null;
                }

                array_push($holders, ...($tests !== []
                    ? $recorded->filter(fn (CiJobFailure $failure): bool => array_intersect($failure->test_names ?? [], $tests) !== [])->pluck('job_name')->all()
                    : [$check['name']]));
            }

            return array_values(array_unique($holders));
        } catch (Throwable $e) {
            Log::channel('yak')->warning('Could not tell whether the failures are on the default branch too', ['repository' => $repository->slug, 'ref' => $ref, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Whether every check that failed on the branch head also failed on the default branch head. False when
     * nothing failed on the branch or either side cannot be read.
     */
    public function failingChecksAlsoFailOnDefaultBranch(YakTask $task, Repository $repository): bool
    {
        if ((int) config('yak.channels.github.installation_id') === 0 || $task->branch_name === null) {
            return false;
        }

        try {
            $comparison = $this->compare($repository, $task->branch_name);

            return $comparison['branchFailing'] !== [] && array_diff($comparison['branchFailing'], $comparison['defaultFailing']) === [];
        } catch (Throwable $e) {
            Log::channel('yak')->warning('Could not compare failing checks with the default branch', ['task_id' => $task->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Whether the branch's failures most likely come from a stale base: it is behind a default branch that passed,
     * and nowhere failed, each check failing on the branch. A check the default branch never ran or still runs
     * says nothing. False once the holder of the branch has used up
     * its one update for the default branch head, and when GitHub cannot say.
     * The reads are time bounded: a webhook job asks, and it must still have time to re-run.
     */
    public function isFailureFromStaleBase(Repository $repository, string $branch, YakTask|ThreadRepository $holder): bool
    {
        try {
            $comparison = $this->compare($repository, $branch, isTimeBounded: true);

            return array_diff($comparison['branchFailing'], $comparison['defaultPassing']) === []
                && $this->isNewFailureOnStaleBranch($repository, $branch, $comparison, isTimeBounded: true)
                && $this->isDefaultBranchHeadUnclaimed($repository, $holder);
        } catch (Throwable $e) {
            Log::channel('yak')->warning('Could not tell whether the branch failures come from a stale base', ['repository' => $repository->slug, 'branch' => $branch, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Whether the default branch head already passed every named check.
     *
     * @param  list<string>  $checks
     */
    public function defaultBranchPasses(Repository $repository, array $checks): bool
    {
        $onDefault = $this->checksOn($repository, $repository->default_branch);

        return $checks !== [] && array_diff($checks, $onDefault['passing']) === [];
    }

    /**
     * Whether the task's branch is behind the default branch. False when GitHub cannot say.
     */
    public function isBehindDefaultBranch(YakTask $task, Repository $repository): bool
    {
        try {
            return $task->branch_name !== null && $this->gitHub->commitsBehind(
                (int) config('yak.channels.github.installation_id'),
                $repository->github_full_name,
                $repository->default_branch,
                $task->branch_name,
            ) > 0;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Records the default branch head the task syncs from, so one head is never synced twice.
     * Returns that head, or null when it was already synced or cannot be read.
     */
    public function claimDefaultBranchHead(YakTask $task, Repository $repository): ?string
    {
        try {
            $sha = $this->gitHub->getBranchHeadSha((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $repository->default_branch);
        } catch (Throwable) {
            return null;
        }

        if ($sha === null) {
            return null;
        }

        // A conditional update, so one default branch head is claimed by one caller even when green jobs race.
        $claimed = YakTask::query()
            ->whereKey($task->id)
            ->where(fn ($query) => $query->whereNull('default_branch_synced_sha')->orWhere('default_branch_synced_sha', '!=', $sha))
            ->update(['default_branch_synced_sha' => $sha]);

        if ($claimed === 0) {
            return null;
        }

        $task->default_branch_synced_sha = $sha;
        $task->syncOriginalAttribute('default_branch_synced_sha');

        return $sha;
    }

    /**
     * Merges the default branch into the task's branch: through the pull request when one exists, directly otherwise.
     *
     * @return bool|null true when the branch was updated or already current, false on a merge conflict, null when GitHub failed
     */
    public function syncBranch(YakTask $task, Repository $repository): ?bool
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $prNumber = $task->pullRequestNumber();

        try {
            $response = $this->mergeDefaultBranch($installationId, $repository, (string) $task->branch_name, $prNumber);
        } catch (Throwable $e) {
            TaskLogger::warning($task, 'Could not update the branch from the default branch', ['error' => $e->getMessage()]);

            return null;
        }

        if ($response->successful()) {
            TaskLogger::info($task, 'Updated the branch from the default branch', ['branch' => $task->branch_name, 'default_branch' => $repository->default_branch]);

            return true;
        }

        return $this->isMergeConflict($response, $prNumber !== null) ? false : null;
    }

    /**
     * Merges the default branch into a thread repo's branch when the branch is behind it and none of the
     * checks failing on the branch fail on the default branch: the failure most likely comes from the stale
     * base, so updating the branch costs no agent turn. Each default branch head is tried once per repo row.
     *
     * @return bool|null true when the branch was updated, false on a merge conflict, null when it was not tried or GitHub failed
     */
    public function syncStaleThreadBranch(ThreadRepository $row, Repository $repository): ?bool
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $branch = (string) $row->branch;

        if ($installationId === 0 || $branch === '') {
            return null;
        }

        try {
            $comparison = $this->compare($repository, $branch);

            if (! $this->isNewFailureOnStaleBranch($repository, $branch, $comparison)) {
                return null;
            }

            $head = $this->gitHub->getBranchHeadSha($installationId, $repository->github_full_name, $repository->default_branch);

            if ($head === null || ! Cache::add($this->threadSyncKey($row, $head), true, now()->addWeek())) {
                return null;
            }

            $response = $this->mergeDefaultBranch($installationId, $repository, $branch, $row->pull_request_number);
        } catch (Throwable $e) {
            Log::channel('yak')->warning('Could not update a thread branch from the default branch', ['thread_repository_id' => $row->id, 'error' => $e->getMessage()]);

            return null;
        }

        if ($response->successful()) {
            Log::channel('yak')->info('Updated a thread branch from the default branch', ['thread_repository_id' => $row->id, 'branch' => $branch, 'default_branch' => $repository->default_branch]);

            return true;
        }

        return $this->isMergeConflict($response, $row->pull_request_number !== null) ? false : null;
    }

    /**
     * Back to waiting for CI on the updated branch. The log line restarts yak:timeout-ci's wait clock.
     */
    public function resumeAwaitingCi(YakTask $task): void
    {
        if ($task->status !== TaskStatus::AwaitingCi) {
            $task->update(['status' => TaskStatus::AwaitingCi]);
        }

        $task->update(['waiting_on_default_branch_at' => null, 'default_branch_wait_checks' => null]);

        TaskLogger::info($task, self::RESYNCED_LOG_MESSAGE);
    }

    /**
     * Updates every task parked on the repository whose checks now pass on the default branch. A task
     * whose update hits a merge conflict leaves the park and goes through the normal retry.
     */
    public function unparkReadyTasks(Repository $repository): void
    {
        $this->unparkReadyThreadBranches($repository);

        $parked = YakTask::query()
            ->where('repo', $repository->slug)
            ->where('status', TaskStatus::AwaitingCi)
            ->whereNotNull('waiting_on_default_branch_at')
            ->whereNull('pr_merged_at')
            ->whereNull('pr_closed_at')
            ->get();

        foreach ($parked as $task) {
            try {
                if (! $this->defaultBranchPasses($repository, (array) $task->default_branch_wait_checks)) {
                    continue;
                }

                if ($this->claimDefaultBranchHead($task, $repository) === null) {
                    continue;
                }

                if ($this->isUpToDate($repository, (string) $task->branch_name)) {
                    if ($this->rerunFailedJobs($repository, (string) $task->branch_name)) {
                        $this->resumeAwaitingCi($task);
                    }

                    continue;
                }

                $result = $this->syncBranch($task, $repository);

                if ($result === true) {
                    $this->resumeAwaitingCi($task);
                } elseif ($result === false) {
                    $task->update(['waiting_on_default_branch_at' => null, 'default_branch_wait_checks' => null]);
                    TaskLogger::info($task, 'Default branch passes now, but updating the branch hit a merge conflict -- retrying');
                    ProcessCIResultJob::dispatch($task, passed: false, output: 'CI failed on the branch, and merging the default branch into it hit a merge conflict.');
                }
            } catch (Throwable $e) {
                Log::channel('yak')->warning('Could not unpark a task waiting on the default branch', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * The failed tests that the log of a job names. Empty when it is no GitHub Actions job or names none.
     *
     * @return list<string>
     */
    private function failingTests(Repository $repository, int $jobId): array
    {
        $log = $this->gitHub->getJobLogExcerpt((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $jobId, self::LOG_LINES, timeoutSeconds: 5);

        return $log === null ? [] : array_values(array_unique(array_map(
            fn (array $failure): string => CIBuildFailure::normalizeTestName($failure['test']),
            $this->testFailureParser->parse($log),
        )));
    }

    /** Whether the branch holds everything the default branch has, so there is nothing to merge into it. */
    private function isUpToDate(Repository $repository, string $branch): bool
    {
        return $this->gitHub->commitsBehind((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $repository->default_branch, $branch) === 0;
    }

    /** Runs the failed jobs of the branch head again. False when none could be started. */
    private function rerunFailedJobs(Repository $repository, string $branch): bool
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $head = $this->gitHub->getBranchHeadSha($installationId, $repository->github_full_name, $branch);
        $isStarted = false;

        foreach ($head === null ? [] : $this->gitHub->listWorkflowRunsForCommit($installationId, $repository->github_full_name, $head) as $run) {
            if ($run['status'] === 'completed' && in_array($run['conclusion'], ['failure', 'timed_out', 'cancelled'], true)) {
                $isStarted = $this->gitHub->rerunFailedJobs($installationId, $repository->github_full_name, (int) $run['id']) || $isStarted;
            }
        }

        return $isStarted;
    }

    /**
     * Updates the thread repos that wait on the default branch once it passes their checks. On a merge conflict the
     * failure goes back to the agent.
     */
    private function unparkReadyThreadBranches(Repository $repository): void
    {
        $waiting = ThreadRepository::query()->where('repo', $repository->slug)->whereNotNull('default_branch_wait_checks')
            ->where('ci_status', 'failing')->where(fn ($query) => $query->whereNull('pull_request_state')->orWhere('pull_request_state', 'open'))->get();

        foreach ($waiting as $row) {
            try {
                if (! $this->defaultBranchPasses($repository, (array) $row->default_branch_wait_checks)) {
                    continue;
                }

                $installationId = (int) config('yak.channels.github.installation_id');
                $head = $this->gitHub->getBranchHeadSha($installationId, $repository->github_full_name, $repository->default_branch);

                // Several jobs can turn green at once, and each default branch head is acted on once.
                if ($head === null || ! Cache::add($this->threadSyncKey($row, $head), true, now()->addWeek())) {
                    continue;
                }

                if ($this->isUpToDate($repository, (string) $row->branch)) {
                    if ($this->rerunFailedJobs($repository, (string) $row->branch)) {
                        $row->forceFill(['default_branch_wait_checks' => null])->recordChecks('running');
                    }

                    continue;
                }

                $response = $this->mergeDefaultBranch($installationId, $repository, (string) $row->branch, $row->pull_request_number);

                if ($response->successful()) {
                    $row->forceFill(['default_branch_wait_checks' => null])->recordChecks('running');
                } elseif ($this->isMergeConflict($response, $row->pull_request_number !== null)) {
                    $row->forceFill(['default_branch_wait_checks' => null])->save();
                    RetryRepositoryCiJob::dispatch($row->id, 'CI failed on the branch, and merging the default branch into it hit a merge conflict.', $repository->default_branch);
                }
            } catch (Throwable $e) {
                Log::channel('yak')->warning('Could not update a thread branch that waits on the default branch', ['thread_repository_id' => $row->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Whether the branch is behind a default branch that has checks and fails none of those failing on the branch.
     *
     * @param  array{branchFailing: list<string>, defaultFailing: list<string>, defaultHasChecks: bool}  $comparison
     */
    private function isNewFailureOnStaleBranch(Repository $repository, string $branch, array $comparison, bool $isTimeBounded = false): bool
    {
        return $comparison['branchFailing'] !== []
            && $comparison['defaultHasChecks']
            && array_intersect($comparison['branchFailing'], $comparison['defaultFailing']) === []
            && $this->gitHub->commitsBehind((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $repository->default_branch, $branch, $isTimeBounded) > 0;
    }

    private function isDefaultBranchHeadUnclaimed(Repository $repository, YakTask|ThreadRepository $holder): bool
    {
        $head = $this->gitHub->getBranchHeadSha((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $repository->default_branch, isTimeBounded: true);

        if ($head === null) {
            return false;
        }

        return $holder instanceof YakTask
            ? $holder->default_branch_synced_sha !== $head
            : ! Cache::has($this->threadSyncKey($holder, $head));
    }

    private function threadSyncKey(ThreadRepository $row, string $head): string
    {
        return "default-branch-sync:{$row->id}:{$head}";
    }

    /**
     * Merges the default branch into a branch: through the pull request when one exists, directly otherwise.
     */
    private function mergeDefaultBranch(int $installationId, Repository $repository, string $branch, ?int $prNumber): Response
    {
        return $prNumber !== null
            ? $this->gitHub->updatePullRequestBranchResponse($installationId, $repository->github_full_name, $prNumber)
            : $this->gitHub->mergeBranchResponse($installationId, $repository->github_full_name, $branch, $repository->default_branch);
    }

    private function isMergeConflict(Response $response, bool $isPullRequest): bool
    {
        return $response->status() === ($isPullRequest ? 422 : 409);
    }
}
