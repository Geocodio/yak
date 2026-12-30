<?php

namespace App\Services\DeepReview;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\DeepReviewResult;
use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\TaskStop;
use App\Enums\ClaudeAccountWork;
use App\Enums\ReviewFailureKind;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\UsageWindow;
use App\Exceptions\AccountSlotUnavailable;
use App\Exceptions\ClaudeAuthException;
use App\Exceptions\DeepReviewFailed;
use App\Exceptions\DeepReviewHeld;
use App\Exceptions\DeepReviewInterrupted;
use App\Exceptions\InvalidDeepReviewResult;
use App\Exceptions\SandboxCommandFailed;
use App\Jobs\RunYakReviewJob;
use App\Models\ClaudeAccountUsageSample;
use App\Models\DailyCost;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\RunnerFault;
use App\Services\Sandboxes\SandboxServers;
use App\Services\TaskLogger;
use App\Services\TaskMetricsAccumulator;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\RunawayGuard;
use App\Support\PathMatcher;
use App\YakPromptBuilder;
use Carbon\CarbonImmutable;

/**
 * Runs the second review pass in the sandbox the fast pass used: the lead
 * agent with its specialists, then reads the result from the agent's reply and posts it. Every
 * failure except a busy Claude account, a lost runner server and an interrupted run is contained here,
 * so the fast review and the task are never affected.
 */
