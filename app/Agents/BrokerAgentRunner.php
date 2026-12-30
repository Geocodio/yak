<?php

namespace App\Agents;

use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\TaskStop;
use App\Enums\ClaudeAccountWork;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Models\TaskRun;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\ClaudeAccounts\StoppedReviews;
use App\Services\Telemetry\RunContext;
use App\Services\Threads\OneShotRuns;

/**
 * Runs PR review and repo setup through the broker as one-shot runs, on the
 * account of the request, else the one this work is routed to, or on the account that stands in for it until its
 * usage limit resets.
 */
class BrokerAgentRunner implements AgentRunner
{
    public function __construct(
        private readonly OneShotRuns $runs,
        private readonly ClaudeAccountResolver $resolver,
    ) {}

    public function run(AgentRunRequest $request): AgentRunResult
    {
        $task = $request->task;
        $account = ($request->account ?? ($task === null ? null : $this->resolver->routedAccountFor($task->repo, ClaudeAccountWork::forMode($task->mode))))?->standIn();

        if ($task === null || $account === null) {
            return AgentRunResult::failure('No Claude account is available for this run. Add a system account in the account settings.', '{}');
        }

        $recorded = RunContext::currentRunId();
        $run = $recorded === null ? null : TaskRun::query()->find($recorded);
        $ownsRun = $run === null;

        // Telemetry off: the run still needs a row for its turn slot.
        $run ??= TaskRun::query()->create([
            'yak_task_id' => $task->id,
            'kind' => match (true) {
                ! in_array($task->mode, TaskMode::reviewWork(), true) => TaskRunKind::Setup,
                $request->agents !== [] => TaskRunKind::ReviewDeep,
                default => TaskRunKind::Review,
            },
            'attempt_number' => max(1, (int) $task->attempts),
            'job_class' => self::class,
            'queue' => 'yak-one-shots',
            'repo' => $task->repo,
            'source' => $task->source,
            'mode' => $task->mode->value,
            'model' => $request->model,
            'effort' => $request->effort,
            'started_at' => now(),
        ]);

        $result = null;

        try {
            if (! $account->isUsable()) {
                $run->forceFill(['claude_account_id' => $account->id])->save();

                return $result = AgentRunResult::classifiedFailure(TaskStop::claudeAccountUnavailable(true, 'The Claude account needs a new secret'), 'auth_failed');
            }

            return $result = $this->runs->run($request, $run, $account);
        } finally {
            if ($ownsRun && in_array($result?->failureCategory(), StoppedReviews::REASONS, true)) {
                // The accounts page finds the work an account stopped by this row.
                $run->forceFill(['error_subtype' => $result->failureCategory(), 'finished_at' => now()])->save();
            } elseif ($ownsRun) {
                $run->delete();
            }
        }
    }
}
