<?php

namespace App\Jobs;

use App\Enums\FeedbackIntent;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Models\PrTeammateReview;
use App\Services\Threads\Reviews\FeedbackNotices;
use App\Services\Threads\Reviews\FeedbackReader;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadPageRevision;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Reads what the last sync of a pull request stored: what each new comment asks, and then who has to hear about it. A
 * model answers, which takes a while, so it does not run with the webhooks, and not behind the reviews, which hold their
 * workers for up to an hour. One reading of a pull request at a time: the next one finds what the first one read and does
 * not pay for it again.
 */
class ReadPullRequestFeedbackJob implements ShouldQueue
{
    use Queueable;

    /** Each wait for another reading counts as a try. */
    public int $tries = 60;

    public int $maxExceptions = 3;

    public int $timeout = 300;

    /**
     * @param  int  $since  when the sync began, as a Unix time
     * @param  bool  $hasNew  whether somebody who may start Yak wrote something that was not stored yet
     * @param  bool  $isCatchUp  whether the sync only completed what was stored, so the loop starts by its own order
     */
    public function __construct(public readonly string $prUrl, public readonly string $repo, public readonly int $since, public readonly bool $hasNew, public readonly bool $isCatchUp)
    {
        $this->onQueue('yak-interactive');
    }

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->prUrl))->releaseAfter(10)->expireAfter($this->timeout + 30)];
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(FeedbackReader $reader, FeedbackNotices $notices, ReviewLoop $loop): void
    {
        $since = CarbonImmutable::createFromTimestamp($this->since);
        $reader->read($this->prUrl, $this->repo);

        ThreadPageRevision::bumpForPullRequest($this->prUrl);
        rescue(fn () => app(ReviewAddressFlow::class)->teammatesChanged($this->prUrl));
        $hasNew = $this->hasNew || $this->hasNewRequestInReview($since);

        if ($hasNew) {
            rescue(fn () => $loop->teammateActed($this->prUrl));
        }

        if (! $this->isCatchUp || $hasNew) {
            rescue(fn () => AdvanceReviewLoopJob::dispatch($this->prUrl));
        }

        rescue(fn () => $notices->send($this->prUrl, $this->repo, $since));
    }

    /**
     * A review that only comments can still ask for something in its text, which shows after the reading.
     */
    private function hasNewRequestInReview(CarbonImmutable $since): bool
    {
        return PrTeammateReview::query()->where('pr_url', $this->prUrl)->where('state', 'commented')->where('author_permitted', true)
            ->whereIn('intent', [FeedbackIntent::Request->value, FeedbackIntent::Question->value])
            ->where('created_at', '>=', $since)->where('submitted_at', '>=', $since->subHours(FeedbackReader::HISTORY_HOURS))->exists();
    }
}