class DeepReviewRunner
{
    /** More paths than this do not fit in one shell command. */
    private const MAX_PATHS = 1000;

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $promptContext
     * @param  \Closure(string): ?string  $readFileAtHead
     * @param  bool  $isLimited  the visibility answer the sandbox was created with
     *
     * @throws AccountSlotUnavailable when no turn slot of the Claude account is free; the plan goes back to pending
     * @throws SandboxCommandFailed when a runner server failed the run; the plan goes back to pending
     * @throws DeepReviewHeld when the Claude account is near its 5-hour limit; the plan stays pending until the reset
     * @throws DeepReviewInterrupted when a deploy or a first kill of the agent ended the run; the plan goes back to pending
     */
    public function run(
        YakTask $task,
        Repository $repository,
        PrReview $review,
        DeepReviewPlan $plan,
        string $containerName,
        array $metadata,
        array $promptContext,
        AgentRunner $agent,
        int $timeoutSeconds,
        \Closure $readFileAtHead,
        string $footer,
        bool $isLimited,
    ): void {
        // A newer review round may have cancelled this deep review while the job waited.
        if (($review->refresh()->deep_review['status'] ?? null) === 'cancelled') {
            return;
        }

        // A person let this deep review past the usage cap; that also holds for its next try.
        $waitingAgain = ['status' => 'pending', ...(($review->deep_review['usage_override'] ?? null) === true ? ['usage_override' => true] : [])];
        $this->holdNearUsageLimit($task, $review);

        $recorder = RunRecorder::start($task, TaskRunKind::ReviewDeep, RunYakReviewJob::class, null);
        $progress = null;
        $costUsd = null;
        $server = SandboxReference::parse($containerName)->server;
        $hasAgentAnswered = false;
        $isPosted = false;

        try {
            $this->setPlanState($review, ['status' => 'running', 'task_run_id' => $recorder->id(), 'held' => null]);
            $progress = new DeepReviewProgress(
                $review,
                (string) config('yak.pr_review.deep.lead_model'),
                $this->leadStepLimit($recorder->id()),
                (int) config('yak.pr_review.deep.specialist_max_turns'),
            );

            $this->prepareWorkspace($containerName, $metadata, $promptContext);

            $fastFindings = $this->fastFindings($review);
            $request = new AgentRunRequest(
                prompt: DeepReviewPrompts::leadPrompt($plan, $promptContext, $fastFindings, (string) ($review->deep_review['fast']['summary'] ?? ''), max(5, intdiv($timeoutSeconds, 60) - 5), (int) config('yak.max_turns')),
                systemPrompt: YakPromptBuilder::systemPrompt($task),
                containerName: $containerName,
                timeoutSeconds: $timeoutSeconds,
                maxBudgetUsd: (float) config('yak.max_budget_per_task'),
                maxTurns: (int) config('yak.max_turns'),
                model: (string) config('yak.pr_review.deep.lead_model'),
                resumeSessionId: null,
                mcpConfigPath: $isLimited ? null : config('yak.mcp_config_path'),
                task: $task,
                agents: DeepReviewPrompts::agents($plan, $promptContext, $fastFindings),
                onStreamLine: $progress->observe(...),
            );

            $recorder->agentStarted($request);
            $result = $agent->run($request);
            $hasAgentAnswered = true;
            $recorder->agentFinished($result);
            $recorder->partUsage($progress->partUsage());
            $costUsd = $result->costUsd;

            TaskMetricsAccumulator::record($task, $result, keepSession: true);
            DailyCost::accumulate($result->costUsd);
            app(SandboxServers::class)->waitForAnswer($server);

            if ($task->isTakenOver() || $task->fresh()?->status === TaskStatus::Cancelled) {
                throw DeepReviewFailed::of(ReviewFailureKind::Other, 'The review was cancelled.');
            }

            if ($result->isError && $this->isStoppedByDeploy($task)) {
                throw new DeepReviewInterrupted('A deploy stopped the deep review.');
            }

            // Once only: a review that runs its sandbox out of memory is killed again on every try.
            if ($result->failureCategory() === AgentRunResult::RUNNER_KILLED && ($review->deep_review['was_killed'] ?? false) !== true) {
                $waitingAgain['was_killed'] = true;
                TaskLogger::warning($task, 'The deep review agent was killed. The deep review starts again.');

                throw new DeepReviewInterrupted($result->failureMessage());
            }

            if ($result->isError) {
                if (TaskStop::isAccountStop($result->stop())) {
                    TaskLogger::info($task, 'Deep review agent run failed', ['error' => $result->failureMessage()]);

                    throw DeepReviewFailed::accountStopped($result->stop());
                }

                TaskLogger::error($task, 'Deep review agent run failed', ['error' => $result->failureMessage()]);

                throw str_contains($result->resultSummary, 'timed out')
                    ? DeepReviewFailed::of(ReviewFailureKind::Timeout, 'The agent run timed out.')
                    : DeepReviewFailed::of(ReviewFailureKind::classify($result->failureMessage(), $result->stop()), 'The agent run failed.');
            }

            $deepResult = $this->readResult($result->resultSummary, $task);

            app(DeepReviewPublisher::class)->publish($review, $repository, $task, $plan, $deepResult, $metadata, $readFileAtHead, $footer);
            $isPosted = true;
            $progress->finish('done', null, $costUsd);
            app(FirstReviewStatus::class)->finish($review, $repository, 'posted');
            app(ReviewCheck::class)->complete($task, $review->refresh());
            $recorder->mark('post_agent');
            rescue(fn () => app(ReviewAddressFlow::class)->deepReviewFinished((string) $review->pr_url));
        } catch (AccountSlotUnavailable $exception) {
            $this->setPlanState($review, $waitingAgain);
            $progress?->discard();
            $recorder->failed($exception, 'account_slot_unavailable');

            throw $exception;
        } catch (\Throwable $exception) {
            if ($exception instanceof DeepReviewInterrupted || (! $hasAgentAnswered && $this->isStoppedByDeploy($task))) {
                $this->setPlanState($review, $waitingAgain);
                $progress?->discard();
                $recorder->failed($exception, 'deep_review_interrupted');

                throw $exception instanceof DeepReviewInterrupted ? $exception : new DeepReviewInterrupted('A deploy stopped the deep review.', previous: $exception);
            }

            // A cancelled task does not run again, and a posted review is never posted twice.
            $fault = $isPosted || $task->fresh()?->status !== TaskStatus::Running ? null : RunnerFault::from($exception, $server, $hasAgentAnswered);

            if ($fault !== null) {
                $this->setPlanState($review, $waitingAgain);
                $progress?->discard();
                $recorder->failed($fault, RunnerFault::category($fault));

                throw $fault;
            }

            $recorder->failed($exception);

            // The newer run does the deep review itself, so nothing is said about this one.
            if ($task->isTakenOver()) {
                $progress?->discard();

                return;
            }

            $this->fail($task, $repository, $review, $metadata, $exception, $progress, $costUsd);
        } finally {
            $recorder->finish();
        }
    }

