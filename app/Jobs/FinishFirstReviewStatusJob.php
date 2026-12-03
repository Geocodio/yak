<?php

namespace App\Jobs;

use App\Models\PrReview;
use App\Services\DeepReview\FirstReviewStatus;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Makes the status-line edit of a plain first review that could not take the review's body lock in time.
 * A busy lock throws, so the job runs again after its backoff. An edit already made is not made again.
 */
class FinishFirstReviewStatusJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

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

        $status->finishPlain($review, $this->state);
    }
}
