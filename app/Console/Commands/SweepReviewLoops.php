<?php

namespace App\Console\Commands;

use App\Enums\RepositoryRole;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Jobs\Threads\FinishFixTurnJob;
use App\Models\PrReview;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadTurns;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Every minute: looks at the pull requests whose loop waits on time or missed an event, and releases the backlog.
 * A pull request from before the loop existed joins one at a time, newest first, and only while the loop works on no
 * other one, so a release does not start a fix turn on every open pull request at once.
 */
class SweepReviewLoops extends Command
{
    protected $signature = 'yak:review-loops:sweep';

    protected $description = 'Advance the review loop of pull requests that wait on time, and release the backlog one pull request at a time';

    /** The after-turn work of a fix turn has its own time limit; past it, the job that finishes the turn was lost. */
    private const FINISH_MINUTES = 35;

    /** Nothing happened on the pull request since the loop exists: its head never moved, no round, no person. */
    private function isBacklog(ThreadRepository $row): bool
    {
        return $row->pull_request_head_moved_at === null && $row->review_rounds === null && $row->review_acted_at === null;
    }

    public function handle(ReviewLoop $loop): int
    {
        $rows = ThreadRepository::query()
            ->whereNotNull('pull_request_url')
            ->where('pull_request_state', 'open')
            ->where('role', '!=', RepositoryRole::Context->value)
            ->whereHas('thread', fn ($threads) => $threads->withoutGlobalScopes()->where('status', 'open'))
            ->orderByDesc('id')
            ->get()
            ->groupBy('pull_request_url')
            ->map(fn (Collection $holders, string $url): ?ThreadRepository => $holders->count() === 1 ? $holders->first() : $loop->rowOf($url))
            ->filter(fn (?ThreadRepository $row): bool => $row !== null && $row->review_stopped_for === null)
            ->values();

        $this->finishLostTurns();
        $steps = [];

        foreach ($rows as $row) {
            $steps[$row->id] = $loop->nextStep($row);
        }

        $isBacklogBusy = $rows->contains(fn (ThreadRepository $row): bool => ($this->isBacklog($row) || $row->review_rounds !== null) && $steps[$row->id]['step'] === 'wait' && in_array($steps[$row->id]['reason'], ['review_running', 'turn_running', 'finishing'], true));
        $hasStartedBacklog = false;

        foreach ($rows as $row) {
            $step = $steps[$row->id]['step'];

            if (! in_array($step, ['fix', 'review'], true)) {
                continue;
            }

            if (! $this->isBacklog($row)) {
                AdvanceReviewLoopJob::dispatch((string) $row->pull_request_url);

                continue;
            }

            // Only a pull request Yak opened, and not one that ended after its last review.
            $endedAfterReview = $row->pull_request_closed_at !== null && ($row->pull_request_closed_at->greaterThan(PrReview::query()->withoutGlobalScopes()->where('pr_url', $row->pull_request_url)->max('created_at') ?? '1970-01-01'));

            if ($endedAfterReview || ! $row->pull_request_opened_by_yak || $isBacklogBusy || $hasStartedBacklog) {
                continue;
            }

            $hasStartedBacklog = true;
            AdvanceReviewLoopJob::dispatch((string) $row->pull_request_url);
        }

        return self::SUCCESS;
    }

    private function finishLostTurns(): void
    {
        $runIds = ThreadRepository::query()->whereNotNull('review_fix_run_id')->pluck('review_fix_run_id')->unique();

        TaskRun::query()->whereIn('id', $runIds)->whereNotIn('turn_state', ThreadTurns::ACTIVE_STATES)
            ->where(fn ($runs) => $runs->whereNull('finished_at')->orWhere('finished_at', '<', now()->subMinutes(self::FINISH_MINUTES)))
            ->pluck('id')->each(fn (int $id) => FinishFixTurnJob::dispatch($id));
    }
}
