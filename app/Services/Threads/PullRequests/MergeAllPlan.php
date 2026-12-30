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
 * @phpstan-type MergeAllShape array{isIncluded: bool, waitsFor: ?string, mergesAfter: list<int>}
 */
class MergeAllPlan
{
    /** The repository wants no review of Yak's here, so none is missing. */
    private const array REVIEWED = ['ready', 'off', 'skipped'];

    public function __construct(private readonly MergeOrder $mergeOrder) {}

    /**
     * `waitsFor` names what a ready pull request must merge after: `#12`, or the name of a part without a pull request yet.
     * `mergesAfter` lists the open pull requests of the menu that come before this one, by row id, also when all are ready.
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
        $setThreadIds = $this->mergeOrder->setThreadIds($thread);
        $included = [];
        $previous = null;
        $plan = [];

        foreach ($rows as $row) {
            if (! $row->hasOpenPullRequest()) {
                continue;
            }

            $isReady = self::isMergeable($row) && in_array($reviewKeys[$row->id] ?? null, self::REVIEWED, true);
            $needed = $this->needed($row, $known, $parts, $previous);
            $waitsFor = $isReady ? $this->waitsFor($needed, $included) : null;
            // The pull requests of one set merge in its order; a sub-thread in the main thread's own repository is no part of it.
            $isOfSet = in_array($row->thread_id, $setThreadIds, true);
            $before = $rows->filter(fn (ThreadRepository $other): bool => isset($plan[$other->id])
                && (($isOfSet && in_array($other->thread_id, $setThreadIds, true)) || in_array($other->pull_request_url, array_column($needed, 'url'), true)));
            $mergesAfter = $before->flatMap(fn (ThreadRepository $other): array => [$other->id, ...$plan[$other->id]['mergesAfter']])->unique()->values()->all();
            $plan[$row->id] = ['isIncluded' => $isReady && $waitsFor === null, 'waitsFor' => $waitsFor, 'mergesAfter' => array_values($mergesAfter)];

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
     * What must merge before this pull request and did not yet: open pull requests, and parts whose pull request is still to come.
     *
     * @param  Collection<int, ThreadRepository>  $rows  the pull requests of every part
     * @param  Collection<int, ThreadPlanPart>  $parts
     * @param  ThreadRepository|null  $previous  the open pull request before this one in the merge order
     * @return list<array{name: string, url: ?string}>
     */
    private function needed(ThreadRepository $row, Collection $rows, Collection $parts, ?ThreadRepository $previous): array
    {
        $pullRequest = fn (ThreadRepository $other): array => ['name' => "#{$other->pull_request_number}", 'url' => $other->pull_request_url];
        $part = $parts->firstWhere('child_thread_id', $row->thread_id);

        // No part says what comes first, but a reason for the order means that this one needs the one before it.
        if ($part === null) {
            return $row->merge_reason !== null && $previous !== null ? [$pullRequest($previous)] : [];
        }

        $needed = [];

        foreach ($parts->whereIn('key', $part->merge_after ?? []) as $earlierPart) {
            $earlier = $rows->where('thread_id', $earlierPart->child_thread_id);

            foreach ($earlier->filter(fn (ThreadRepository $other): bool => $other->hasOpenPullRequest()) as $open) {
                $needed[] = $pullRequest($open);
            }

            if ($earlier->isEmpty() && ($earlierPart->childThread === null || FinishedWithoutPullRequest::isPullRequestToCome($earlierPart->childThread, new Collection))) {
                $needed[] = ['name' => $earlierPart->name, 'url' => null];
            }
        }

        return $needed;
    }

    /**
     * @param  list<array{name: string, url: ?string}>  $needed
     * @param  list<string|null>  $included  the URLs of the pull requests before this one that merge; two threads can hold the same one
     */
    private function waitsFor(array $needed, array $included): ?string
    {
        return array_find($needed, fn (array $one): bool => $one['url'] === null || ! in_array($one['url'], $included, true))['name'] ?? null;
    }
}
