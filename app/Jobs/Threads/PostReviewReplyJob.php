<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\GitHubAsPerson;
use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\RecordThreadStatesJob;
use App\Models\ActionRun;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\User;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sends a reply to somebody who commented on a pull request, from the GitHub account of the person who pressed Send. In a
 * review thread it is a reply there; otherwise, or when asked, it is a comment on the pull request. It never goes out as
 * Yak: without a GitHub account the text waits until the person connects one.
 */
class PostReviewReplyJob extends ThreadActionJob
{
    public const REFUSED = 'GitHub did not take your reply.';

    public const NO_ANSWER = 'GitHub did not answer.';

    /** GitHub's clock and ours can differ, so the search for a sent reply starts a little earlier. */
    private const CLOCK_MINUTES = 5;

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
        $person = User::query()->findOrFail($this->deciderId);
        $item = $this->claim($person);

        if ($item === null) {
            return;
        }

        ThreadPageRevision::bump($item->thread_id);
        $run->heartbeat('Posting your reply on GitHub');

        try {
            $id = $this->post($item, $person, $run);
        } catch (GitHubNeedsToken $exception) {
            $this->keep($item, 'needs_token', $exception->getMessage(), 'ready');
        } catch (GitHubRequestFailed) {
            $this->keep($item, 'no_answer', self::NO_ANSWER);
        }

        $item->update(['reply_status' => 'posted', 'reply_github_id' => $id]);
        $this->tellPages($item);
    }

    /**
     * The row with the text this job sends, or null when the reply is there already. A press takes the row under the same
     * lock, so the text and the person who signs it always belong together.
     *
     * @throws ThreadActionRefused
     */
    private function claim(User $person): ?ReviewAddressItem
    {
        return DB::transaction(function () use ($person): ?ReviewAddressItem {
            $item = ReviewAddressItem::query()->lockForUpdate()->findOrFail($this->itemId);

            if ($item->reply_status === 'posted') {
                return null;
            }

            // The text on the row belongs to the last person who pressed Send. A late job of somebody else must not sign it.
            if ($item->reply_decided_by_user_id !== null && $item->reply_decided_by_user_id !== $person->id) {
                throw new ThreadActionRefused('refused', 'Somebody else sent a reply here.');
            }

            $item->update(['reply_status' => 'posting', 'reply_error' => null, 'reply_decided_by_user_id' => $person->id]);

            return $item;
        });
    }

    /**
     * @return int the id of the comment on GitHub
     *
     * @throws GitHubNeedsToken
     * @throws GitHubRequestFailed
     */
    private function post(ReviewAddressItem $item, User $person, ActionRun $run): int
    {
        $github = app(GitHubAsPerson::class);
        $repoFullName = Repository::githubNameFor($item->repo);
        $thread = $item->kind === ReviewAddressItem::KIND_TEAMMATE_THREAD && ! $this->asComment ? PrTeammateReviewThread::query()->find($item->subjectId()) : null;
        $body = trim((string) $item->reply_body);

        if ($thread === null && $item->author_login !== null && ! str_starts_with($body, "@{$item->author_login}")) {
            $body = "@{$item->author_login} {$body}";
        }

        // GitHub can have taken an earlier try whose answer never arrived.
        $earlier = ActionRun::query()->where('subject_type', $run->subject_type)->where('subject_id', $run->subject_id)->where('kind', $run->kind)->whereKeyNot($run->id)->oldest('id')->first();
        $sent = $earlier === null ? null : $github->findOwnComment($person, $repoFullName, $item->pr_number, $body, $earlier->created_at->subMinutes(self::CLOCK_MINUTES), $thread?->github_comment_id, $this->otherReplies($item));

        if ($sent !== null) {
            return $sent;
        }

        $outcome = $thread === null
            ? $github->commentOnPullRequest($person, $repoFullName, $item->pr_number, $body)
            : $github->replyToReviewComment($person, $repoFullName, $item->pr_number, $thread->github_comment_id, $body);

        if ($outcome['id'] !== null) {
            return $outcome['id'];
        }

        if ($outcome['status'] >= 500) {
            throw new GitHubRequestFailed(self::NO_ANSWER);
        }

        $this->keep($item, 'refused', (string) ($outcome['message'] ?? self::REFUSED));
    }

    /**
     * The comments on GitHub that other replies of this pull request became.
     *
     * @return list<int>
     */
    private function otherReplies(ReviewAddressItem $item): array
    {
        return array_values(ReviewAddressItem::query()->where('pr_url', $item->pr_url)->whereKeyNot($item->id)->whereNotNull('reply_github_id')->pluck('reply_github_id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * The thread list says whether a reply waits or did not post, so the open sidebars hear of it too.
     */
    private function tellPages(ReviewAddressItem $item): void
    {
        ThreadPageRevision::bump($item->thread_id);
        RecordThreadStatesJob::dispatchFor($item->thread_id);
    }

    /**
     * Keeps the text for another try and ends the run with the reason.
     *
     * @throws ThreadActionRefused
     */
    private function keep(ReviewAddressItem $item, string $reason, string $error, string $status = 'failed'): never
    {
        $item->update(['reply_status' => $status, 'reply_error' => Str::limit($error, 250)]);
        $this->tellPages($item);

        throw new ThreadActionRefused($reason, $reason === 'refused' ? self::REFUSED : $error);
    }
}
