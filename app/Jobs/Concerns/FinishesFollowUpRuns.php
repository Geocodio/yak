<?php

namespace App\Jobs\Concerns;

use App\Actions\EnqueuePrReview;
use App\Agents\ClaudeCodeOutputParser;
use App\Channels\GitHub\AppService;
use App\Channels\GitHub\PullRequestSummonReplier;
use App\Contracts\SandboxShell;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\ParsedFollowUpSummary;
use App\DataTransferObjects\TaskStop;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\GitOperations;
use App\Jobs\FlushSteeringMessagesJob;
use App\Jobs\OpenWithoutPushCiJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\SendNotificationJob;
use App\Models\DailyCost;
use App\Models\Repository;
use App\Services\ArtifactPersister;
use App\Services\CoOwner\CoOwnerDecisions;
use App\Services\FollowUpSummaryParser;
use App\Services\IncusSandboxManager;
use App\Services\ReviewCoverage;
use App\Services\ReviewReplyPoster;
use App\Services\SandboxArtifactCollector;
use App\Services\TaskLogger;
use App\Services\TaskMetricsAccumulator;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\YakPersonality;
use App\Support\TaskPageUrl;
use Illuminate\Support\Facades\Log;

trait FinishesFollowUpRuns
{
    use CompletesTeleportTurns;
    use EndsHeldTurns;
    use KnowsPushedTurns;

    private function finishFollowUpResult(Repository $repository, AgentRunResult $result, SandboxShell $sandbox, string $containerName, RunRecorder $recorder): void
    {
        if ($result->isError) {
            TaskMetricsAccumulator::record($this->task, $result);
            $this->handleError($result->failureMessage(), stop: $result->stop());

            return;
        }

        if ($this->askIfNeeded($result)) {
            return;
        }

        // Questions ignored at the round limit must not reach the output.
        $result = $result->withResultSummary(ClaudeCodeOutputParser::stripClarificationBlock($result->resultSummary));

        SandboxArtifactCollector::exclusive($this->task, function () use ($sandbox, $containerName): void {
            SandboxArtifactCollector::collect($sandbox, $containerName, $this->task);
            ArtifactPersister::persist($this->task);
        });

        $this->handleSuccess($repository, $result, $sandbox, $containerName, $recorder);
    }

    /**
     * The workspace has no branch to push: the turn ends with its answer, and repositories that joined get their pull requests.
     */
    private function completeWorkspaceFollowUp(ParsedFollowUpSummary $parsed, RunRecorder $recorder): void
    {
        app(ThreadRepositoryPullRequests::class)->publishForTask($this->task);
        $recorder->noChanges();

        $summary = $parsed->changes !== '' ? $parsed->changes : null;
        $this->task->update(['status' => TaskStatus::Success, 'completed_at' => now(), 'result_summary' => $summary, 'model_used' => config('yak.default_model')]);

        SendNotificationJob::dispatch($this->task, NotificationType::Result, YakPersonality::generate(NotificationType::Result, (string) $summary));
    }

