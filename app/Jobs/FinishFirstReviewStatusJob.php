<?php

namespace App\Jobs;

use App\Models\PrReview;
use App\Services\DeepReview\FirstReviewStatus;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Makes the status-line edit of a plain first review that could not take the review's body lock in time.
 * A busy lock throws and a refused edit releases the job, so it runs again after its backoff. An edit already
 * made is not made again.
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

        if ($review === null || ! isset($review->graphics['first'])) {
            return;
        }

        // A refused edit is tried again within the job's tries; a busy lock throws and is retried the same way.
        if (! $status->finishPlain($review, $this->state) && $this->attempts() < $this->tries) {
            $this->release($this->backoff[$this->attempts() - 1] ?? 300);
        }
    }
}
