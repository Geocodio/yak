<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService;
use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\User;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Support\Str;
use Throwable;

/**
 * Posts a reply to a teammate, as the Yak app, after a person clicked Post on the "ready to post" card. The reply names
 * the person who decided. In a review thread it is a reply there; otherwise, or when asked, it is a pull request comment.
 */
class PostReviewReplyJob extends ThreadActionJob
{
    public const REFUSED = "GitHub didn't take the reply.";

    public static function kind(int $itemId): string
    {
        return "review-reply:{$itemId}";
    }

    public function __construct(int $actionRunId, public readonly int $itemId, public readonly int $deciderId, public readonly bool $asComment = false)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return self::REFUSED;
    }

    protected function perform(ActionRun $run): void
    {
        $item = ReviewAddressItem::query()->findOrFail($this->itemId);
        $decider = User::query()->find($this->deciderId);
        $installationId = (int) config('yak.channels.github.installation_id');
        $repoFullName = Repository::githubNameFor($item->repo);
        $teammateThread = $item->kind === ReviewAddressItem::KIND_TEAMMATE_THREAD ? PrTeammateReviewThread::query()->find($item->subjectId()) : null;
        $body = trim((string) $item->reply_body) . ($decider === null ? '' : "\n\n_Decided by {$decider->name} in Yak._");
        $github = app(AppService::class);

        $item->update(['reply_status' => 'posting', 'reply_error' => null, 'reply_decided_by_user_id' => $decider?->id]);
        ThreadPageRevision::bump($item->thread_id);
        $run->heartbeat('Posting the reply on GitHub');

        try {
            if ($teammateThread !== null && ! $this->asComment) {
                $reply = $github->replyToReviewComment($installationId, $repoFullName, $item->pr_number, $teammateThread->github_comment_id, $body);
                $replyId = isset($reply['id']) ? (int) $reply['id'] : null;
            } else {
                $github->commentOnPullRequestOrFail($installationId, $repoFullName, $item->pr_number, ($item->author_login === null ? '' : "@{$item->author_login} ") . $body);
                $replyId = null;
            }
        } catch (Throwable $exception) {
            report($exception);
            $item->update(['reply_status' => 'failed', 'reply_error' => Str::limit($exception->getMessage(), 250)]);
            ThreadPageRevision::bump($item->thread_id);

            throw new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, self::REFUSED);
        }

        $item->update(['reply_status' => 'posted', 'reply_github_id' => $replyId]);
        ThreadPageRevision::bump($item->thread_id);
    }
}
