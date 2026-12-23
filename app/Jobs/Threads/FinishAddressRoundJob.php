<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService;
use App\Models\ActionRun;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewSkip;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\Thread;
use App\Services\ReviewCoverage;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\ReviewReplyBody;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Support\Str;
use Throwable;

/**
 * The end of an address turn for one pull request, after Yak pushed: posts the replies on Yak's own review threads
 * ("Fixed in <sha>" or the won't-fix reason) and records them on the comment rows, stores each won't-fix with the hash
 * of its lines and resolves its thread, then starts the next review round, or asks the teammates again when the round is skipped.
 */
class FinishAddressRoundJob extends ThreadActionJob
{
    /** GitHub can show the old head of a pull request for most of a minute after a push. */
    public const PUSH_SHOWS_MINUTES = 2;

    public function __construct(int $actionRunId, public readonly int $roundId)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'GitHub could not be reached. The replies and the next review did not go out.';
    }

    protected function perform(ActionRun $run): void
    {
        $round = ReviewAddressRound::query()->findOrFail($this->roundId);
        $repository = Repository::query()->where('slug', $round->repo)->firstOrFail();
        $github = app(AppService::class);
        $installationId = (int) config('yak.channels.github.installation_id');
        $repoFullName = (string) $repository->github_full_name;

        $run->heartbeat('Posting the replies on Yak\'s review threads');
        $items = ReviewAddressItem::query()
            ->where('task_run_id', $round->task_run_id)
            ->where('pr_url', $round->pr_url)
            ->where(fn ($query) => $query
                ->where(fn ($finding) => $finding->where('kind', ReviewAddressItem::KIND_FINDING)->whereIn('status', ['fixed', 'wont_fix']))
                // A teammate hears a fix by itself; a "won't fix" waits for a person.
                ->orWhere(fn ($teammate) => $teammate->where('kind', '!=', ReviewAddressItem::KIND_FINDING)->where('status', 'fixed')))
            ->where(fn ($query) => $query->whereNull('reply_status')->orWhereIn('reply_status', ['ready', 'failed']))
            ->get();

        $isLimited = ReviewReplyBody::isLimited(Thread::query()->withoutGlobalScopes()->find($round->thread_id), $round->repo);

        foreach ($items as $item) {
            $this->answer($github, $installationId, $repoFullName, $round, $item, $isLimited);
        }

        if ($round->state === 'requested') {
            $run->heartbeat('Starting the next review round');
            // A GitHub error throws, so the run fails and can be retried; only a missing pull request reads as not open.
            $pullRequest = $github->getPullRequestOrFail($installationId, $repoFullName, $round->pr_number);
            $isOpen = $pullRequest !== null && ($pullRequest['state'] ?? null) === 'open' && isset($pullRequest['head']['sha']);
            $reviewedSha = PrReview::query()->withoutGlobalScopes()->where('pr_url', $round->pr_url)->latest('id')->value('commit_sha_reviewed');

            if ($isOpen && ! self::showsPush($round, (string) $pullRequest['head']['sha'], $reviewedSha)) {
                if ($round->created_at?->greaterThan(now()->subMinutes(self::PUSH_SHOWS_MINUTES)) === true) {
                    $this->isWaiting = true;
                    self::dispatch($run->id, $round->id)->delay(10);

                    return;
                }

                // Nothing was pushed since the last review, so a new one would read the same commit again.
                if ($pullRequest['head']['sha'] === $reviewedSha) {
                    $round->update(['state' => 'done']);
                    $isOpen = false;
                }
            }

            // The head needs no review of its own, so none would end the round: the teammates are asked now.
            if ($isOpen && app(ReviewCoverage::class)->coversHead($repository, $pullRequest)) {
                $round->update(['state' => 'skipped']);
                $isOpen = false;
            }

            // Yak may not review this head (a draft, reviews off): nothing would end the round, so ask the teammates now. In
            // any other case a review is queued already, or the loop starts one.
            if ($isOpen && app(ReviewLoop::class)->startReview($repository, $pullRequest) === null && PrReviewSkip::query()->where('pr_url', $round->pr_url)->where('head_sha', $pullRequest['head']['sha'])->exists()) {
                $round->update(['state' => 'skipped']);
            }
        }

        if ($round->state === 'skipped') {
            RerequestTeammatesJob::dispatchSync($round->id, false);
        }

        ThreadPageRevision::bump($round->thread_id);
    }

    /**
     * Whether GitHub shows the commit the turn pushed. A review that starts before that reads the code without the fixes.
     */
    private static function showsPush(ReviewAddressRound $round, string $head, ?string $reviewedSha): bool
    {
        return filled($round->sha) ? str_starts_with($head, $round->sha) : $head !== $reviewedSha;
    }

    private function answer(AppService $github, int $installationId, string $repoFullName, ReviewAddressRound $round, ReviewAddressItem $item, bool $isLimited): void
    {
        $isWontFix = $item->status === 'wont_fix';
        $sha = $item->sha ?? $round->sha;
        $body = ReviewReplyBody::for($item, $sha, $isLimited);

        if ($item->kind !== ReviewAddressItem::KIND_FINDING) {
            $this->answerTeammate($github, $installationId, $repoFullName, $round, $item, $body);

            return;
        }

        $finding = PrReviewFinding::query()->find($item->subjectId());

        if ($finding === null) {
            return;
        }

        if ($isWontFix) {
            $content = $sha === null ? null : rescue(fn (): ?string => $github->getFileContents($installationId, $repoFullName, $finding->file_path, $sha), null, false);
            $content === null ? $finding->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]) : $finding->markWontFix($content);
        }

        $comment = $finding->comment;
        $status = $isWontFix ? PrReviewFinding::STATUS_WONT_FIX : 'fixed';

        if ($comment === null) {
            $finding->update(['resolution_status' => $status]);
            $item->update(['reply_status' => 'posted']);

            return;
        }

        try {
            $reply = $github->replyToReviewComment($installationId, $repoFullName, $round->pr_number, (int) $comment->github_comment_id, $body);
        } catch (Throwable $exception) {
            report($exception);
            $item->update(['reply_status' => 'failed', 'reply_error' => Str::limit($exception->getMessage(), 250)]);

            return;
        }

        $replyId = isset($reply['id']) ? (int) $reply['id'] : null;
        // What an earlier review said about it is out of date: the next one judges the fix.
        $comment->update(['resolution_reply_github_id' => $replyId, 'resolution_status' => $status, 'resolved_in_review_id' => null]);
        $item->update(['reply_status' => 'posted', 'reply_github_id' => $replyId, 'reply_body' => $body]);

        // A won't-fix answer settles the thread; a fix waits for the next review to confirm it.
        if ($isWontFix) {
            $github->resolveReviewThreadsOf($installationId, $repoFullName, $round->pr_number, [(int) $comment->github_comment_id]);
        }
    }

    /**
     * "Fixed in <sha>" to a teammate: a reply in their review thread, or a pull request comment for a review body.
     */
    private function answerTeammate(AppService $github, int $installationId, string $repoFullName, ReviewAddressRound $round, ReviewAddressItem $item, string $body): void
    {
        $teammateThread = $item->kind === ReviewAddressItem::KIND_TEAMMATE_THREAD ? PrTeammateReviewThread::query()->find($item->subjectId()) : null;

        try {
            if ($teammateThread !== null) {
                $reply = $github->replyToReviewComment($installationId, $repoFullName, $round->pr_number, $teammateThread->github_comment_id, $body);
                $replyId = isset($reply['id']) ? (int) $reply['id'] : null;
            } else {
                $github->commentOnPullRequestOrFail($installationId, $repoFullName, $round->pr_number, ($item->author_login === null ? '' : "@{$item->author_login} ") . $body);
                $replyId = null;
            }
        } catch (Throwable $exception) {
            report($exception);
            $item->update(['reply_status' => 'failed', 'reply_error' => Str::limit($exception->getMessage(), 250)]);

            return;
        }

        $item->update(['reply_status' => 'posted', 'reply_github_id' => $replyId, 'reply_body' => $body]);
    }
}
