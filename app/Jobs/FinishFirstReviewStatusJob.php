<?php

namespace App\Jobs;

use App\Models\PrReview;
use App\Models\Repository;
use App\Services\DeepReview\FirstReviewStatus;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Makes the status-line edit of a plain first review that could not take the review's body lock in time.
 * A busy lock throws and a refused edit releases the job, so it runs again after its backoff. An edit already
 * made is not made again. The last attempt never throws: it logs, and after `failed` it queues the graphics job
 * of the first review, whose edit writes the failed line too.
 */
class FinishFirstReviewStatusJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** A lock wait of 10 seconds, then a token call and a PUT of up to 30 seconds each. */
    public int $timeout = 90;

    /** @var list<int> */
    public array $backoff = [30, 60, 120, 300];

    /**
     * @param  'posted'|'failed'  $state
     */
    public function __construct(
        public readonly int $prReviewId,
        public readonly string $state,
    ) {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return "{$this->prReviewId}:{$this->state}";
    }

    public function handle(FirstReviewStatus $status): void
    {
        $review = PrReview::find($this->prReviewId);

        if ($review === null) {
            return;
        }

        // A review without graphics gets the line above the body it kept, best effort.
        if (! isset($review->graphics['first'])) {
            $repository = Repository::query()->where('slug', $review->repo)->first();
            if ($repository !== null) {
                $status->finish($review, $repository, $this->state);
            }

            return;
        }

        $isLastAttempt = $this->attempts() >= $this->tries;

        try {
            $isDone = $status->finishPlain($review, $this->state);
        } catch (\Throwable $exception) {
            // A busy lock or an error is retried by the queue, except on the last attempt, which ends quietly.
            if (! $isLastAttempt) {
                throw $exception;
            }

            $isDone = false;
        }

        if ($isDone) {
            return;
        }

        if (! $isLastAttempt) {
            $this->release($this->backoff[$this->attempts() - 1] ?? 300);

            return;
        }

        Log::warning('Gave up updating the status line of the first review', ['review_id' => $this->prReviewId, 'state' => $this->state]);

        // The graphics edit takes the failed line from the deep review's state, so it puts the line, the card and the table in.
        if ($this->state === 'failed') {
            try {
                AddReviewGraphicsJob::dispatch($this->prReviewId, 'first');
            } catch (\Throwable $exception) {
                Log::warning('Could not queue the graphics of the first review', ['review_id' => $this->prReviewId, 'error' => $exception->getMessage()]);
            }
        }
    }
}
