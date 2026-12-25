<?php

namespace App\Actions;

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\StoppedReviews;
use App\Services\ReviewCoverage;
use App\Services\Threads\ThreadReviewFlow;

class StartSecondRound
{
    public function __construct(private readonly EnqueuePrReview $enqueuePrReview) {}

    /**
     * Reviews what is new when the developer signals that fixes are ready:
     * the repository is at approval level 2 or higher, Yak's latest standing
     * review had findings, and the current head has not been reviewed yet.
     * The trigger is threads_resolved or quiet_period.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    public function handle(Repository $repository, array $pullRequest, string $trigger): bool
    {
        if (($pullRequest['state'] ?? 'open') !== 'open'
            || $this->enqueuePrReview->skipReason($repository, $pullRequest) !== null) {
            return false;
        }

        $prUrl = (string) $pullRequest['html_url'];

        if ($repository->approvalLevel() < 2) {
            return false;
        }

        // A thread's address turn asks for the next round; a quiet period never does. No automatic trigger retries a
        // review that stopped.
        if (($trigger === 'quiet_period' && ThreadReviewFlow::holds($prUrl)) || $this->lastReviewStopped($prUrl)) {
            return false;
        }

        $latest = PrReview::query()
            ->where('pr_url', $prUrl)
            ->whereNull('dismissed_at')
            ->latest('id')
            ->first();

        if ($latest === null || ! $this->hadFindings($latest)) {
            return false;
        }

        $alreadyReviewed = PrReview::query()
            ->where('pr_url', $prUrl)
            ->where('commit_sha_reviewed', (string) $pullRequest['head']['sha'])
            ->exists();

        if ($alreadyReviewed || app(ReviewCoverage::class)->coversHead($repository, $pullRequest)) {
            return false;
        }

        return $this->enqueuePrReview->dispatchReReview($repository, $pullRequest) !== null;
    }

    /**
     * Answers a `/yak review` comment at any approval level: reviews the commits Yak has not read
     * yet, those of a review that stopped before finishing too. Null when a review starts, otherwise
     * the sentence that tells the person why none did. A stopped review starts again only on this comment, so
     * a usage limit that resets does not set off every stopped review at once.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    public function forComment(Repository $repository, array $pullRequest): ?string
    {
        if (($pullRequest['state'] ?? 'open') !== 'open') {
            return 'No review started: this pull request is closed.';
        }

        $skipReason = $this->enqueuePrReview->skipReason($repository, $pullRequest);

        if ($skipReason !== null) {
            return "No review started: {$skipReason}.";
        }

        $prUrl = (string) $pullRequest['html_url'];
        $headSha = (string) ($pullRequest['head']['sha'] ?? '');

        if ($this->lastReviewStopped($prUrl)) {
            return $this->enqueuePrReview->dispatchReReview($repository, $pullRequest) !== null
                ? null
                : 'A review of this commit is already running.';
        }

        $reviewedHead = PrReview::query()
            ->where('pr_url', $prUrl)
            ->where('commit_sha_reviewed', $headSha)
            ->whereNull('dismissed_at')
            ->exists();

        if ($reviewedHead) {
            return 'I already reviewed ' . substr($headSha, 0, 7) . ', and nothing was pushed since. Push a new commit and ask again.';
        }

        return $this->enqueuePrReview->dispatchReReview($repository, $pullRequest) !== null
            ? null
            : 'A review of this commit is already running.';
    }

    /**
     * Whether Yak's last review task for the pull request failed, so no review of it stands for that run, or its
     * Claude account stopped the deep review after the first one was posted.
     */
    public function lastReviewStopped(string $prUrl): bool
    {
        $task = YakTask::query()
            ->withoutGlobalScopes()
            ->where('mode', TaskMode::Review)
            ->where('pr_url', $prUrl)
            ->latest('id')
            ->first();

        return $task !== null && ($task->status === TaskStatus::Failed || in_array(
            TaskRun::query()->where('yak_task_id', $task->id)->latest('id')->value('error_subtype'),
            StoppedReviews::REASONS,
            true,
        ));
    }

    /**
     * The review records how many findings it parsed, so findings that
     * landed outside the diff and have no comment row still count.
     */
    private function hadFindings(PrReview $review): bool
    {
        return (int) ($review->risk_assessment['findings_count'] ?? 0) > 0
            || $review->comments()->exists();
    }
}
