<?php

namespace App\Jobs\Threads;

use App\Services\Threads\Reviews\ReviewLoop;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Decides and starts the next step of one pull request's review loop. Every trigger (a review that ended, an answer, a
 * press, a comment, the sweep) dispatches it; one waiting copy per pull request is enough.
 */
class AdvanceReviewLoopJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** A lock whose job was lost must not stop the loop for good. */
    public int $uniqueFor = 300;

    public function __construct(public readonly string $pullRequestUrl)
    {
        $this->onQueue('yak-interactive');
    }

    public function uniqueId(): string
    {
        return $this->pullRequestUrl;
    }

    public function handle(ReviewLoop $loop): void
    {
        $loop->advance($this->pullRequestUrl);
    }
}
