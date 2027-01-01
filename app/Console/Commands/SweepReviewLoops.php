<?php

namespace App\Console\Commands;

use App\Enums\RepositoryRole;
use App\Jobs\SyncPullRequestReviewThreadsJob;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Jobs\Threads\FinishFixTurnJob;
use App\Models\PrReview;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadTurns;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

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

    /** A release must not ask GitHub about every pull request in the same minute. */
    private const SYNCS_PER_SWEEP = 3;

    private const BACKLOG_KEY = 'review-loops:backlog';

    /** How long a backlog pull request gets to start before the next one does. */
    private const BACKLOG_START_MINUTES = 5;

    private const BACKLOG_RETRY_HOURS = 6;

    /** How often a pull request with nothing to do is looked at; events wake the loop in between. */
    private const IDLE_MINUTES = 5;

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
            ->filter(fn (?ThreadRepository $row): bool => $row !== null && ! in_array($row->review_stopped_for, ReviewLoop::STOPS_THAT_HOLD_REVIEWS, true))
            ->values();

        $this->finishLostTurns();
        $this->syncTeammates($rows);
        $steps = [];

        foreach ($rows as $row) {
            $idleKey = "review-loops:idle:{$row->id}:" . $row->updated_at?->getTimestamp();
            $steps[$row->id] = Cache::has($idleKey) ? ['step' => 'none', 'reason' => null, 'at' => null] : $loop->nextStep($row);

            if ($steps[$row->id]['step'] === 'none' || ($steps[$row->id]['step'] === 'stop' && $row->review_stopped_for !== null)) {
                Cache::add($idleKey, true, now()->addMinutes(self::IDLE_MINUTES));
            }
        }

        $isBacklogBusy = $rows->contains(fn (ThreadRepository $row): bool => (ReviewLoop::isBacklog($row) || $row->review_rounds !== null) && $steps[$row->id]['step'] === 'wait' && in_array($steps[$row->id]['reason'], ['review_running', 'turn_running', 'finishing'], true));

        foreach ($rows as $row) {
            $step = $steps[$row->id]['step'];

            // The loop stores this stop, so it holds when the thread goes on after the reset.
            if ($step === 'stop' && $row->thread !== null && $loop->isStoppedByUsageLimit($row->thread, $steps[$row->id])) {
                AdvanceReviewLoopJob::dispatch((string) $row->pull_request_url);
            }

            if (! in_array($step, ['fix', 'review'], true)) {
                continue;
            }

            if (! ReviewLoop::isBacklog($row)) {
                AdvanceReviewLoopJob::dispatch((string) $row->pull_request_url);

                continue;
            }

            // Only a pull request Yak opened, and not one that ended after its last review.
            $endedAfterReview = $row->pull_request_closed_at !== null && ($row->pull_request_closed_at->greaterThan(PrReview::query()->withoutGlobalScopes()->where('pr_url', $row->pull_request_url)->max('created_at') ?? '1970-01-01'));

            if ($endedAfterReview || ! $row->pull_request_opened_by_yak || $isBacklogBusy) {
                continue;
            }

            // One that does not start stays a backlog row: it gets its next turn later, so the ones behind it go on.
            if (Cache::has(self::BACKLOG_KEY) || ! Cache::add(self::BACKLOG_KEY . ":{$row->id}", true, now()->addHours(self::BACKLOG_RETRY_HOURS))) {
                continue;
            }

            Cache::put(self::BACKLOG_KEY, true, now()->addMinutes(self::BACKLOG_START_MINUTES));
            AdvanceReviewLoopJob::dispatch((string) $row->pull_request_url);
        }

        return self::SUCCESS;
    }

    /**
     * What people said on a pull request that was never read whole, and feedback without a stored verdict on its author,
     * such as feedback stored before the loop existed: it is read from GitHub.
     *
     * @param  Collection<int, ThreadRepository>  $rows
     */
    private function syncTeammates(Collection $rows): void
    {
        $urls = $rows->pluck('pull_request_url');
        $unknown = PrTeammateReview::query()->whereIn('pr_url', $urls)->whereNull('author_permitted')->distinct()->pluck('pr_url')
            ->merge(PrTeammateReviewThread::query()->whereIn('pr_url', $urls)->whereNull('author_permitted')->distinct()->pluck('pr_url'))
            ->merge($rows->whereNull('feedback_synced_at')->pluck('pull_request_url'))->unique();

        $left = self::SYNCS_PER_SWEEP;

        foreach ($rows->whereIn('pull_request_url', $unknown) as $row) {
            if ($left > 0 && Cache::add("review-loops:teammates:{$row->id}", true, now()->addHour())) {
                $left--;
                SyncPullRequestReviewThreadsJob::dispatch(Repository::githubNameFor($row->repo), (int) $row->pull_request_number);
            }
        }
    }

    private function finishLostTurns(): void
    {
        $runIds = ThreadRepository::query()->whereNotNull('review_fix_run_id')->pluck('review_fix_run_id')->unique();

        TaskRun::query()->whereIn('id', $runIds)->whereNotIn('turn_state', ThreadTurns::ACTIVE_STATES)
            ->where(fn ($runs) => $runs->whereNull('finished_at')->orWhere('finished_at', '<', now()->subMinutes(self::FINISH_MINUTES)))
            ->pluck('id')->each(fn (int $id) => FinishFixTurnJob::dispatch($id));
    }
}
