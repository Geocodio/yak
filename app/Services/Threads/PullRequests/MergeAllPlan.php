<?php

namespace App\Services\Threads\PullRequests;

use App\Enums\RepositoryRole;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Services\Stacks\FinishedWithoutPullRequest;
use App\Services\Threads\ThreadStateRule;
use Illuminate\Support\Collection;

/**
 * Which pull requests "Merge all" takes: the open ones that passed Yak's review, their checks and the reviews they need.
 * One that is not ready holds back only what the plan, or a reason for the merge order, merges after it. Read from
 * stored facts; GitHub decides again at the merge itself.
 *
 * @phpstan-type MergeAllShape array{isIncluded: bool, waitsFor: ?string}
 */
class MergeAllPlan
{
    /** The repository wants no review of Yak's here, so none is missing. */
    private const array REVIEWED = ['ready', 'off', 'skipped'];

    /**
     * `waitsFor` names what a ready pull request must merge after: `#12`, or the name of a part without a pull request yet.
     *
     * @param  Collection<int, ThreadRepository>  $rows  the pull requests of the merge menu, in merge order
     * @param  array<int, string>  $reviewKeys  the key of each review status, by row id
     * @return array<int, MergeAllShape> the open pull requests, by row id
     */
    public function for(Thread $thread, Collection $rows, array $reviewKeys): array
    {
        $parts = $thread->rootThread()->plan?->currentParts() ?? new Collection;
        // The menu of a sub-thread does not list the pull requests of the other parts.
        $elsewhere = $parts->pluck('child_thread_id')->filter()->diff($rows->pluck('thread_id'));
        $known = $elsewhere->isEmpty() ? $rows : $rows->concat(ThreadRepository::query()->whereIn('thread_id', $elsewhere)->where('role', '!=', RepositoryRole::Context->value)->whereNotNull('pull_request_url')->orderBy('id')->get());
        $included = [];
        $previous = null;
        $plan = [];

        foreach ($rows as $row) {
            if (! $row->hasOpenPullRequest()) {
                continue;
            }

            $isReady = self::isMergeable($row) && in_array($reviewKeys[$row->id] ?? null, self::REVIEWED, true);
            $waitsFor = $isReady ? $this->waitsFor($row, $known, $parts, $included, $previous) : null;
            $plan[$row->id] = ['isIncluded' => $isReady && $waitsFor === null, 'waitsFor' => $waitsFor];

            if ($plan[$row->id]['isIncluded']) {
                $included[] = $row->pull_request_url;
            }

            $previous = $row;
        }

        return $plan;
    }

    /**
     * Whether GitHub's last word lets this pull request merge now. Load the check settings of the rows first
     * ({@see ThreadRepository::loadChecksSettings()}).
     */
    public static function isMergeable(ThreadRepository $row): bool
    {
        return $row->hasOpenPullRequest() && ! $row->pull_request_is_draft && $row->pull_request_head_sha !== null && ThreadStateRule::canMergeNow([
            'state' => 'open',
            'ciStatus' => PullRequestLinkData::fromRow($row)['ciStatus'],
            'mergeableState' => $row->pull_request_mergeable_state,
            'hasRequiredChecks' => (bool) $row->base_has_required_checks,
            'isYakReviewRunning' => false,
            'isYakFixing' => false,
            'hasOpenReviewFindings' => false,
            'isReviewedByViewer' => false,
            'isReviewRequestedFromViewer' => false,
            'hasChangesRequested' => false,
            'requestedReviewers' => [],
        ]);
    }

    /**
     * @param  Collection<int, ThreadRepository>  $rows  the pull requests of every part
     * @param  Collection<int, ThreadPlanPart>  $parts
     * @param  list<string|null>  $included  the URLs of the pull requests before this one that merge; two threads can hold the same one
     * @param  ThreadRepository|null  $previous  the open pull request before this one in the merge order
     */
    private function waitsFor(ThreadRepository $row, Collection $rows, Collection $parts, array $included, ?ThreadRepository $previous): ?string
    {
        $part = $parts->firstWhere('child_thread_id', $row->thread_id);

        // No part says what comes first, but a reason for the order means that this one needs the one before it.
        if ($part === null) {
            return $row->merge_reason !== null && $previous !== null && ! in_array($previous->pull_request_url, $included, true) ? "#{$previous->pull_request_number}" : null;
        }

        foreach ($parts->whereIn('key', $part->merge_after ?? []) as $earlierPart) {
            $earlier = $rows->where('thread_id', $earlierPart->child_thread_id);
            $open = $earlier->first(fn (ThreadRepository $other): bool => $other->hasOpenPullRequest() && ! in_array($other->pull_request_url, $included, true));

            if ($open !== null) {
                return "#{$open->pull_request_number}";
            }

            if ($earlier->isEmpty() && ($earlierPart->childThread === null || FinishedWithoutPullRequest::isPullRequestToCome($earlierPart->childThread, new Collection))) {
                return $earlierPart->name;
            }
        }

        return null;
    }
}
