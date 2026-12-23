<?php

namespace App\Services\PullRequestDescription;

use App\Agents\ClaudeCodeOutputParser;
use App\Enums\RepositoryRole;
use App\Enums\TaskRunKind;
use App\Enums\TurnState;
use App\Models\Scopes\VisibleTaskRunScope;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\FollowUpSummaryParser;
use App\Services\Threads\TurnResult;

/**
 * The text a new pull request is described from. A pull request opens for the newest task of a thread, and that task may
 * only have answered a question while the work of the turn before it still waited to be pushed.
 */
final class WorkReport
{
    /**
     * The task's own summary when it is a report, else the newest report a turn of its thread gave since the thread's last
     * pull request. Without any report the task's own summary stays.
     */
    public static function forTask(YakTask $task): ?string
    {
        if ($task->thread_id === null || self::isReport($task->result_summary)) {
            return $task->result_summary;
        }

        // A follow-up can describe an open pull request again until that one ends, so the reports before its end are its own.
        $lastPullRequestAt = max(
            YakTask::query()->withoutGlobalScopes()->where('thread_id', $task->thread_id)->max('pr_opened_at'),
            ThreadRepository::query()->where('thread_id', $task->thread_id)->where('role', RepositoryRole::Primary)->max('previous_pull_request_ended_at'),
        );

        // The turn itself is read, not its task: the task gets its summary only once the work after the turn has run.
        $runs = TaskRun::query()->withoutGlobalScope(VisibleTaskRunScope::class)
            ->where('thread_id', $task->thread_id)
            ->where('turn_state', TurnState::Completed)
            // Such a turn works on the pull request of another repository of the thread.
            ->where('kind', '!=', TaskRunKind::RepositoryEvent)
            ->whereNotNull('last_result_event')
            ->when($lastPullRequestAt !== null, fn ($query) => $query->where('finished_at', '>', $lastPullRequestAt))
            ->lazyByIdDesc(20);

        foreach ($runs as $run) {
            $answer = $run->endedInError() ? null : ClaudeCodeOutputParser::stripClarificationBlock(TurnResult::toAgentRunResult($run)->resultSummary);
            $report = $answer === null ? null : app(FollowUpSummaryParser::class)->parse($answer)->description ?? $answer;

            if (self::isReport($report)) {
                return $report;
            }
        }

        return $task->result_summary;
    }

    /** Whether the text is the "## Summary" report the prompt asks for. */
    public static function isReport(?string $text): bool
    {
        return preg_match('/^##\s+Summary\s*$/mi', (string) $text) === 1;
    }
}
