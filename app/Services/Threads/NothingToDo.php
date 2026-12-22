<?php

namespace App\Services\Threads;

use App\Enums\BuiltInAutomation;
use App\Enums\TaskStatus;
use App\Enums\ThreadCloseReason;
use App\Enums\TurnState;
use App\Http\Resources\ThreadDiffData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\CiFailure\CiFailureOutcome;
use App\Support\ReplyTrailers;

/**
 * Closes the thread of a job that Yak started itself when the agent says that nothing needs doing, for example because the
 * failure is already fixed. A thread without that verdict stays open: "no changes" can also mean that a person has to look.
 */
class NothingToDo
{
    public function __construct(private readonly ThreadFamilyWork $familyWork, private readonly ThreadCloser $closer) {}

    public function closeAfterTurn(Thread $thread, TaskRun $run): void
    {
        $task = $run->task;

        // A thread that somebody owns, or that a person started, is theirs to close.
        if ($task === null || ! $thread->isRoot() || ! $thread->isOpen() || $thread->owner_user_id !== null || $thread->created_by_user_id !== null) {
            return;
        }

        if ($run->turn_state !== TurnState::Completed || $task->status !== TaskStatus::Success || $task->parent_task_id !== null || $task->pr_url !== null) {
            return;
        }

        if ($this->isVerdict($task, $run)
            && (ThreadDiffData::totals($thread)['pullRequestFilesCount'] ?? 0) === 0
            && $this->familyWork->reasonToStayOpen($thread) === null) {
            $this->closer->close($thread, ThreadCloseReason::NothingToDo->value);
        }
    }

    private function isVerdict(YakTask $task, TaskRun $run): bool
    {
        $reply = (string) ($run->last_result_event['result'] ?? '');

        return match (BuiltInAutomation::tryFrom((string) $task->source)) {
            BuiltInAutomation::CiFailures => in_array(CiFailureOutcome::fromSummary($reply), [CiFailureOutcome::AlreadyFixed, CiFailureOutcome::NotShared, CiFailureOutcome::CoveredByPullRequest], true),
            BuiltInAutomation::FlakyTests, BuiltInAutomation::SentryIssues => ReplyTrailers::saysNothingToDo($reply),
            default => false,
        };
    }
}
