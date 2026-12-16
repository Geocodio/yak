<?php

namespace App\Console\Commands;

use App\Actions\RecordPullRequestOutcome;
use App\Channels\GitHub\AppService;
use App\Enums\TaskMode;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\PullRequestFacts;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ask GitHub about every Yak-opened PR that is still recorded as open.
 * A missed `pull_request.closed` webhook otherwise leaves a task looking
 * open forever, which skews merge rate and blocks follow-ups. While the
 * PR is open the command also refreshes the count of commits humans
 * pushed to the branch, the clearest "first pass wasn't enough" signal.
 */
#[Signature('yak:reconcile-pr-state {--limit=200 : Max PRs to check per run} {--min-age-minutes=30 : Skip PRs checked more recently than this}')]
#[Description('Backfill merged/closed state and human commit counts for Yak-opened PRs')]
class ReconcilePullRequestStateCommand extends Command
{
    public function handle(AppService $github, RecordPullRequestOutcome $outcome, PullRequestFacts $facts): int
    {
        if (! (bool) config('yak.telemetry.reconcile_pr_state', true)) {
            return self::SUCCESS;
        }

        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId === 0) {
            $this->components->info('GitHub App not configured — nothing to reconcile.');

            return self::SUCCESS;
        }

        $limit = (int) $this->option('limit');
        $minAge = (int) $this->option('min-age-minutes');

        // One row per PR: the task that opened it. Review tasks share the
        // human author's PR URL and carry no branch of Yak's own.
        $tasks = YakTask::query()
            ->whereNotNull('pr_url')
            ->whereNotNull('pr_number')
            ->whereNull('pr_merged_at')
            ->whereNull('pr_closed_at')
            ->whereNull('parent_task_id')
            ->where('mode', '!=', TaskMode::Review->value)
            ->where(fn ($query) => $query
                ->whereNull('pr_state_checked_at')
                ->orWhere('pr_state_checked_at', '<', now()->subMinutes($minAge)))
            ->orderBy('pr_state_checked_at')
            ->limit($limit)
            ->get();

        $repos = Repository::query()->whereIn('slug', $tasks->pluck('repo')->unique())->get()->keyBy('slug');
        $botLogin = $github->appBotLogin();
        $yakEmail = (string) config('yak.git_user_email');

        $checked = 0;
        $closed = 0;

        foreach ($tasks as $task) {
            $repository = $repos->get($task->repo);
            if ($repository === null) {
                continue;
            }

            try {
                $pr = $github->getPullRequest($installationId, $repository->github_full_name, (int) $task->pr_number);
                $commits = $github->listPullRequestCommits($installationId, $repository->github_full_name, (int) $task->pr_number);
            } catch (Throwable $e) {
                Log::channel('yak')->warning('PR reconcile: GitHub lookup failed', [
                    'task_id' => $task->id,
                    'pr_url' => $task->pr_url,
                    'error' => $e->getMessage(),
                ]);

                // Marked checked as well, so a pull request GitHub no longer answers for goes to the back of the
                // queue instead of taking a place in every batch.
                YakTask::where('pr_url', $task->pr_url)->update(['pr_state_checked_at' => now()]);

                continue;
            }

            $checked++;

            try {
                $closed += $this->reconcileTask($task, $repository, $pr, $commits, $outcome, $facts, $botLogin, $yakEmail);
            } catch (Throwable $e) {
                $this->reportFailure($e, ['task_id' => $task->id, 'pr_url' => $task->pr_url]);

                // Moves the pull request to the back of the queue, so one that keeps failing does not come first every run.
                YakTask::where('pr_url', $task->pr_url)->update(['pr_state_checked_at' => now()]);
            }
        }

        $closed += $this->reconcileRepositoryRows($github, $outcome, $facts, $installationId, $limit);
        $closed += $this->reconcileReviewedPullRequests($github, $outcome, $facts, $installationId, $limit);

        $this->components->info("Checked {$checked} open PR(s); recorded {$closed} newly merged/closed.");