    private function handleSuccess(Repository $repository, AgentRunResult $result, SandboxShell $sandbox, string $containerName, RunRecorder $recorder): void
    {
        TaskMetricsAccumulator::record($this->task, $result);

        $parsed = app(FollowUpSummaryParser::class)->parse($result->resultSummary);

        DailyCost::accumulate($result->costUsd);

        if ($this->isUnpublishedTeleportTask()) {
            $this->completeTeleportTurn($result, $recorder);

            return;
        }

        if ($repository->is_workspace) {
            $this->completeWorkspaceFollowUp($parsed, $recorder);

            return;
        }

        $branchName = $this->task->branch_name;

        if ($branchName === null) {
            throw new \RuntimeException('Follow-up reached the push step with no branch name.');
        }

        if ($this->task->targets_external_pr) {
            $this->finishExternalPr($repository, $parsed, $sandbox, $containerName, $branchName, $recorder);

            return;
        }

        if (! $this->task->answer_only && $this->endsHeld($parsed->changes)) {
            return;
        }

        $recorder->gitStats(GitOperations::changeStats($sandbox, $containerName, IncusSandboxManager::workspacePath(), "origin/{$branchName}"));

        $hasNewCommits = $this->hasNewCommits($sandbox, $containerName, $branchName);

        if ($hasNewCommits && $this->task->answer_only) {
            TaskLogger::warning($this->task, 'Answer-only follow-up produced commits; discarding them without pushing');
            $sandbox->run(
                $containerName,
                'cd ' . IncusSandboxManager::workspacePath() . ' && git reset --hard ' . escapeshellarg("origin/{$branchName}"),
                timeout: 15,
            );
            $hasNewCommits = false;
        }

        $hasNewCommits = $hasNewCommits || (! $this->task->answer_only && $this->isCommitOfTurnPushed($sandbox, $containerName));

        if (! $hasNewCommits) {
            app(ThreadRepositoryPullRequests::class)->publishForTask($this->task);

            // The follow-up prompt allows answering a question without
            // changing code. No commits means there's nothing to push or
            // wait on CI for -- resolve the task right away instead of
            // parking it in AwaitingCi for a check_suite that never comes.
            // When the answers already live on their threads, the summary is
            // dropped so no "pushed changes" comment follows them.
            $this->task->update([
                'result_summary' => $parsed->changes !== '' && $parsed->replies === [] ? $parsed->changes : null,
                'pushed_nothing' => true,
                'pr_body_update' => $this->task->answer_only ? null : $parsed->description,
                'review_replies' => $parsed->replies !== [] ? $parsed->replies : null,
                'model_used' => config('yak.default_model'),
            ]);

            // A CI result only acts on a task that is running or waiting on CI.
            // A follow-up reaching here still pending (a task whose earlier
            // run ended before opening a PR) moves on so the hand-off below
            // opens the PR for the branch that is already pushed.
            if ($this->task->status === TaskStatus::Pending) {
                $this->task->update(['status' => TaskStatus::Running]);
            }

            TaskLogger::info($this->task, 'Follow-up produced no commits; skipping push');

            ProcessCIResultJob::dispatch($this->task, passed: true)->afterCommit();

            return;
        }

        if ($this->task->status === TaskStatus::AwaitingCoOwner) {
            app(CoOwnerDecisions::class)->reopenForCi($this->task);
        }

        $update = [
            'pushed_nothing' => false,
            'result_summary' => $parsed->changes !== '' ? $parsed->changes : null,
            'pr_body_update' => $parsed->description,
            'review_replies' => $parsed->replies !== [] ? $parsed->replies : null,
            'model_used' => config('yak.default_model'),
        ];

        $ciSystem = $repository->settings()->ciSystem();

        // A held change was already moved to awaiting CI above; any other status that cannot wait on CI keeps its status.
        if ($ciSystem !== 'none' && $this->task->status->canTransitionTo(TaskStatus::AwaitingCi)) {
            $update['status'] = TaskStatus::AwaitingCi;
        }

        $this->task->update($update);

        $this->pushExistingBranch($sandbox, $containerName, $repository, $branchName);
        app(ThreadRepositoryPullRequests::class)->publishForTask($this->task);
        $recorder->mark('post_agent');
        TaskLogger::info($this->task, 'Follow-up pushed', ['branch' => $branchName]);

        // Feedback that arrived while this run worked starts now that its
        // commits are on the branch, without waiting for CI.
        FlushSteeringMessagesJob::dispatchIfQueued($this->task);

        // Replies answer the reviewer's questions and do not depend on CI,
        // so they go out as soon as the commits they cite are pushed. The
        // empty list left behind records that this run replied, so the PR
        // step after CI does not add a "pushed changes" placeholder.
        if ($parsed->replies !== []) {
            app(ReviewReplyPoster::class)->post($this->task, $repository->github_full_name, (int) $this->task->pr_number);
            $this->task->update(['review_replies' => []]);
        }

        if ($ciSystem === 'none') {
            ProcessCIResultJob::dispatch($this->task, passed: true)->afterCommit();
        } else {
            OpenWithoutPushCiJob::dispatch($this->task)->afterCommit();
            $message = YakPersonality::generate(NotificationType::Progress, "Pushed your changes on branch {$branchName} -- waiting for CI before updating the PR.");
            SendNotificationJob::dispatch($this->task, NotificationType::Progress, $message);
        }
    }

    /**
     * A person owns this branch: push onto it, answer in the summoning thread,
     * and stop. No CI wait and no retry. The description is rewritten only
     * when pushed commits made it out of date.
     */
    private function finishExternalPr(Repository $repository, ParsedFollowUpSummary $parsed, SandboxShell $sandbox, string $containerName, string $branchName, RunRecorder $recorder): void
    {
        $recorder->gitStats(GitOperations::changeStats($sandbox, $containerName, IncusSandboxManager::workspacePath(), "origin/{$branchName}"));

        $this->task->update([
            'result_summary' => $parsed->changes !== '' ? $parsed->changes : null,
            'review_replies' => $parsed->replies !== [] ? $parsed->replies : null,
            'model_used' => config('yak.default_model'),
        ]);

        $pushedSha = null;

        if ($this->hasNewCommits($sandbox, $containerName, $branchName) && ! $this->task->answer_only) {
            $this->pushOntoExternalBranch($sandbox, $containerName, $repository, $branchName);
            $recorder->mark('post_agent');
            TaskLogger::info($this->task, 'Pushed onto the PR branch', ['branch' => $branchName]);

            $headSha = trim($sandbox->run($containerName, 'cd ' . IncusSandboxManager::workspacePath() . ' && git rev-parse HEAD', timeout: 10)->output());
            $pushedSha = preg_match('/^[0-9a-f]{40}$/', $headSha) === 1 ? $headSha : null;

            if ($parsed->description !== null) {
                $this->updateExternalPrDescription($repository, $parsed->description);
            }

            if ($pushedSha !== null) {
                $this->requestReReviewOfPush($repository, $pushedSha);
            }
        }

        try {
            $postedReplyCount = app(ReviewReplyPoster::class)->post($this->task, $repository->github_full_name, (int) $this->task->pr_number);

            if ($postedReplyCount === 0) {
                $summary = $parsed->changes !== '' ? $parsed->changes : 'Done. I made no changes.';

                if ($pushedSha !== null) {
                    $summary .= "\n\nPushed " . substr($pushedSha, 0, 7) . ": https://github.com/{$repository->github_full_name}/commit/{$pushedSha}";
                }

                app(PullRequestSummonReplier::class)->replyForTask($this->task, $summary, quoteSummon: true);
            }
        } catch (\Throwable $replyError) {
            TaskLogger::warning($this->task, 'Summon reply could not be posted', ['error' => $replyError->getMessage()]);
        }

        $this->task->update(['status' => TaskStatus::Success, 'completed_at' => now()]);
    }

