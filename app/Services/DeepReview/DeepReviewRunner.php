<?php

namespace App\Services\DeepReview;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\DeepReviewResult;
use App\Enums\TaskRunKind;
use App\Exceptions\AccountSlotUnavailable;
use App\Exceptions\ClaudeAuthException;
use App\Exceptions\DeepReviewFailed;
use App\Exceptions\InvalidDeepReviewResult;
use App\Jobs\RunYakReviewJob;
use App\Models\DailyCost;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\TaskLogger;
use App\Services\TaskMetricsAccumulator;
use App\Services\Telemetry\RunRecorder;
use App\YakPromptBuilder;

/**
 * Runs the second review pass in the sandbox the fast pass used: the lead
 * agent with its specialists, then reads the result file and posts it. Every
 * failure except a busy Claude account is contained here, so the fast review
 * and the task are never affected.
 */
class DeepReviewRunner
{
    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $promptContext
     * @param  \Closure(string): ?string  $readFileAtHead
     *
     * @throws AccountSlotUnavailable when no turn slot of the Claude account is free; the plan goes back to pending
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
    ): void {
        $recorder = RunRecorder::start($task, TaskRunKind::ReviewDeep, RunYakReviewJob::class, null);

        try {
            $this->setPlanState($review, ['status' => 'running', 'task_run_id' => $recorder->id()]);

            $this->prepareWorkspace($containerName, $metadata, $promptContext);

            $request = new AgentRunRequest(
                prompt: DeepReviewPrompts::leadPrompt($plan, $promptContext, $this->fastFindings($review), (string) ($review->deep_review['fast']['summary'] ?? '')),
                systemPrompt: YakPromptBuilder::systemPrompt($task),
                containerName: $containerName,
                timeoutSeconds: $timeoutSeconds,
                maxBudgetUsd: (float) config('yak.max_budget_per_task'),
                maxTurns: (int) config('yak.max_turns'),
                model: (string) config('yak.pr_review.deep.lead_model'),
                resumeSessionId: null,
                mcpConfigPath: config('yak.mcp_config_path'),
                task: $task,
                agents: DeepReviewPrompts::agents($plan, $promptContext),
            );

            $recorder->agentStarted($request);
            $result = $agent->run($request);
            $recorder->agentFinished($result);

            TaskMetricsAccumulator::record($task, $result, keepSession: true);
            DailyCost::accumulate($result->costUsd);

            if ($result->isError) {
                TaskLogger::error($task, 'Deep review agent run failed', ['error' => $result->failureMessage()]);

                throw new DeepReviewFailed(str_contains($result->resultSummary, 'timed out') ? 'The agent run timed out.' : 'The agent run failed.');
            }

            $deepResult = $this->readResult($containerName, $task);

            app(DeepReviewPublisher::class)->publish($review, $repository, $task, $plan, $deepResult, $metadata, $readFileAtHead, $footer);
            $recorder->mark('post_agent');
        } catch (AccountSlotUnavailable $exception) {
            $this->setPlanState($review, ['status' => 'pending']);
            $recorder->failed($exception, 'account_slot_unavailable');

            throw $exception;
        } catch (\Throwable $exception) {
            $recorder->failed($exception);
            $this->fail($task, $repository, $review, $metadata, $exception);
        } finally {
            $recorder->finish();
        }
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
        $directory = escapeshellarg(dirname(DeepReviewPrompts::DIFF_PATH));

        $reset = $sandbox->run($containerName, "cd {$workspace} && git reset --hard {$head} && git clean -fd", timeout: 60);
        $diff = $sandbox->run(
            $containerName,
            'mkdir -p ' . $directory . ' && rm -f ' . escapeshellarg(DeepReviewPrompts::RESULT_PATH)
                . " && cd {$workspace} && git diff {$base}...{$head} > " . escapeshellarg(DeepReviewPrompts::DIFF_PATH),
            timeout: 60,
        );

        if ($reset->exitCode() !== 0 || $diff->exitCode() !== 0) {
            throw new DeepReviewFailed('The sandbox could not be prepared.');
        }
    }

    private function readResult(string $containerName, YakTask $task): DeepReviewResult
    {
        $file = app(IncusSandboxManager::class)->run($containerName, 'cat ' . escapeshellarg(DeepReviewPrompts::RESULT_PATH), timeout: 30);

        if ($file->exitCode() !== 0 || trim($file->output()) === '') {
            throw new DeepReviewFailed('The deep review did not write its result file.');
        }

        try {
            return DeepReviewResult::fromJson($file->output());
        } catch (InvalidDeepReviewResult $exception) {
            TaskLogger::error($task, 'Deep review result file is invalid', ['error' => $exception->getMessage()]);

            throw new DeepReviewFailed('The result file was not valid.', previous: $exception);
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
    private function fail(YakTask $task, Repository $repository, PrReview $review, array $metadata, \Throwable $exception): void
    {
        $reason = match (true) {
            $exception instanceof DeepReviewFailed => $exception->getMessage(),
            $exception instanceof ClaudeAuthException => 'Claude could not sign in.',
            default => 'The deep review hit an error.',
        };

        TaskLogger::error($task, 'Deep review failed', ['reason' => $reason, 'error' => $exception->getMessage()]);
        $this->setPlanState($review, ['status' => 'failed', 'failure' => $reason]);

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
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function setPlanState(PrReview $review, array $changes): void
    {
        $review->update(['deep_review' => [...($review->deep_review ?? []), ...$changes]]);
    }
}