        return self::SUCCESS;
    }

    /**
     * Records the end of a closed pull request, or the human commit count of an open one.
     *
     * @param  array<string, mixed>  $pr
     * @param  array<int, array<string, mixed>>  $commits
     * @return int 1 when the pull request was newly recorded as merged or closed, else 0
     */
    private function reconcileTask(YakTask $task, Repository $repository, array $pr, array $commits, RecordPullRequestOutcome $outcome, PullRequestFacts $facts, string $botLogin, string $yakEmail): int
    {
        $humanCommits = collect($commits)->filter(function (array $commit) use ($botLogin, $yakEmail): bool {
            $login = (string) ($commit['author']['login'] ?? '');
            $email = (string) ($commit['commit']['author']['email'] ?? '');

            return $login !== $botLogin && $email !== $yakEmail;
        })->count();

        if (($pr['state'] ?? 'open') === 'closed') {
            $facts->recordPullRequest($pr, $repository->github_full_name);
            $outcome->record(
                (string) $task->pr_url,
                merged: (bool) ($pr['merged'] ?? ($pr['merged_at'] ?? null) !== null),
                mergedAt: $pr['merged_at'] ?? null,
                closedAt: $pr['closed_at'] ?? null,
                via: 'reconcile',
                humanCommits: $humanCommits,
                mergeCommitSha: $pr['merge_commit_sha'] ?? null,
            );

            return 1;
        }

        YakTask::where('pr_url', $task->pr_url)->update([
            'human_commits' => $humanCommits,
            'pr_state_checked_at' => now(),
        ]);

        return 0;
    }

    /**
     * Sends the exception to the error tracker and logs it, so one pull request
     * that fails to record does not stop the rest of the run.
     *
     * @param  array<string, mixed>  $context
     */
    private function reportFailure(Throwable $e, array $context): void
    {
        report($e);

        Log::channel('yak')->warning('PR reconcile: recording the pull request failed', $context + ['error' => $e->getMessage()]);
    }

    /**
     * Every thread repository row still recorded as open is checked, so a row
     * whose task already carries the outcome, or whose thread is already
     * closed, still catches up.
     */
    private function reconcileRepositoryRows(AppService $github, RecordPullRequestOutcome $outcome, PullRequestFacts $facts, int $installationId, int $limit): int
    {
        $closed = 0;

        $rows = ThreadRepository::query()->openPullRequests()
            ->whereNotNull('pull_request_number')
            ->limit($limit)
            ->get();

        foreach ($rows as $row) {
            try {
                $pr = $github->getPullRequest($installationId, Repository::githubNameFor($row->repo), (int) $row->pull_request_number);
            } catch (Throwable $e) {
                Log::channel('yak')->warning('PR reconcile: GitHub lookup failed', ['pr_url' => $row->pull_request_url, 'error' => $e->getMessage()]);

                continue;
            }

            if (($pr['state'] ?? 'open') !== 'closed') {
                continue;
            }

            try {
                $facts->recordPullRequest($pr, Repository::githubNameFor($row->repo));
                $outcome->record(
                    (string) $row->pull_request_url,
                    merged: (bool) ($pr['merged'] ?? ($pr['merged_at'] ?? null) !== null),
                    mergedAt: $pr['merged_at'] ?? null,
                    closedAt: $pr['closed_at'] ?? null,
                    via: 'reconcile',
                );
            } catch (Throwable $e) {
                $this->reportFailure($e, ['pr_url' => $row->pull_request_url]);

                continue;
            }

            $closed++;
        }

        return $closed;
    }

    /**
     * Pull requests of people that Yak reviewed have no task of their own, so their
     * open reviews are checked here. A missed `pull_request.closed` webhook otherwise
     * leaves the review counted as open for good.
     */
    private function reconcileReviewedPullRequests(AppService $github, RecordPullRequestOutcome $outcome, PullRequestFacts $facts, int $installationId, int $limit): int
    {
        $closed = 0;

        $pullRequests = PrReview::query()
            ->whereNull('dismissed_at')
            ->whereNull('pr_closed_at')
            ->select('pr_url', 'repo', 'pr_number')
            ->distinct()
            ->limit($limit)
            ->get();

        foreach ($pullRequests as $review) {
            try {
                $pr = $github->getPullRequest($installationId, Repository::githubNameFor($review->repo), (int) $review->pr_number);
            } catch (Throwable $e) {
                Log::channel('yak')->warning('PR reconcile: GitHub lookup failed', ['pr_url' => $review->pr_url, 'error' => $e->getMessage()]);

                continue;
            }

            if (($pr['state'] ?? 'open') !== 'closed') {
                continue;
            }

            try {
                $facts->recordPullRequest($pr, Repository::githubNameFor($review->repo));
                $outcome->record(
                    (string) $review->pr_url,
                    merged: (bool) ($pr['merged'] ?? ($pr['merged_at'] ?? null) !== null),
                    mergedAt: $pr['merged_at'] ?? null,
                    closedAt: $pr['closed_at'] ?? null,
                    via: 'reconcile',
                );
            } catch (Throwable $e) {
                $this->reportFailure($e, ['pr_url' => $review->pr_url]);

                continue;
            }

            $closed++;
        }

        return $closed;
    }
}
