<?php

namespace App\Jobs\Threads;

use App\Actions\EnqueuePrReview;
use App\Channels\GitHub\AppService;
use App\Models\ActionRun;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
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
            ->where('kind', ReviewAddressItem::KIND_FINDING)
            ->whereIn('status', ['fixed', 'wont_fix'])
            ->where(fn ($query) => $query->whereNull('reply_status')->orWhereIn('reply_status', ['ready', 'failed']))
            ->get();

        foreach ($items as $item) {
            $this->answer($github, $installationId, $repoFullName, $round, $item);
        }

        if ($round->state === 'requested') {
            $run->heartbeat('Starting the next review round');
            // A GitHub error throws, so the run fails and can be retried; only a missing pull request reads as not open.
            $pullRequest = $github->getPullRequestOrFail($installationId, $repoFullName, $round->pr_number);
            $isOpen = $pullRequest !== null && ($pullRequest['state'] ?? null) === 'open' && isset($pullRequest['head']['sha']);

            // No review starts (a draft, reviews off, one already queued at this head): nothing would end the round, so ask the teammates now.
            if ($isOpen && app(EnqueuePrReview::class)->dispatchReReview($repository, $pullRequest) === null) {
                $round->update(['state' => 'skipped']);
            }
        }

        if ($round->state === 'skipped') {
            RerequestTeammatesJob::dispatchSync($round->id, false);
        }

        ThreadPageRevision::bump($round->thread_id);
    }

    private function answer(AppService $github, int $installationId, string $repoFullName, ReviewAddressRound $round, ReviewAddressItem $item): void
    {
        $finding = PrReviewFinding::query()->find($item->subjectId());

        if ($finding === null) {
            return;
        }

        $isWontFix = $item->status === 'wont_fix';
        $sha = $item->sha ?? $round->sha;

        if ($isWontFix) {
            $content = $sha === null ? null : rescue(fn (): ?string => $github->getFileContents($installationId, $repoFullName, $finding->file_path, $sha), null, false);
            $content === null ? $finding->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]) : $finding->markWontFix($content);
        }

        $body = $item->reply_body ?? ($isWontFix
            ? 'Not fixing this: ' . ($item->why ?? 'decided in the thread.')
            : 'Fixed' . ($sha === null ? '' : ' in ' . Str::substr($sha, 0, 7)) . ($item->why === null ? '.' : ": {$item->why}"));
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
        $comment->update(['resolution_reply_github_id' => $replyId, 'resolution_status' => $status]);
        $item->update(['reply_status' => 'posted', 'reply_github_id' => $replyId, 'reply_body' => $body]);

        // A won't-fix answer settles the thread; a fix waits for the next review to confirm it.
        if ($isWontFix) {
            $github->resolveReviewThreadsOf($installationId, $repoFullName, $round->pr_number, [(int) $comment->github_comment_id]);
        }
    }
}
