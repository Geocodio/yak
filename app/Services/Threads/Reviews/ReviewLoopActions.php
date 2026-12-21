<?php

namespace App\Services\Threads\Reviews;

use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\StartReviewOfHeadJob;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;

/**
 * What a person presses for a whole pull request: Fix everything, Continue after a stop, Review again. A press writes
 * what it needs and wakes the loop; nothing here waits for GitHub.
 */
class ReviewLoopActions
{
    public function __construct(
        private readonly ReviewLoop $loop,
        private readonly ThreadReviews $reviews,
        private readonly ReviewAddressItems $items,
    ) {}

    /**
     * @param  'fix_all'|'continue'|'review'  $action
     *
     * @throws ThreadActionRefused
     */
    public function run(Thread $thread, ThreadRepository $row, string $action, ?User $person = null): void
    {
        $url = (string) $row->pull_request_url;
        $review = $this->reviews->rowFor($thread, (int) $row->pull_request_number, $row->repo);

        match ($action) {
            'continue' => $this->assertMayContinue($row, $review),
            'review' => $this->assertMayReview($thread, $row, $review),
            default => null,
        };

        // A finding that came back stops the loop again at once, unless a person asks for its fix.
        if ($action === 'fix_all' && $person !== null) {
            foreach ($this->loop->returnedItems($this->loop->itemsToFix($row)) as $key) {
                $this->items->request($thread, $person, $url, $key, 'fix');
            }
        }

        // The loop takes every other open item by itself, so Fix everything only lifts a stop and starts it.
        $this->loop->personActed($url, advances: $action !== 'review', restartsCount: $action !== 'review');

        if ($action === 'review') {
            StartReviewOfHeadJob::dispatch($url);
        }

        ThreadPageRevision::bump($thread->id);
    }

    /**
     * @param  array<string, mixed>|null  $review
     *
     * @throws ThreadActionRefused
     */
    private function assertMayContinue(ThreadRepository $row, ?array $review): void
    {
        $next = $this->loop->nextStep($row);

        if ($next['step'] !== 'stop') {
            throw self::refused('Yak is not stopped.');
        }

        if ($row->thread !== null && $this->loop->blockedBecause($row->thread) === 'usage_limit') {
            throw self::refused('Claude is still at its usage limit. Continue after the reset.');
        }

        $resetsAt = $next['reason'] === 'usage_limit' ? ($review['failure']['resetsAt'] ?? null) : null;

        if ($resetsAt !== null && now()->lessThan(CarbonImmutable::parse($resetsAt))) {
            throw self::refused('Claude is at its usage limit until ' . CarbonImmutable::parse($resetsAt)->toDayDateTimeString() . ' UTC. Continue then.');
        }
    }

    /**
     * @param  array<string, mixed>|null  $review
     *
     * @throws ThreadActionRefused
     */
    private function assertMayReview(Thread $thread, ThreadRepository $row, ?array $review): void
    {
        if ($row->review_fix_run_id !== null || ReviewLoop::isFixTurn(ThreadTurns::activeTurn($thread))) {
            throw self::refused('Yak is fixing. The next review starts when it is done.');
        }

        if ($review === null) {
            throw self::refused('There is no review to run again.');
        }

        if (in_array($review['state'], ['queued', 'reviewing', 'deep_running'], true)) {
            throw self::refused('A review of this pull request is already running.');
        }
    }

    private static function refused(string $sentence): ThreadActionRefused
    {
        return new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, $sentence, [], 422);
    }
}
