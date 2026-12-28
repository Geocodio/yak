<?php

namespace App\Services;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\CIBuildFailure;
use App\Enums\TaskStatus;
use App\Jobs\HandleEndedFixJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\CiJobFailure;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\CiFailure\KnownCiFixes;
use App\Services\Teleport\ThreadOwnership;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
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

    private const string CONFLICT_OUTPUT = 'CI failed on the branch, and merging the default branch into it hit a merge conflict.';

    private const string NOT_REPEATED_OUTPUT = 'CI failed on the branch. The same checks pass on the default branch, the branch is up to date with it, and the failed jobs could not run again.';

    private const string FIX_ENDED_OUTPUT = 'CI failed on the branch. Yak waited for a fix of the same checks in another thread, and that fix ended without a merge.';

    private const array PASSING_CONCLUSIONS = ['success', 'skipped', 'neutral'];

    /** Time for the logs of all failed jobs together. A webhook job asks, and it must still have time to act on the answer. */
    private const int SECONDS_FOR_LOGS = 6;

    public function __construct(private readonly GitHubAppService $gitHub, private readonly TestFailureParser $testFailureParser, private readonly KnownCiFixes $knownFixes) {}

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
     * The default branch's failing checks that explain every failed check of a commit, so the branch caused none of them:
     * each failed test is failing on the default branch now, or, where a job names no test, the same job is failing there.
     * Null when anything is new, when nothing failed, and when it cannot be told.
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
            // The default branch passing a check now wins over an older record of its failure.
            $recorded = CiJobFailure::query()->unresolved()->where('repo', $repository->slug)->where('branch', $repository->default_branch)->get()
                ->reject(fn (CiJobFailure $failure): bool => in_array($failure->job_name, $onDefault['passing'], true));
            $logsEndAt = now()->addSeconds(self::SECONDS_FOR_LOGS);
            $shared = [];

            foreach ($failed as $check) {
                $causes = $this->sharedCauses($repository, $check, $onDefault, $recorded, $logsEndAt);

                if ($causes === null) {
                    return null;
                }

                array_push($shared, ...$causes);
            }

            return array_values(array_unique($shared));
        } catch (Throwable $e) {
            Log::channel('yak')->warning('Could not tell whether the failures are on the default branch too', ['repository' => $repository->slug, 'ref' => $ref, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The default branch's failing checks that explain one failed check, or null when it is new or cannot be explained.
     *
     * @param  array{id: int, name: string, isActionsJob: bool}  $check
     * @param  array{failing: list<string>, passing: list<string>}  $onDefault
     * @param  Collection<int, CiJobFailure>  $recorded
     * @return list<string>|null
     */
    private function sharedCauses(Repository $repository, array $check, array $onDefault, Collection $recorded, CarbonInterface $logsEndAt): ?array
    {
        $isSameJobFailing = ! in_array($check['name'], $onDefault['passing'], true)
            && (in_array($check['name'], $onDefault['failing'], true) || $recorded->contains('job_name', $check['name']));

        if (! $isSameJobFailing && $recorded->isEmpty()) {
            return null;
        }

        // A branch's own failures are not recorded, so its test names come from the log of the job. Only GitHub Actions has one.
        $tests = $check['isActionsJob'] ? $this->failingTests($repository, $check['id'], $logsEndAt) : [];

        if ($tests === []) {
            return $isSameJobFailing ? [$check['name']] : null;
        }

        if ($tests === null) {
            return null;
        }

        $causes = [];

        foreach ($tests as $test) {
            $failures = $recorded->filter(fn (CiJobFailure $failure): bool => in_array($test, $failure->test_names ?? [], true));
            $cause = $failures->firstWhere('job_name', $check['name']) ?? $failures->first();

            if ($cause === null) {
                return null;
            }

            $causes[] = $cause->job_name;
        }

        return $causes;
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
     * Updates every task and thread branch that waits on the repository and whose checks now pass on the default branch,
     * or whose awaited fix merged. A fix that ended without a merge sends the failure back to the branch that waited.
     * One whose update hits a merge conflict stops waiting and goes through the normal retry.
     */
    public function unparkReadyTasks(Repository $repository): void
    {
        $parked = YakTask::query()
            ->where('repo', $repository->slug)
            ->where('status', TaskStatus::AwaitingCi)
            ->whereNotNull('waiting_on_default_branch_at')
            ->whereNull('pr_merged_at')
            ->whereNull('pr_closed_at')
            ->get();
        $waiting = ThreadRepository::query()->where('repo', $repository->slug)->whereNotNull('waiting_on_default_branch_at')->get();

        if ($parked->isEmpty() && $waiting->isEmpty()) {
            return;
        }

        try {
            $passing = $this->checksOn($repository, $repository->default_branch)['passing'];
        } catch (Throwable $e) {
            Log::channel('yak')->warning('Could not read the checks that branches wait for', ['repository' => $repository->slug, 'error' => $e->getMessage()]);

            return;
        }

        $isReady = fn (YakTask|ThreadRepository $holder): bool => match ($this->knownFixes->awaitedState($holder)) {
            'under_way' => false,
            'merged', 'ended' => true,
            null => filled($holder->default_branch_wait_checks) && array_diff($holder->default_branch_wait_checks, $passing) === [],
        };

        foreach ($waiting->filter($isReady) as $row) {
            try {
                // Two green jobs can both find the branch ready.
                Cache::lock("default-branch-wait:{$row->id}", 60)->get(fn () => $this->updateWaitingThreadBranch($row->refresh(), $repository));
            } catch (Throwable $e) {
                Log::channel('yak')->warning('Could not update a thread branch that waits on the default branch', ['thread_repository_id' => $row->id, 'error' => $e->getMessage()]);
            }
        }

        foreach ($parked->filter($isReady) as $task) {
            try {
                Cache::lock("default-branch-wait:task:{$task->id}", 60)->get(fn () => $this->updateParkedTask($task->refresh(), $repository));
            } catch (Throwable $e) {
                Log::channel('yak')->warning('Could not unpark a task waiting on the default branch', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Updates the branch of a parked task, or checks it again when it has everything already. An error of GitHub leaves
     * the task parked, for the next look.
     */
    private function updateParkedTask(YakTask $task, Repository $repository): void
    {
        if (! $this->mayTouchBranch($task)) {
            return;
        }

        if ($this->knownFixes->awaitedState($task) === 'ended') {
            HandleEndedFixJob::dispatch($task);

            return;
        }

        $isBehind = $this->isBranchBehind($repository, (string) $task->branch_name);
        $result = $isBehind ? $this->syncBranch($task, $repository) : $this->repeatFailedJobs($repository, (string) $task->branch_name);

        if ($result === true) {
            // The branch has this head now, so another failure on it is no reason to update the branch again.
            $this->claimDefaultBranchHead($task, $repository);
            $this->resumeAwaitingCi($task);
        } elseif ($result === false) {
            $task->update(['waiting_on_default_branch_at' => null, 'default_branch_wait_checks' => null]);
            TaskLogger::info($task, 'Default branch passes now, but the branch could not be updated or checked again -- retrying');
            ProcessCIResultJob::dispatch($task, passed: false, output: $isBehind ? self::CONFLICT_OUTPUT : self::NOT_REPEATED_OUTPUT);
        }
    }

    /** Whether a turn of the thread runs now: its push would meet a branch that moved under it. */
    private function isBeingWorkedOn(?Thread $thread): bool
    {
        return $thread !== null && ThreadTurns::activeTurn($thread) !== null;
    }

    /**
     * Updates the branch of a thread repo that waits, or checks it again when it has everything already: the default
     * branch can pass on the same commit after a re-run. When neither works the failure goes back to the agent.
     */
    private function updateWaitingThreadBranch(ThreadRepository $row, Repository $repository): void
    {
        if (! $this->mayTouchBranch($row)) {
            return;
        }

        $branch = $this->branchOf($row);

        if ($this->knownFixes->awaitedState($row) === 'ended') {
            HandleEndedFixJob::dispatch($row);

            return;
        }

        $isBehind = $this->isBranchBehind($repository, $branch);
        $isPullRequest = $row->pull_request_number !== null;
        $response = $isBehind ? $this->mergeDefaultBranch((int) config('yak.channels.github.installation_id'), $repository, $branch, $row->pull_request_number) : null;

        if ($response?->successful() ?? $this->repeatFailedJobs($repository, $branch)) {
            $row->recordChecks('running');
        } elseif ($response === null || $this->isMergeConflict($response, $isPullRequest)) {
            $row->forceFill(['waiting_on_default_branch_at' => null, 'default_branch_wait_checks' => null])->save();
            RetryRepositoryCiJob::dispatch($row->id, $isBehind ? self::CONFLICT_OUTPUT : self::NOT_REPEATED_OUTPUT, $isBehind ? $repository->default_branch : null);
        }
    }

    /**
     * Looks at the failure here, because the fix that the branch waited for ended without a merge. The wait ends only
     * once GitHub gave the output, so an error leaves the branch waiting for the next look.
     */
    public function handleEndedFix(YakTask|ThreadRepository $holder): void
    {
        $repository = Repository::query()->where('slug', $holder->repo)->first();

        if ($repository === null || ! $this->isFixEnded($holder)) {
            return;
        }

        $checks = $holder instanceof YakTask ? $holder->thread?->primaryRepository?->ci_checks : $holder->ci_checks;
        $output = $this->endedFixOutput($repository, $this->branchOf($holder), $checks ?? []);
        $holder->refresh();

        // A push or a turn can start while GitHub answers.
        if (! $this->isFixEnded($holder)) {
            return;
        }

        if ($holder instanceof ThreadRepository) {
            app(RepositoryCiRetry::class)->handleResult($holder, false, $output, $holder->last_commit_sha);

            return;
        }

        $holder->update(['waiting_on_default_branch_at' => null, 'default_branch_wait_checks' => null]);
        TaskLogger::info($holder, 'The awaited fix ended without a merge -- looking at the failure here');
        ProcessCIResultJob::dispatch($holder, passed: false, output: $output);
    }

    /**
     * @phpstan-impure the answer changes while GitHub is read
     */
    private function isFixEnded(YakTask|ThreadRepository $holder): bool
    {
        return $this->mayTouchBranch($holder) && $this->knownFixes->awaitedState($holder) === 'ended';
    }

    /**
     * Whether the branch still waits and Yak may change it now. The branch of a closed thread, or of one on a person's
     * computer, is not Yak's to touch, and a running turn goes first.
     */
    private function mayTouchBranch(YakTask|ThreadRepository $holder): bool
    {
        if ($holder->waiting_on_default_branch_at === null) {
            return false;
        }

        if ($holder instanceof YakTask) {
            return $holder->status === TaskStatus::AwaitingCi && ! $this->isBeingWorkedOn($holder->thread);
        }

        $thread = Thread::query()->withoutGlobalScopes()->find($holder->thread_id);

        return ! $holder->hasEnded() && $this->branchOf($holder) !== '' && $thread?->isOpen() === true && app(ThreadOwnership::class)->yakMayRunTurns($thread) && ! $this->isBeingWorkedOn($thread);
    }

    private function branchOf(YakTask|ThreadRepository $holder): string
    {
        if ($holder instanceof YakTask) {
            return (string) $holder->branch_name;
        }

        return (string) (filled($holder->branch) ? $holder->branch : Thread::query()->withoutGlobalScopes()->find($holder->thread_id)?->branch);
    }

    /**
     * The failure as CI reported it, under the headings that name each check. The row keeps only the start of each output,
     * so GitHub is asked again, and the row answers when GitHub has none.
     *
     * @param  array<int, array{name: string, state: string, excerpt?: ?string, url?: ?string}>  $checks
     */
    private function endedFixOutput(Repository $repository, string $branch, array $checks): string
    {
        $output = $this->gitHub->getFailedCheckRunOutput((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $branch);

        if ($output !== null) {
            return self::FIX_ENDED_OUTPUT . "\n\n---\n\n{$output}";
        }

        $sections = array_map(
            fn (array $check): string => "## {$check['name']} (" . ($check['url'] ?? '') . ")\n\n" . ($check['excerpt'] ?? ''),
            array_filter($checks, fn (array $check): bool => $check['state'] === 'failing'),
        );

        return implode("\n\n---\n\n", [self::FIX_ENDED_OUTPUT, ...$sections]);
    }

    private function isBranchBehind(Repository $repository, string $branch): bool
    {
        return $this->gitHub->commitsBehind((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $repository->default_branch, $branch) > 0;
    }

    /**
     * Whether the failed jobs of the branch's newest commit run again. False only when GitHub refuses for good; when it
     * cannot be read or answers with an error, this throws, so nobody works on a failure that the branch did not cause.
     */
    private function repeatFailedJobs(Repository $repository, string $branch): bool
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $runs = $this->gitHub->latestCommitWorkflowRunsForBranch($installationId, $repository->github_full_name, $branch);
        $answers = array_map(
            fn (array $run): Response => $this->gitHub->rerunFailedJobsResponse($installationId, $repository->github_full_name, $run['id']),
            array_filter($runs, fn (array $run): bool => in_array($run['conclusion'] ?? null, ['failure', 'timed_out'], true)),
        );

        if (array_any($answers, fn (Response $answer): bool => $answer->successful()) || array_any($runs, GitHubAppService::isUnfinishedWorkflowRun(...))) {
            return true;
        }

        return array_all($answers, GitHubAppService::isLastingRefusal(...)) ? false : throw new RuntimeException('GitHub did not run the failed jobs again.');
    }

    /**
     * The failed tests that the log of a job names, or null when they cannot be told: no log, no time left, or a name
     * that Pest cut at the width of the terminal, which another test of that class can fit too.
     *
     * @return list<string>|null
     */
    private function failingTests(Repository $repository, int $jobId, CarbonInterface $logsEndAt): ?array
    {
        $secondsLeft = (int) now()->diffInSeconds($logsEndAt);
        $log = $secondsLeft < 1 ? null : $this->gitHub->getJobLogExcerpt((int) config('yak.channels.github.installation_id'), $repository->github_full_name, $jobId, GitHubAppService::FULL_LOG_LINES, timeoutSeconds: min(5, $secondsLeft));

        if ($log === null) {
            return null;
        }

        $tests = array_column($this->testFailureParser->parse($log), 'test');

        return array_all($tests, fn (string $test): bool => str_contains($test, ' > ') && ! str_contains($test, "\u{2026}"))
            ? array_values(array_unique(array_map(CIBuildFailure::normalizeTestName(...), $tests)))
            : null;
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
