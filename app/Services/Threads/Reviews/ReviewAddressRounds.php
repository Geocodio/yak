<?php

namespace App\Services\Threads\Reviews;

use App\Enums\ReviewFailureKind;
use App\Enums\TaskStatus;
use App\Jobs\Threads\FinishAddressRoundJob;
use App\Jobs\Threads\RerequestTeammatesJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadReviewFlow;
use App\Services\Threads\ThreadReviews;

/**
 * The end of an address turn for one pull request: the replies on Yak's own review threads post, the next review round
 * starts, and the teammates who asked for changes are asked again once a round has no must-fix left (or at once when
 * that round stopped on the usage limit). A quick pull request whose every fix was Yak's own suggestion applied as
 * written skips the next round, except where the repository approves pull requests.
 *
 * @phpstan-import-type ReviewRow from ThreadReviews
 */
class ReviewAddressRounds
{
    /**
     * @param  ReviewRow  $row
     */
    public function finish(Thread $thread, ?TaskRun $run, ?User $by, array $row, ?string $sha, ?bool $testsPassed): ReviewAddressRound
    {
        $url = $row['pullRequest']['url'];
        $items = $run === null ? collect() : ReviewAddressItem::query()->where('task_run_id', $run->id)->where('pr_url', $url)->get();
        $fixed = $items->where('status', 'fixed');
        $isApprovalRepository = (Repository::query()->where('slug', $row['pullRequest']['repo'])->first()?->approvalLevel() ?? 1) >= 2;
        $isOwnSuggestionsOnly = $fixed->isNotEmpty() && $items->whereIn('status', [...ReviewAddressItem::OPEN_STATUSES, 'held'])->isEmpty()
            && $fixed->every(fn (ReviewAddressItem $item): bool => $item->as_suggested && ! $item->isFromTeammate());

        $round = ReviewAddressRound::query()->create([
            'thread_id' => $thread->id,
            'task_run_id' => $run?->id,
            'repo' => $row['pullRequest']['repo'],
            'pr_number' => $row['pullRequest']['number'],
            'pr_url' => $url,
            'tier' => $row['tier']['level'] ?? null,
            'state' => $isOwnSuggestionsOnly && ! $isApprovalRepository ? 'skipped' : 'requested',
            'sha' => $sha,
            'tests_passed' => $testsPassed,
            'fixed_count' => $fixed->count(),
            'skipped_count' => $items->whereIn('status', ['skipped', 'wont_fix', 'handled', 'withdrawn'])->count(),
            'open_count' => $items->whereIn('status', [...ReviewAddressItem::OPEN_STATUSES, 'held'])->count(),
            'teammates' => array_values(array_map(fn (array $teammate): string => $teammate['login'], array_filter($row['teammates'], fn (array $teammate): bool => $teammate['state'] === 'changes_requested'))),
        ]);

        ActionRuns::startAndDispatch($thread, "address-round:{$round->id}", $by, fn (ActionRun $actionRun) => FinishAddressRoundJob::dispatch($actionRun->id, $round->id));
        ThreadPageRevision::bump($thread->id);

        return $round;
    }

    /**
     * A review task of a pull request ended. When an address round waits on it, the teammates are asked again once the
     * round left no must-fix, or at once with a note when the review stopped on the usage limit.
     */
    public function reviewEnded(YakTask $review): void
    {
        if (! ThreadReviewFlow::enabled() || (string) $review->pr_url === '') {
            return;
        }

        $round = ReviewAddressRound::query()->where('pr_url', $review->pr_url)->where('state', 'requested')->whereNull('rerequested_at')->latest('id')->first();

        if ($round === null || $round->created_at === null || ($review->created_at !== null && $review->created_at->lessThan($round->created_at))) {
            return;
        }

        $isLimit = $review->status === TaskStatus::Failed && $review->failure_kind === ReviewFailureKind::UsageLimit;

        if ($review->status !== TaskStatus::Success && ! $isLimit) {
            return;
        }

        $thread = Thread::query()->withoutGlobalScopes()->find($round->thread_id);
        $row = $thread === null ? null : app(ThreadReviews::class)->rowFor($thread, $round->pr_number, $round->repo);

        if ($isLimit || ($row !== null && $row['counts']['mustFix'] === 0)) {
            RerequestTeammatesJob::dispatch($round->id, $isLimit);
        } else {
            $round->update(['state' => 'done']);
        }
    }
}
