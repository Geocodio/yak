<?php

namespace App\Services\Tasks;

use App\DataTransferObjects\TaskStop;
use App\Enums\StopKind;
use App\Enums\TaskStatus;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\Threads\TurnResult;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Str;

/**
 * Why a task stopped, in plain words, with the technical text kept apart.
 * A task waiting on repository setup reads as paused whatever kind was stored.
 */
final class TaskStopSummary
{
    /**
     * @return array{kind: string, summary: string, detail: string|null, nextStep: string, isWaitingForSetup: bool, isSandboxOutOfMemory: bool, isRestartedForUpdate: bool, stoppedAt: string|null}|null
     */
    public static function for(YakTask $task): ?array
    {
        $isWaitingForSetup = $task->resume_after_setup_at !== null;

        if (! in_array($task->status, [TaskStatus::Failed, TaskStatus::Expired], true)
            || ($task->stop_kind === null && ! $isWaitingForSetup)) {
            return null;
        }

        $kind = $isWaitingForSetup ? StopKind::YakRetrying : ($task->stop_kind ?? StopKind::YakStopped);
        $isSandboxOutOfMemory = TaskStop::isSandboxOutOfMemoryStop($task->stop_summary);
        $isRestartedForUpdate = TaskStop::isRestartedForUpdateStop($task->error_log);

        return [
            'kind' => $kind->value,
            'summary' => $task->stop_summary ?: "Yak is waiting for this repository's setup to finish.",
            'detail' => $task->error_log !== null ? Str::limit($task->error_log, 2000) : null,
            'nextStep' => self::nextStep($kind, $task->source, $isSandboxOutOfMemory, $isRestartedForUpdate),
            'isWaitingForSetup' => $isWaitingForSetup,
            'isSandboxOutOfMemory' => $isSandboxOutOfMemory,
            'isRestartedForUpdate' => $isRestartedForUpdate,
            'stoppedAt' => $task->completed_at?->toIso8601String(),
        ];
    }

    /**
     * Why a request failed that came after the task was done: the task keeps its success, so only the run says it.
     *
     * @return array{kind: string, summary: string, detail: string|null, nextStep: string, isWaitingForSetup: bool, isSandboxOutOfMemory: bool, isRestartedForUpdate: bool, stoppedAt: string|null}
     */
    public static function forRun(TaskRun $run): array
    {
        $stop = self::stopOfRun($run);

        return [
            'kind' => $stop->kind->value,
            'summary' => $stop->summary,
            'detail' => $stop->detail === '' ? null : Str::limit($stop->detail, 2000),
            'nextStep' => 'Press Retry and Yak goes on from here, or send a message.',
            'isWaitingForSetup' => false,
            'isSandboxOutOfMemory' => TaskStop::isSandboxOutOfMemoryStop($stop->summary),
            'isRestartedForUpdate' => false,
            'stoppedAt' => $run->finished_at?->toIso8601String(),
        ];
    }

    private static function stopOfRun(TaskRun $run): TaskStop
    {
        if (WalkthroughTurn::hasFailedChecks($run)) {
            return new TaskStop(StopKind::YakStopped, 'The walkthrough checks still fail, so Yak did not record a video.', '');
        }

        // What Yak recorded about its runner is the reason, also when an earlier reply is the last result.
        if ($run->runner_failure !== null) {
            return new TaskStop(StopKind::YakStopped, $run->runner_failure['summary'], $run->runner_failure['detail']);
        }

        $result = TurnResult::toAgentRunResult($run);

        // A turn that broke off after a reply holds that reply as its result, which is no reason.
        return $result->isError ? $result->stop() : TaskStop::yakSideProblem($run->error_message ?? 'The turn ended before Claude finished.');
    }

    private static function nextStep(StopKind $kind, ?string $source, bool $isSandboxOutOfMemory, bool $isRestartedForUpdate): string
    {
        return match (true) {
            $isRestartedForUpdate => 'Press Continue and Yak picks up from the saved changes.',
            $kind === StopKind::YakRetrying => 'Yak picks it back up on its own. Nothing needed from you.',
            $kind === StopKind::NeedsYou && ! in_array($source, ['linear', 'slack'], true) => 'Write your answer below and send it. Yak tries again with it.',
            $source === 'linear' => 'Reply in the Linear issue, or press Retry, and Yak will try again.',
            $source === 'slack' => 'Reply in the Slack thread, or press Retry, and Yak will try again.',
            $isSandboxOutOfMemory => 'Press Retry and Yak starts again in a fresh sandbox, or send a note, for example "run the browser test fewer times".',
            default => 'Press Retry and Yak will try again.',
        };
    }
}
