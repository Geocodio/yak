<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Facades\Telemetry;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\SendNotificationJob;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerDecisions;
use App\Services\Threads\ClearCommand;
use App\Services\Threads\ThreadFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FollowUpTaskFactory
{
    /**
     * Create a chained follow-up task and dispatch the runner: for an open PR,
     * or for a finished research task (a follow-up question). Returns null
     * (and dispatches nothing) when the PR is already merged or closed and the
     * head is not a finished research task -- the caller should post a polite
     * decline.
     *
     * @param  array<int, string>  $reRequestReviewFrom  GitHub logins to re-request review from once this follow-up succeeds
     * @param  int|null  $summonReviewCommentId  Review comment thread the summary reply goes to, when summoned from an inline comment
     * @param  string|null  $summonQuote  Conversation-tab comment the summary reply quotes, when summoned from one
     * @param  string|null  $slackFollowUpUserId  Slack user who replied in the thread, mentioned alongside the original requester
     * @param  Collection<int, TaskAttachment>|null  $attachments  Files sent with the instructions; they move onto the new run
     * @param  User|null  $replier  The Yak user who wrote the message; stored as the task's author. The requester of the conversation stays the head's starter
     * @param  array<string, mixed>|null  $channelCard  Where a Slack or Linear message came from, which the thread shows as a card
     * @param  array<string, mixed>|null  $reviewFeedback  A GitHub review as structured data, which the thread shows in place of the instructions
     * @param  bool  $answerOnly  The run only answers and never pushes. It starts in a thread of its own with no session to resume, so it runs beside a code run
     * @param  array<string, mixed>  $attributes  Task columns that replace the head's, for an answer on a pull request the head does not own. The head's own pull request is then not checked: the caller has checked the one it names
     */
    public function create(YakTask $parent, string $instructions, string $source, ?string $authorName = null, array $reRequestReviewFrom = [], ?int $summonReviewCommentId = null, ?string $summonQuote = null, ?string $slackFollowUpUserId = null, ?Collection $attachments = null, ?User $replier = null, ?array $reviewFeedback = null, ?array $channelCard = null, bool $answerOnly = false, array $attributes = []): ?YakTask
    {
        // One conversation() walk gives us both ends of the chain: the root
        // (stable base for external_id) and the head (newest code-changing
        // task -- its branch/session/PR state is what a follow-up continues
        // from; an answer-only run never moves the branch on).
        $chain = $parent->conversation();
        $head = YakTask::headOf($chain) ?? $parent;
        $root = $chain->first() ?? $parent;

        if ($attributes === [] && ! $head->acceptsFollowUp()) {
            return null;
        }

        // `/clear` moves the conversation to a new thread; the next message is the first turn of that thread.
        if (ClearCommand::matches($instructions) && $head->thread_id !== null) {
            $thread = Thread::query()->findOrFail($head->thread_id);

            // A decision that waits for an answer keeps the conversation: nothing is cleared from a channel either, and the channel hears why.
            if (ClearCommand::isBlockedByDecision($thread)) {
                SendNotificationJob::dispatch($head, NotificationType::Error, ClearCommand::DECISION_OPEN_SENTENCE);

                return null;
            }

            ClearCommand::apply($thread, $head);

            return $head;
        }

        $isResearch = $head->mode === TaskMode::Research;

        $child = DB::transaction(function () use ($head, $root, $isResearch, $answerOnly, $instructions, $source, $authorName, $reRequestReviewFrom, $summonReviewCommentId, $summonQuote, $slackFollowUpUserId, $attachments, $replier, $reviewFeedback, $channelCard, $attributes): YakTask {
            $child = YakTask::create([
                'parent_task_id' => $head->id,
                'source' => $source,
                'repo' => $head->repo,
                'mode' => $head->mode,
                'branch_name' => $isResearch ? null : $head->branch_name,
                'session_id' => $answerOnly ? null : $head->session_id,
                'thread_id' => $head->thread_id,
                'pr_url' => $isResearch ? null : $head->pr_url,
                'pr_number' => $isResearch ? null : $head->pr_number,
                'linear_agent_session_id' => $head->linear_agent_session_id,
                'slack_channel' => $head->slack_channel,
                'slack_thread_ts' => $head->slack_thread_ts,
                'slack_user_id' => $head->slack_user_id,
                'slack_follow_up_user_id' => $slackFollowUpUserId,
                'external_url' => $head->external_url,
                'external_id' => $root->external_id . '-followup',
                'description' => $instructions,
                'author_name' => $authorName,
                'responsible_name' => app(ResponsiblePersonResolver::class)->resolve($head->responsible_name, $authorName, $head->repo),
                'started_by_user_id' => $head->started_by_user_id,
                'author_user_id' => $replier?->id,
                'responsible_user_id' => $head->responsible_user_id,
                're_request_review_from' => $this->cleanLogins($reRequestReviewFrom),
                'targets_external_pr' => ! $isResearch && $head->targets_external_pr,
                'summon_review_comment_id' => $summonReviewCommentId,
                'summon_quote' => $summonQuote,
                'review_feedback' => $reviewFeedback,
                'channel_card' => $channelCard,
                'answer_only' => $answerOnly,
                'status' => TaskStatus::Pending,
                ...$attributes,
            ]);

            // The head's thread has one sandbox and one runner, so a second
            // turn there would wait for the code run. A thread of its own
            // gives the answer its own sandbox and a fresh session.
            if ($answerOnly) {
                $threads = app(ThreadFactory::class);
                $threads->continuing($threads->forTask($head), $child);
            }

            // Derive a collision-free, non-compounding external_id from the
            // chain root plus this row's own primary key — avoids the
            // count-based race and prevents '-followup-N-followup-M' growth.
            $child->update(['external_id' => $root->external_id . '-followup-' . $child->id]);

            if ($attachments !== null && $attachments->isNotEmpty()) {
                TaskAttachment::whereKey($attachments->pluck('id'))->update([
                    'yak_task_id' => $child->id,
                    'pending_steering_message_id' => null,
                    'context' => TaskAttachment::CONTEXT_REQUEST,
                ]);
            }

            // Feedback on a held change closes its request; the held task rests as Success.
            if ($head->status === TaskStatus::AwaitingCoOwner) {
                app(CoOwnerDecisions::class)->supersede($head);
            }

            return $child;
        });

        TaskLogger::info($child, 'Follow-up task created', ['source' => $source, 'parent_id' => $head->id]);

        // Round N of the conversation: how often people go back and forth
        // before a PR lands is the Analytics page's one-shot rate.
        Telemetry::feature('follow_up', [
            'round' => $chain->count(),
            'root_task_id' => $root->id,
            'chars' => mb_strlen($instructions),
        ], task: $child);

        if ($isResearch) {
            // A caller may hold this inside its own transaction (the flush does), so the job waits for the commit.
            DB::afterCommit(fn () => app(AgentJobDispatcher::class)->dispatch($child, ResearchFollowUpJob::class));
        } else {
            RunFollowUpJob::dispatch($child)->afterCommit();
        }

        return $child;
    }

    /**
     * Distinct, non-empty logins, or null when nothing remains -- an empty
     * login flowing through would ask GitHub to re-request review from "".
     *
     * @param  array<int, string>  $logins
     * @return array<int, string>|null
     */
    private function cleanLogins(array $logins): ?array
    {
        $cleaned = array_values(array_unique(array_filter($logins, fn (string $login): bool => $login !== '')));

        return $cleaned !== [] ? $cleaned : null;
    }
}