    private function updateExternalPrDescription(Repository $repository, string $description): void
    {
        try {
            app(AppService::class)->updatePullRequest(
                (int) config('yak.channels.github.installation_id'),
                $repository->github_full_name,
                (int) $this->task->pr_number,
                ['body' => mb_convert_encoding($description, 'UTF-8', 'UTF-8')],
            );
            TaskLogger::info($this->task, 'Updated the PR description');
        } catch (\Throwable $error) {
            TaskLogger::warning($this->task, 'PR description could not be updated', ['error' => $error->getMessage()]);
        }
    }

    /**
     * Yak's own push does not start a review, so it asks for the same review
     * GitHub's "Re-request review" button starts. The pushed SHA is the head
     * to review, in case GitHub still reports the head from before the push.
     */
    private function requestReReviewOfPush(Repository $repository, string $pushedSha): void
    {
        try {
            $pullRequest = app(AppService::class)->getPullRequest(
                (int) config('yak.channels.github.installation_id'),
                $repository->github_full_name,
                (int) $this->task->pr_number,
            );

            if (! isset($pullRequest['html_url'], $pullRequest['head']['ref'], $pullRequest['base']['sha'])) {
                return;
            }

            $pullRequest['head']['sha'] = $pushedSha;

            if (! app(ReviewCoverage::class)->coversHead($repository, $pullRequest) && app(EnqueuePrReview::class)->dispatchReReview($repository, $pullRequest) !== null) {
                TaskLogger::info($this->task, 'Requested a review of the pushed changes');
            }
        } catch (\Throwable $error) {
            TaskLogger::warning($this->task, 'Review of the pushed changes could not be requested', ['error' => $error->getMessage()]);
        }
    }

    /**
     * Whether the sandbox's HEAD has commits the follow-up branch's remote
     * doesn't have yet. A failed command or a non-numeric result (an
     * unexpected command output) is treated as unknown and defaults to
     * true, so the safer, existing push-and-wait path runs rather than
     * silently dropping work.
     */
    private function hasNewCommits(SandboxShell $sandbox, string $containerName, string $branchName): bool
    {
        $workspacePath = IncusSandboxManager::workspacePath();

        $result = $sandbox->run(
            $containerName,
            "cd {$workspacePath} && git rev-list --count origin/{$branchName}..HEAD",
            timeout: 15,
        );

        if ($result->exitCode() !== 0) {
            return true;
        }

        $output = trim($result->output());

        // An empty result and a clean integer both parse safely with
        // (int) casting; anything else (a git error, unexpected text) is
        // treated as unknown and defaults to the existing push-and-wait
        // path rather than silently dropping work.
        if ($output !== '' && ! ctype_digit($output)) {
            return true;
        }

        return (int) $output > 0;
    }

    /**
     * $isUserFacing marks a message written for the PR author. Every other
     * message may carry command lines or credentials, so it stays in the task
     * log and the PR gets a generic line.
     */
    private function handleError(string $errorMessage, bool $isUserFacing = false, ?TaskStop $stop = null): void
    {
        // Don't overwrite a task that's already terminal -- see
        // RunYakJob::handleError() for the full reasoning.
        if ($this->taskIsTerminal($this->task->fresh())) {
            return;
        }

        // A change held for a co-owner stays held when a follow-up turn on it fails:
        // the failure is reported below, and the hold's own decision still applies.
        if ($this->task->status->canTransitionTo(TaskStatus::Failed)) {
            $this->task->update([
                'status' => TaskStatus::Failed,
                'error_log' => $errorMessage,
                'completed_at' => now(),
            ]);
        }

        TaskLogger::log($this->task, 'Follow-up failed', TaskStop::failureLogLevel($stop), ['error' => $errorMessage]);

        // The failure reply goes to the summoning thread for an external PR;
        // a second error notification would comment on the PR again.
        if (! $this->task->targets_external_pr) {
            $this->notifySourceOfFailure($errorMessage, $stop);
        }

        if ($this->task->targets_external_pr) {
            try {
                $reply = $isUserFacing ? $errorMessage : "I couldn't finish this. The details are on the " . TaskPageUrl::label($this->task) . '.';

                app(PullRequestSummonReplier::class)->replyForTask($this->task, $reply);
            } catch (\Throwable $replyError) {
                TaskLogger::warning($this->task, 'Failure reply could not be posted', ['error' => $replyError->getMessage()]);
            }
        }
    }
}