    /**
     * Whether the deploy drain ended this run and removed its sandbox. `yak:resume-interrupted-tasks` starts the task again.
     */
    private function isStoppedByDeploy(YakTask $task): bool
    {
        $current = $task->fresh();

        return $current?->status === TaskStatus::Failed && $current->interrupted_by_deploy_at !== null;
    }

    /**
     * A deep review is the largest single use of a Claude account, so it waits for the 5-hour
     * window to reset once the account's last reading is at or above the configured share. Work
     * that people wait on, such as threads and fast reviews, keeps the rest of the window. A person can resume it at once.
     *
     * @throws DeepReviewHeld
     */
    private function holdNearUsageLimit(YakTask $task, PrReview $review): void
    {
        // A person resumed the held review: the cap is skipped this once, and only the cap.
        if (($review->deep_review['usage_override'] ?? null) === true) {
            $this->setPlanState($review, ['usage_override' => null]);
            TaskLogger::info($task, 'Deep review resumed by a person, past the usage cap');

            return;
        }

        $account = app(ClaudeAccountResolver::class)->routedAccountFor($task->repo, ClaudeAccountWork::Reviews)?->standIn();
        $reading = $account === null ? null : ClaudeAccountUsageSample::query()
            ->where('claude_account_id', $account->id)
            ->where('window', UsageWindow::FiveHour->value)
            ->latest('recorded_at')
            ->first();

        $limit = app(DeepReviewSettings::class)->global()['max_account_usage'];
        if ($account === null || $reading === null || $reading->resets_at->isPast() || $reading->utilisation < $limit) {
            return;
        }

        // Spread the held reviews over the first minutes after the reset, so they do not all start at once.
        $until = CarbonImmutable::instance($reading->resets_at)->addSeconds(random_int(60, 600));
        // The pull request page and the task log are read by everyone, and the usage of a person's own account is theirs.
        $percent = $account->isSystem() ? (int) round($reading->utilisation * 100) : null;
        $usage = $percent === null ? 'near' : "at {$percent}% of";

        $this->setPlanState($review, ['status' => 'pending', 'held' => ['account' => $account->teamName(), 'percent' => $percent, 'until' => $until->toIso8601String()]]);
        TaskLogger::warning($task, "Deep review waits: Claude account {$account->teamName()} is {$usage} its 5-hour limit. It starts after the reset at {$reading->resets_at->format('H:i')} UTC.", [
            'claude_account_id' => $account->id,
            ...($percent === null ? [] : ['utilisation' => $reading->utilisation]),
            'until' => $until->toIso8601String(),
        ]);

        throw new DeepReviewHeld($until);
    }

    /**
     * The step limit the runaway guard enforces for this run.
     */
    private function leadStepLimit(?int $taskRunId): int
    {
        $run = $taskRunId === null ? null : TaskRun::query()->find($taskRunId);

        return $run === null ? (int) config('yak.max_turns') : RunawayGuard::turnLimit($run);
    }

    /**
     * Puts the workspace at the reviewed commit, since the fast agent shared
     * it, and writes the reviewed diff for the specialists to read.
     *
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $promptContext
     */
    private function prepareWorkspace(string $containerName, array $metadata, array $promptContext): void
    {
        $sandbox = app(IncusSandboxManager::class);
        $workspace = IncusSandboxManager::workspacePath();
        $head = escapeshellarg((string) $metadata['head_sha']);
        $base = escapeshellarg((string) ($promptContext['reviewBase'] ?? $metadata['base_sha']));
        // A pattern git's glob cannot express exactly is left out: the diff then holds a file the review never posts about.
        $excludes = implode(' ', array_map(
            escapeshellarg(...),
            array_merge([], ...array_map(
                fn (mixed $pattern): array => PathMatcher::gitPathspecs((string) $pattern) ?? [],
                (array) ($promptContext['pathExcludes'] ?? []),
            )),
        ));
        // A follow-up reads only its own files: a merge of the base branch also brings in others.
        $files = array_values((array) ($promptContext['changedFiles'] ?? []));
        $paths = ($promptContext['reviewScope'] ?? 'full') === 'incremental' && $files !== [] && count($files) <= self::MAX_PATHS
            ? implode(' ', array_map(fn (mixed $file): string => escapeshellarg(':(literal)' . $file), $files))
            : "'.' {$excludes}";
        $directory = escapeshellarg(dirname(DeepReviewPrompts::DIFF_PATH));

        $reset = $sandbox->run($containerName, "cd {$workspace} && git reset --hard {$head} && git clean -fd", timeout: 60);
        $diff = $sandbox->run(
            $containerName,
            'mkdir -p ' . $directory
                . " && cd {$workspace} && git diff {$base}...{$head} -- {$paths} > " . escapeshellarg(DeepReviewPrompts::DIFF_PATH),
            timeout: 60,
        );

        if ($reset->exitCode() !== 0 || $diff->exitCode() !== 0) {
            throw DeepReviewFailed::of(ReviewFailureKind::Sandbox, 'The sandbox could not be prepared.');
        }
    }

