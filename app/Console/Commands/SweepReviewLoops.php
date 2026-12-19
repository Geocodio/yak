<?php

namespace App\Console\Commands;

use App\Enums\RepositoryRole;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Models\PrReview;
use App\Models\ThreadRepository;
use App\Services\Threads\Reviews\ReviewLoop;
use Illuminate\Console\Command;

/**
 * Every minute: looks at the pull requests whose loop waits on time or missed an event, and releases the backlog.
 * A pull request the loop has not touched yet joins one at a time, newest first, and only while nothing else of the
 * backlog runs, so a release does not start a fix turn on every open pull request at once.
 */
class SweepReviewLoops extends Command
{
    protected $signature = 'yak:review-loops:sweep';

    protected $description = 'Advance the review loop of pull requests that wait on time, and release the backlog one pull request at a time';

    private function hasTouched(ThreadRepository $row): bool
    {
        return $row->review_rounds !== null || $row->review_acted_at !== null;
    }

    public function handle(ReviewLoop $loop): int
    {
        $rows = ThreadRepository::query()
            ->whereNotNull('pull_request_url')
            ->where('pull_request_state', 'open')
            ->where('role', '!=', RepositoryRole::Context->value)
            ->whereNull('review_stopped_for')
            ->whereHas('thread', fn ($threads) => $threads->withoutGlobalScopes()->where('status', 'open'))
            ->orderByDesc('id')
            ->get();

        $steps = [];

        foreach ($rows as $row) {
            $steps[$row->id] = $loop->nextStep($row);
        }

        $isBacklogBusy = $rows->contains(fn (ThreadRepository $row): bool => $this->hasTouched($row) && $steps[$row->id]['step'] === 'wait' && in_array($steps[$row->id]['reason'], ['review_running', 'turn_running'], true));
        $hasStartedBacklog = false;

        foreach ($rows as $row) {
            $step = $steps[$row->id]['step'];

            if (! in_array($step, ['fix', 'review'], true)) {
                continue;
            }

            // A pull request the loop worked on goes on.
            if ($this->hasTouched($row)) {
                AdvanceReviewLoopJob::dispatch((string) $row->pull_request_url);

                continue;
            }

            // The backlog: only a pull request Yak opened, only while no other one runs, and not one that ended after its last review.
            $isOpenedByYak = $row->pull_request_opened_by_yak;
            $endedAfterReview = $row->pull_request_closed_at !== null && ($row->pull_request_closed_at->greaterThan(PrReview::query()->withoutGlobalScopes()->where('pr_url', $row->pull_request_url)->max('created_at') ?? '1970-01-01'));

            if ($endedAfterReview || ($step === 'fix' && ! $isOpenedByYak) || $isBacklogBusy || $hasStartedBacklog) {
                continue;
            }

            $hasStartedBacklog = true;
            AdvanceReviewLoopJob::dispatch((string) $row->pull_request_url);
        }

        return self::SUCCESS;
    }
}
