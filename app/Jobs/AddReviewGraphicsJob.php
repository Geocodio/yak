<?php

namespace App\Jobs;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\PullRequestChangeReport;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Services\PullRequestDescription\DescriptionImages;
use App\Services\PullRequestDescription\DescriptionSections;
use App\Services\PullRequestDescription\RiskReporter;
use App\Services\ReviewGraphics\ReviewBodyComposer;
use App\Services\ReviewGraphics\ReviewItem;
use App\Services\ReviewGraphics\ReviewPills;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Puts the graphics into a plain review that Yak posted as text: the verdict card, the pill table and, on a
 * first review of a pull request Yak did not open, the risk map and the files changed map. It draws what is
 * missing, then edits the review once with the body built from the stored state. A part that cannot be drawn
 * stays in its text form, and a review that was dismissed, replaced or whose pull request closed is left alone.
 * Running it again changes nothing.
 */
class AddReviewGraphicsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Lock timeouts release the job too, so there is room for them besides the one wait for comment ids. */
    public int $tries = 6;

    /**
     * Drawing: two card renders, the pills (a 60 second budget that one render can overrun) and four map renders,
     * each up to 30 seconds; then a lock wait of 10 seconds and up to four GitHub calls of up to 30 seconds each.
     */
    public int $timeout = 600;

    /** @var list<int> */
    public array $backoff = [30, 60, 120, 300, 600];

    /** How long the job waits for the status-line edit of the same review before it tries again later. */
    private const LOCK_WAIT_SECONDS = 10;

    /** How long the job waits once for the inline comment ids of a review that was just posted. */
    private const COMMENT_IDS_DELAY_SECONDS = 20;

    /**
     * @param  'first'|'deep'  $which
     * @param  array<string, mixed>|null  $state  the review's graphics state, stored by the job when the row has none yet
     */
    public function __construct(
        public readonly int $prReviewId,
        public readonly string $which,
        public readonly ?array $state = null,
    ) {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return "{$this->prReviewId}:{$this->which}";
    }

    public function handle(GitHubAppService $github, DescriptionImages $images, ReviewPills $pills, RiskReporter $riskReporter): void
    {
        $review = PrReview::find($this->prReviewId);
        $repository = $review === null ? null : Repository::where('slug', $review->repo)->first();

        if ($review === null || $repository === null || ! $this->isStillCurrent($review)
            || $repository->settings()->reviewCommentStyle() !== 'plain') {
            return;
        }

        $installationId = (int) config('yak.channels.github.installation_id');

        try {
            $pullRequest = $github->getPullRequestOrFail($installationId, $repository->github_full_name, (int) $review->pr_number);
        } catch (\Throwable $exception) {
            // Could not read the pull request: that is not the same as closed.
            $this->retryLater('the pull request could not be read: ' . $exception->getMessage());

            return;
        }

        if ($pullRequest === null || ($pullRequest['state'] ?? null) !== 'open') {
            return;
        }

        $state = (array) ($review->graphics[$this->which] ?? $this->state ?? []);
        $task = $review->task;
        $commit = (string) ($state['commit'] ?? '');
        $isFinal = ReviewBodyComposer::isFinal($review, $this->which);

        $card = $isFinal && $task !== null
            ? $images->verdict($task, $this->which . '-' . ReviewBodyComposer::shortCommit($state), ReviewBodyComposer::cardProps($state))
            : null;
        $neededPills = $this->pills(ReviewBodyComposer::items($state));
        // A label the pill route cannot serve never becomes a pill: that review keeps the text table for good.
        $hasInvalidPill = array_filter($neededPills, fn (array $pill): bool => ! ReviewPills::isValid($pill[0], $pill[1])) !== [];
        $hasPills = $isFinal && ! $hasInvalidPill && $pills->ensure($neededPills);
        $maps = $this->which === 'first' && ($state['yak_opened'] ?? true) === false && $task !== null && $commit !== ''
            ? $this->maps($github, $images, $riskReporter, $repository, $review, $installationId, $commit)
            : [];

        try {
            $isCurrent = (bool) ReviewBodyComposer::lock($review->id)->block(self::LOCK_WAIT_SECONDS, fn (): bool => $this->edit($review, $github, $installationId, $repository, $isFinal, $card, $hasPills, $maps));
        } catch (LockTimeoutException) {
            $this->retryLater('the body lock is busy');

            return;
        }

        // The card, the maps and the text table are in already; only the pills wait. Pills drawn so far stay on
        // disk, so the next attempt goes on where this one stopped, and edits again only when the body changes.
        if ($isCurrent && $isFinal && ! $hasPills && ! $hasInvalidPill && ! $this->job?->isReleased() && $this->attempts() < $this->tries) {
            $this->retryLater('not every pill could be drawn yet');
        }
    }

    /**
     * Releases the job for another attempt after its backoff, while attempts remain; the last attempt ends
     * quietly, leaving the review as it is.
     */
    private function retryLater(string $reason): void
    {
        if ($this->attempts() >= $this->tries) {
            Log::warning('Gave up adding the graphics to the review', ['review_id' => $this->prReviewId, 'which' => $this->which, 'reason' => $reason]);

            return;
        }

        $this->release($this->backoff[$this->attempts() - 1] ?? 600);
    }

    /**
     * Inside the lock: reads the row again, fills in the comment ids, then stores `applied` and edits the review
     * when the body changes.
     *
     * @param  array{light: string, dark: ?string}|null  $card
     * @param  list<array{image: array{light: string, dark: ?string}, alt: string}>|null  $maps  null when the maps could not be worked out
     */
    private function edit(PrReview $review, GitHubAppService $github, int $installationId, Repository $repository, bool $isFinal, ?array $card, bool $hasPills, ?array $maps): bool
    {
        $review->refresh();

        if (! is_array($review->graphics[$this->which] ?? null) && is_array($this->state)) {
            $review->update(['graphics' => [...($review->graphics ?? []), $this->which => $this->state]]);
        }

        if (! $this->isStillCurrent($review)) {
            return false;
        }

        // The row remembers the one wait for comment ids, so lock timeouts before it do not use it up.
        if ($isFinal && ! $this->fillCommentIds($review) && ($review->graphics[$this->which]['waited_for_comment_ids'] ?? false) !== true
            && $this->attempts() < $this->tries) {
            $graphics = $review->graphics ?? [];
            $graphics[$this->which]['waited_for_comment_ids'] = true;
            $review->update(['graphics' => $graphics]);
            $this->release(self::COMMENT_IDS_DELAY_SECONDS);

            return true;
        }

        $graphics = $review->graphics ?? [];
        $state = (array) ($graphics[$this->which] ?? []);
        $previous = is_array($state['applied'] ?? null) ? $state['applied'] : null;
        $applied = ['card' => $card, 'pills' => $hasPills, 'maps' => $maps ?? ($previous['maps'] ?? []), 'at' => now()->toIso8601String()];
        $reviewId = $state['github_review_id'] ?? null;

        $graphics[$this->which]['applied'] = null;
        $review->graphics = $graphics;
        $textForm = (string) ReviewBodyComposer::compose($review, $this->which);
        $graphics[$this->which]['applied'] = $applied;
        $review->graphics = $graphics;
        $body = (string) ReviewBodyComposer::compose($review, $this->which);

        $isAlreadyApplied = $previous !== null && array_diff_key($previous, ['at' => true]) == array_diff_key($applied, ['at' => true]);

        if ($reviewId === null || $body === $textForm || $isAlreadyApplied) {
            $review->refresh();

            return true;
        }

        // `applied` is stored only once GitHub has the new body, so a run that stops before that is done again.
        $isEdited = false;

        try {
            $isEdited = $github->updatePullRequestReview($installationId, $repository->github_full_name, (int) $review->pr_number, (int) $reviewId, $body);
        } finally {
            if ($isEdited) {
                $review->save();
            } else {
                $review->refresh();
            }
        }

        if (! $isEdited) {
            $this->retryLater('GitHub refused the edit');
        }

        return true;
    }

    /**
     * The row still describes the review on the pull request: it has this review's state, it was not dismissed
     * and no newer review replaced it.
     */
    private function isStillCurrent(PrReview $review): bool
    {
        return (is_array($review->graphics[$this->which] ?? null) || is_array($this->state))
            && $review->dismissed_at === null
            && ! PrReview::query()
                ->where('repo', $review->repo)
                ->where('pr_number', $review->pr_number)
                ->where('id', '>', $review->id)
                ->exists();
    }

    /**
     * Reads the inline comment ids of the review's items again from the stored comments, for the items that
     * have none. False when the review has inline comments and still no item knows its comment.
     */
    private function fillCommentIds(PrReview $review): bool
    {
        $graphics = $review->graphics;
        $items = (array) ($graphics[$this->which]['items'] ?? []);
        $known = array_filter(array_column($items, 'comment_id'));
        $missing = array_filter($items, fn (mixed $item): bool => is_array($item) && ($item['comment_id'] ?? null) === null);

        if ($missing !== []) {
            $comments = PrReviewComment::query()
                ->where('pr_review_id', $review->id)
                ->whereNotNull('github_comment_id')
                ->whereNotIn('github_comment_id', $known)
                ->orderBy('id')
                ->get(['id', 'github_comment_id', 'file_path', 'line_number', 'severity', 'proof_status']);

            foreach (array_keys($missing) as $index) {
                $match = $comments->first(fn (PrReviewComment $comment): bool => $comment->file_path === ($items[$index]['file'] ?? null)
                    && (int) $comment->line_number === (int) ($items[$index]['line'] ?? 0)
                    && self::kindOf($comment) === ($items[$index]['kind'] ?? null));

                if ($match !== null) {
                    $items[$index]['comment_id'] = (int) $match->github_comment_id;
                    $comments = $comments->reject(fn (PrReviewComment $comment): bool => $comment->github_comment_id === $match->github_comment_id);
                }
            }

            if ($items !== ($graphics[$this->which]['items'] ?? [])) {
                $graphics[$this->which]['items'] = $items;
                $review->update(['graphics' => $graphics]);
            }
        }

        return ($graphics[$this->which]['has_inline_comments'] ?? false) !== true
            || array_filter(array_column($items, 'comment_id')) !== [];
    }

    /** The kind of a stored comment: an unproven deep candidate is a question, any other follows its severity. */
    private static function kindOf(PrReviewComment $comment): string
    {
        return $comment->proof_status === 'unproven' ? 'question' : ReviewItem::kindFor((string) $comment->severity);
    }

    /**
     * One pill per kind and line of the items the table can show.
     *
     * @param  list<ReviewItem>  $items
     * @return list<array{0: string, 1: string}>
     */
    private function pills(array $items): array
    {
        $pills = [];
        foreach ($items as $item) {
            if ($item->line !== null && $item->line >= 1 && trim($item->file) !== '' && in_array($item->kind, ReviewPills::KINDS, true)) {
                $pills["{$item->kind}:{$item->line}"] = [$item->kind, "L{$item->line}"];
            }
        }

        return array_values($pills);
    }

    /**
     * The risk map and the files changed map of the reviewed commit, with the alt texts of the description.
     * Null when the files could not be listed.
     *
     * @return list<array{image: array{light: string, dark: ?string}, alt: string}>|null
     */
    private function maps(GitHubAppService $github, DescriptionImages $images, RiskReporter $riskReporter, Repository $repository, PrReview $review, int $installationId, string $commit): ?array
    {
        try {
            $files = array_values($github->listPullRequestFilesOrFail($installationId, $repository->github_full_name, (int) $review->pr_number));
            $riskReport = $riskReporter->report($repository, $files);
            $changeReport = PullRequestChangeReport::fromFiles($files);
            $task = $review->task;

            if ($task === null) {
                return null;
            }

            $risk = $images->risk($task, $commit, $riskReport);
            $changes = $images->changes($task, $commit, $changeReport);
        } catch (\Throwable $exception) {
            Log::warning('Could not draw the maps of the review', ['review_id' => $review->id, 'error' => $exception->getMessage()]);

            return null;
        }

        return array_values(array_filter([
            $risk === null || $riskReport->status === 'failed' ? null : ['image' => $risk, 'alt' => DescriptionSections::riskMapAlt($riskReport)],
            $changes === null ? null : ['image' => $changes, 'alt' => DescriptionSections::filesMapAlt($changeReport)],
        ]));
    }
}
