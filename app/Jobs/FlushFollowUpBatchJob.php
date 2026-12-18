<?php

namespace App\Jobs;

use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Models\FollowUpPendingComment;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClarificationMessage;
use App\Services\FollowUpTaskFactory;
use App\Services\ReviewFeedbackFormatter;
use App\Services\YakChangeDecision;
use App\Services\YakCommenterAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class FlushFollowUpBatchJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public function __construct(
        public readonly string $prUrl,
    ) {
        $this->onQueue('default');
    }

    public function handle(FollowUpTaskFactory $factory, AppService $gitHub): void
    {
        $comments = FollowUpPendingComment::where('pr_url', $this->prUrl)->orderBy('id')->get();

        if ($comments->isEmpty()) {
            return;
        }

        // Capture the IDs of comments we're processing so we can delete only these
        // rows after create() succeeds. This ensures comments that arrive during the
        // run are not swept up and can be retried if create() throws.
        $ids = $comments->pluck('id')->all();

        // Resolve the conversation root (or any non-review task) for this PR.
        $parent = YakTask::followUpRootForPr($this->prUrl);

        if ($parent === null) {
            FollowUpPendingComment::whereIn('id', $ids)->delete();

            return;
        }

        $head = $parent->conversation()->last() ?? $parent;

        if ($head->status === TaskStatus::AwaitingClarification && $head->pendingClarificationQuestions() !== []) {
            $installationId = (int) config('yak.channels.github.installation_id');
            $prNumber = (int) ($parent->pr_number ?? 0);

            if ($installationId > 0 && $prNumber > 0) {
                $gitHub->commentOnPullRequest($installationId, Repository::githubNameFor((string) $parent->repo), $prNumber, ClarificationMessage::pointToForm($head, onGitHub: true));
            }

            FollowUpPendingComment::whereIn('id', $ids)->delete();

            return;
        }

        $feedbackComments = $comments->map(fn (FollowUpPendingComment $comment): array => [
            'id' => $comment->file !== null && $comment->github_comment_id !== null ? (int) $comment->github_comment_id : null,
            'body' => (string) $comment->body,
            'author' => $comment->author,
            'file' => $comment->file,
            'line' => $comment->line !== null ? (int) $comment->line : null,
            'diff_hunk' => $comment->diff_hunk,
        ])->all();
        $formatter = app(ReviewFeedbackFormatter::class);
        $instructions = $formatter->format('', '', $feedbackComments, '');

        $authors = $comments->pluck('author')->filter()->unique()->values();
        $authorName = $authors->implode(', ') ?: null;
        $replier = $authors->count() === 1 ? User::query()->where('github_login', $authors->first())->first() : null;

        // Yak opened this PR, so only the owner of its thread can have it changed on request. When nobody
        // in the batch is the owner, the batch changes code only if its text clearly asks for that.
        $thread = $parent->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($parent->thread_id);
        $access = app(YakCommenterAccess::class);
        $isOwnerInBatch = $authors->contains(fn (string $login): bool => $access->isPrivileged($login, null, $thread));
        $mayChange = $isOwnerInBatch || app(YakChangeDecision::class)->asksForChange($instructions);
        $reviewFeedback = $formatter->toReviewFeedback('', '', $feedbackComments, '', $parent->pr_url);

        // A code run still working the branch takes the batch next; answer-only runs get a sandbox of their own.
        $busy = $mayChange ? $parent->conversation()->first(fn (YakTask $member): bool => $member->isWorking()) : null;

        if ($busy !== null) {
            PendingSteeringMessage::queueFor($busy, $instructions, 'github_review', authorName: $authorName, authorUserId: $replier?->id, reviewFeedback: $reviewFeedback);
            FollowUpPendingComment::whereIn('id', $ids)->delete();

            return;
        }

        $child = $factory->create($parent, $instructions, 'github', authorName: $authorName, replier: $replier, reviewFeedback: $reviewFeedback, answerOnly: ! $mayChange);

        if ($child === null) {
            // PR merged/closed — decline politely.
            $installationId = (int) config('yak.channels.github.installation_id');
            $prNumber = (int) ($parent->pr_number ?? 0);

            if ($installationId > 0 && $prNumber > 0) {
                $gitHub->commentOnPullRequest(
                    $installationId,
                    Repository::githubNameFor((string) $parent->repo),
                    $prNumber,
                    "This PR is already merged or closed, so I can't push more changes here. Open a new issue or task and I'll pick it up.",
                );
            }
        }

        // Delete only the buffered comments we processed. Comments that arrived
        // during the run have new IDs not in $ids, so they survive for the next batch.
        FollowUpPendingComment::whereIn('id', $ids)->delete();
    }
}