    /**
     * The result comes from the agent's reply, which code in the sandbox cannot write.
     */
    private function readResult(string $reply, YakTask $task): DeepReviewResult
    {
        try {
            return DeepReviewResult::fromAgentReply($reply);
        } catch (InvalidDeepReviewResult $exception) {
            TaskLogger::error($task, 'Deep review result is invalid', ['error' => $exception->getMessage()]);

            throw DeepReviewFailed::of(ReviewFailureKind::Output, 'The deep review did not return a valid result.', $exception);
        }
    }

    /**
     * @return list<array{number: int, file: string, line: int, severity: string, category: string, body: string}>
     */
    private function fastFindings(PrReview $review): array
    {
        return array_values(array_map(fn (array $finding): array => [
            'number' => (int) $finding['number'],
            'file' => (string) $finding['file'],
            'line' => (int) $finding['line'],
            'severity' => (string) $finding['severity'],
            'category' => (string) $finding['category'],
            'body' => (string) $finding['body'],
        ], $review->deep_review['fast']['findings'] ?? []));
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function fail(YakTask $task, Repository $repository, PrReview $review, array $metadata, \Throwable $exception, ?DeepReviewProgress $progress, ?float $costUsd): void
    {
        $reason = match (true) {
            $exception instanceof DeepReviewFailed => $exception->getMessage(),
            $exception instanceof ClaudeAuthException => 'Claude could not sign in.',
            default => 'The deep review hit an error.',
        };

        $level = $exception instanceof DeepReviewFailed && $exception->isUsageLimit ? 'info' : 'error';
        TaskLogger::log($task, 'Deep review failed', $level, ['reason' => $reason, 'error' => $exception->getMessage()]);

        // A review that is already posted and recorded as done is never turned into a failure.
        try {
            if (($review->refresh()->deep_review['status'] ?? null) === 'done') {
                $progress?->finish('done', null, $costUsd);
                app(FirstReviewStatus::class)->finish($review, $repository, 'posted');
                app(ReviewCheck::class)->complete($task, $review);

                return;
            }
        } catch (\Throwable $stateException) {
            TaskLogger::warning($task, 'Could not read the deep review state', ['error' => $stateException->getMessage()]);
        }

        $progress?->finish('failed', $reason, $costUsd);

        try {
            $kind = $exception instanceof DeepReviewFailed && $exception->kind !== null
                ? $exception->kind
                : ReviewFailureKind::classify($exception->getMessage());
            $this->setPlanState($review, [
                'status' => 'failed',
                'failure' => $reason,
                'failure_kind' => $kind->value,
                'resets_at' => $exception instanceof DeepReviewFailed ? $exception->resetsAt?->toIso8601String() : null,
            ]);
        } catch (\Throwable $stateException) {
            TaskLogger::warning($task, 'Could not store the deep review failure', ['error' => $stateException->getMessage()]);
        }

        try {
            app(GitHubAppService::class)->commentOnPullRequest(
                (int) config('yak.channels.github.installation_id'),
                $repository->github_full_name,
                (int) $metadata['pr_number'],
                DeepReviewBody::failureComment($reason),
            );
        } catch (\Throwable $commentException) {
            TaskLogger::warning($task, 'Could not post the deep review failure comment', ['error' => $commentException->getMessage()]);
        }

        app(FirstReviewStatus::class)->finish($review, $repository, 'failed');
        app(ReviewCheck::class)->failed($task, $exception instanceof DeepReviewFailed ? $exception->stop : null);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function setPlanState(PrReview $review, array $changes): void
    {
        $review->update(['deep_review' => [...($review->deep_review ?? []), ...$changes]]);
    }
}
