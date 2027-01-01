<?php

namespace App\Services\Threads;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\AutomationRunState;
use App\Enums\BuiltInAutomation;
use App\Enums\TaskStatus;
use App\Enums\ThreadCloseReason;
use App\Enums\TurnState;
use App\Http\Resources\ThreadDiffData;
use App\Models\Artifact;
use App\Models\AutomationRun;
use App\Models\FlakyTestClaim;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadStar;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\CiFailure\CiFailureOutcome;
use App\Support\ReplyTrailers;

/**
 * Closes the thread of a job that Yak started itself when the agent says that nothing needs doing, for example because the
 * failure is already fixed. A thread without that verdict stays open: "no changes" can also mean that a person has to look.
 *
 * A run of an automation that only wrote drafts closes too: they wait on the Automations page, which counts them.
 */
class NothingToDo
{
    public function __construct(private readonly ThreadFamilyWork $familyWork, private readonly ThreadCloser $closer) {}

    public function closeAfterTurn(Thread $thread, TaskRun $run): void
    {
        if ($run->task !== null && $this->isVerdict($run->task, $run)) {
            $this->closeIfEmpty($thread, $run);
        }

        if ($this->onlyDrafted($thread, $run)) {
            $this->closer->close($thread, ThreadCloseReason::AutomationDrafted->value);
        }
    }

    /**
     * Whether the run of an automation left nothing in its thread but drafts. A person who wrote or commented in the
     * thread or starred it still wants it, and a file that the run shared is read there.
     */
    private function onlyDrafted(Thread $thread, TaskRun $turn): bool
    {
        if ($thread->automation_run_id === null || ! $thread->isRoot() || ! $thread->isOpen() || $turn->turn_state !== TurnState::Completed) {
            return false;
        }

        $run = AutomationRun::query()->whereKey($thread->automation_run_id)->where('thread_id', $thread->id)->where('state', AutomationRunState::Result)->first();

        return $run !== null
            && $run->drafts()->exists()
            // A run can go on in the thread of an earlier one, whose report is read there.
            && ! AutomationRun::query()->where('thread_id', $thread->id)->where('state', AutomationRunState::Result)->whereDoesntHave('drafts')->exists()
            && ! ThreadTurnMessage::query()->whereIn('task_run_id', $thread->runs()->select('id'))->whereIn('source', ['thread', ...TurnSpeaker::OUTSIDE_SOURCES])->exists()
            && $thread->first_comment_at === null
            && ! ThreadStar::query()->where('thread_id', $thread->id)->exists()
            && ! Artifact::query()->shared()->whereIn('yak_task_id', $thread->tasks()->select('id'))->exists()
            && $this->hasEmptyDiffOf($thread, $turn)
            && $this->familyWork->reasonToStayOpen($thread) === null;
    }

    /**
     * Closes a thread whose job ended before Yak asked flaky test and Sentry jobs for a verdict, so its reply cannot have
     * one. A CI failure job always had to name its outcome, so its thread still needs one that leaves nothing to do.
     */
    public function closeWithoutVerdict(Thread $thread): void
    {
        $run = $thread->runs()->latest('id')->first();

        if ($run?->task === null || ($run->task->source === BuiltInAutomation::CiFailures->value && ! $this->isVerdict($run->task, $run))) {
            return;
        }

        $this->closeIfEmpty($thread, $run);
    }

    private function closeIfEmpty(Thread $thread, TaskRun $run): void
    {
        $task = $run->task;

        // A thread that somebody owns, or that a person started, is theirs to close.
        if ($task === null || ! $thread->isRoot() || ! $thread->isOpen() || $thread->owner_user_id !== null || $thread->created_by_user_id !== null) {
            return;
        }

        if ($run->turn_state !== TurnState::Completed || $task->status !== TaskStatus::Success || $task->parent_task_id !== null || $task->pr_url !== null) {
            return;
        }

        if ($this->hasEmptyDiffOf($thread, $run) && $this->familyWork->reasonToStayOpen($thread) === null) {
            // Without a verdict nobody said that the tests are fine, so a scan may start work on them again.
            if ($this->isVerdict($task, $run)) {
                FlakyTestClaim::query()->where('yak_task_id', $task->id)->update(['settled_at' => now()]);
            }

            $this->closer->close($thread, ThreadCloseReason::NothingToDo->value);
        }
    }

    /**
     * Whether the diff after this turn has nothing for a pull request. A capture that failed leaves no diff or an older one,
     * and says nothing about the work in the sandbox that a close removes.
     */
    private function hasEmptyDiffOf(Thread $thread, TaskRun $run): bool
    {
        return $thread->diff()->where('task_run_id', $run->id)->exists()
            && (ThreadDiffData::totals($thread)['pullRequestFilesCount'] ?? null) === 0;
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
