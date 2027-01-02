<?php

namespace App\Services\Threads;

use App\Enums\ThreadState;
use Carbon\CarbonInterface;

/**
 * Decides the state of one thread for one viewer from facts Yak already holds. Pure: no queries, no clock
 * except the `now` it is given, so every surface (sidebar, app API, MCP, desktop menu, the change record)
 * gets the same answer.
 *
 * @phpstan-type PullRequestFacts array{
 *     state: 'open'|'draft'|'merged'|'closed',
 *     ciStatus: 'pending'|'passing'|'failing'|'no_answer'|'none',
 *     mergeableState: string|null,
 *     hasRequiredChecks: bool,
 *     isYakReviewRunning: bool,
 *     isYakFixing: bool,
 *     hasOpenReviewFindings: bool,
 *     isReviewedByViewer: bool,
 *     isReviewRequestedFromViewer: bool,
 *     hasChangesRequested: bool,
 *     requestedReviewers: list<string>,
 * }
 * @phpstan-type Facts array{
 *     isOpen: bool,
 *     closedAt: CarbonInterface|null,
 *     isClosedByPullRequests: bool,
 *     needsYouLabel: string|null,
 *     isWorking: bool,
 *     isQueued: bool,
 *     isAwaitingChecks: bool,
 *     hasOpenCard: bool,
 *     hasUnfinishedWork: bool,
 *     hasNewReply: bool,
 *     remainingWork: string|null,
 *     unfinishedLine: string|null,
 *     isRecordingWalkthrough: bool,
 *     isFixingConflicts: bool,
 *     computerLine: string|null,
 *     isOnOwnComputer: bool,
 *     isOwner: bool,
 *     ownerName: string|null,
 *     waitForOthersText: string|null,
 *     feedbackLine: string|null,
 *     lastActivityAt: CarbonInterface|null,
 *     dustAfterDays: int,
 *     pullRequests: list<PullRequestFacts>,
 *     childStates: list<ThreadState>,
 * }
 * @phpstan-type Decision array{state: ThreadState, isDusty: bool, idleDays: int|null, subline: string|null}
 */
class ThreadStateRule
{
    /** How long a thread that its merged pull requests closed stays in the list. */
    public const MERGED_HOURS = 24;

    /** GitHub's verdicts that let a pull request merge now. `unstable` means only checks that are not required fail. */
    private const MERGEABLE = ['clean', 'unstable', 'has_hooks'];

    /**
     * @param  Facts  $facts
     * @return Decision
     */
    public static function decide(array $facts, CarbonInterface $now): array
    {
        [$state, $subline] = self::stateOf($facts, $now);
        $idleDays = $facts['lastActivityAt'] === null ? null : (int) floor($facts['lastActivityAt']->diffInDays($now, true));
        $isDusty = $facts['isOpen'] && $state->canCollectDust() && $facts['dustAfterDays'] > 0 && $idleDays !== null && $idleDays >= $facts['dustAfterDays'];

        return ['state' => $state, 'isDusty' => $isDusty, 'idleDays' => $idleDays, 'subline' => $subline];
    }

    /**
     * @param  Facts  $facts
     * @return array{0: ThreadState, 1: string|null}
     */
    private static function stateOf(array $facts, CarbonInterface $now): array
    {
        if (! $facts['isOpen']) {
            $isRecent = $facts['closedAt'] !== null && $facts['closedAt']->greaterThan($now->copy()->subHours(self::MERGED_HOURS));
            $mergedLine = $facts['isClosedByPullRequests'] && $isRecent ? self::mergedLine($facts['pullRequests']) : null;

            return $mergedLine === null ? [ThreadState::Closed, null] : [ThreadState::Merged, $mergedLine];
        }

        $own = self::ownState($facts);
        // Without a live pull request or a card, the thread names nothing to act on: it is only idle, and goes on once its sub-threads report.
        $isIdle = in_array($own[0], [ThreadState::YourTurn, ThreadState::Merged], true) && self::livePullRequests($facts) === [] && ! $facts['hasOpenCard'];
        // The main row takes the most urgent child state. Ready to merge and Merged need every pull request,
        // and the family's pull requests already decide those, so a child's say on them does not count. A child on a
        // computer says nothing about where the main thread is. Only a child that asks the viewer for an answer takes the main row out of Teleported.
        $urgentChild = null;

        foreach ($facts['childStates'] as $childState) {
            if (in_array($childState, [ThreadState::ReadyToMerge, ThreadState::Teleported, ThreadState::Merged, ThreadState::Closed], true)) {
                continue;
            }

            if ($own[0] === ThreadState::Teleported && $childState !== ThreadState::NeedsYou) {
                continue;
            }

            if ($urgentChild === null || $childState->priority() < $urgentChild->priority()) {
                $urgentChild = $childState;
            }
        }

        // An idle thread ranks as the turn of the viewer, also when it is merged.
        $ownPriority = $isIdle ? ThreadState::YourTurn->priority() : $own[0]->priority();

        if ($urgentChild !== null && $urgentChild->priority() < $ownPriority) {
            return [$urgentChild, self::childSubline($facts['childStates'], $urgentChild)];
        }

        if ($isIdle) {
            foreach ([ThreadState::Working, ThreadState::ChecksRunning] as $state) {
                if (in_array($state, $facts['childStates'], true)) {
                    return [$state, null];
                }
            }

            // A family is not done while one of its sub-threads waits for somebody.
            if ($own[0] === ThreadState::Merged && in_array(ThreadState::WaitingOnOthers, $facts['childStates'], true)) {
                return [ThreadState::WaitingOnOthers, self::childSubline($facts['childStates'], ThreadState::WaitingOnOthers)];
            }
        }

        return $own;
    }

    /**
     * @param  Facts  $facts
     * @return array{0: ThreadState, 1: string|null}
     */
    private static function ownState(array $facts): array
    {
        if ($facts['needsYouLabel'] !== null) {
            return [ThreadState::NeedsYou, $facts['needsYouLabel']];
        }

        $live = self::livePullRequests($facts);
        $ready = array_values(array_filter($live, fn (array $pr): bool => $pr['state'] === 'open'));
        $requested = array_filter($ready, fn (array $pr): bool => $pr['isReviewRequestedFromViewer'] && ! $pr['isReviewedByViewer']);

        // Yak does nothing on a thread that a computer has, so its checks and its pull request are up to that person.
        if ($facts['isOnOwnComputer']) {
            return [ThreadState::Teleported, $facts['computerLine']];
        }

        if ($facts['computerLine'] !== null && $requested === []) {
            return [ThreadState::WaitingOnOthers, $facts['computerLine']];
        }

        // A run on the thread is about to change the head commit, so reviewing or merging now would be early.
        if ($facts['isWorking'] || $facts['isQueued']) {
            return [ThreadState::Working, $facts['isQueued'] ? 'Queued' : ($facts['isRecordingWalkthrough'] ? 'Recording walkthrough' : null)];
        }

        if ($facts['isFixingConflicts']) {
            return [ThreadState::Working, 'Fixing merge conflicts'];
        }

        // Between two turns of the review loop nothing runs, but the next fix is about to change the head commit.
        if (array_filter($live, fn (array $pr): bool => $pr['isYakFixing']) !== []) {
            return [ThreadState::Working, 'Fixing feedback'];
        }

        // Somebody waits for an answer of the owner, also while the checks run.
        if ($facts['isOwner'] && $facts['feedbackLine'] !== null) {
            return [ThreadState::YourTurn, $facts['feedbackLine']];
        }

        // GitHub starts no checks on a pull request with conflicts, so there is nothing to wait for.
        $isCiPending = $facts['isAwaitingChecks'] || array_filter($live, fn (array $pr): bool => $pr['ciStatus'] === 'pending' && $pr['mergeableState'] !== 'dirty') !== [];
        $isYakReviewing = array_filter($live, fn (array $pr): bool => $pr['isYakReviewRunning']) !== [];

        if ($isCiPending || $isYakReviewing) {
            $parts = array_keys(array_filter(['CI is running' => $isCiPending, 'Yak is checking' => $isYakReviewing]));

            return [ThreadState::ChecksRunning, ucfirst(implode(' · ', $parts))];
        }

        if ($requested !== []) {
            return [ThreadState::ReviewForYou, 'Review requested'];
        }

        if ($facts['isOwner'] && $ready !== []) {
            $unreviewed = array_filter($ready, fn (array $pr): bool => self::hasPassedRequiredChecks($pr) && ! $pr['isReviewedByViewer'] && ! $pr['hasChangesRequested']);

            if ($unreviewed !== []) {
                return [ThreadState::ReviewForYou, 'CI passed · your review'];
            }

            $isEveryOneReady = $live === $ready && array_filter($ready, fn (array $pr): bool => ! (
                $pr['isReviewedByViewer']
                && ! $pr['hasChangesRequested']
                && ! $pr['hasOpenReviewFindings']
                && $pr['requestedReviewers'] === []
                && self::hasPassedRequiredChecks($pr)
                && in_array($pr['mergeableState'], self::MERGEABLE, true)
            )) === [];

            if ($isEveryOneReady) {
                $optional = count(array_filter($ready, fn (array $pr): bool => $pr['ciStatus'] === 'failing'));

                return [ThreadState::ReadyToMerge, $optional === 0 ? 'You approved' : "You approved · {$optional} optional failed"];
            }
        }

        if ($facts['waitForOthersText'] !== null) {
            return [ThreadState::WaitingOnOthers, $facts['waitForOthersText']];
        }

        // Everything merged and nothing left: the thread is done, also when a person or its agent keeps it open.
        if ($live === [] && $facts['remainingWork'] === null && ! $facts['hasOpenCard'] && ! $facts['hasUnfinishedWork'] && ! $facts['hasNewReply']) {
            $mergedLine = self::mergedLine($facts['pullRequests']);

            if ($mergedLine !== null) {
                return [ThreadState::Merged, $mergedLine];
            }
        }

        if (! $facts['isOwner']) {
            return [ThreadState::WaitingOnOthers, $facts['ownerName'] === null ? null : "Waiting on {$facts['ownerName']}"];
        }

        if ($live === []) {
            return [ThreadState::YourTurn, $facts['remainingWork'] === null ? $facts['unfinishedLine'] : "Still to do: {$facts['remainingWork']}"];
        }

        $hasChangesRequested = array_filter($live, fn (array $pr): bool => $pr['hasChangesRequested']) !== [];
        $hasFailingChecks = array_filter($live, fn (array $pr): bool => ! self::hasPassedRequiredChecks($pr)) !== [];
        $hasOpenFindings = array_filter($live, fn (array $pr): bool => $pr['hasOpenReviewFindings']) !== [];
        $hasDraft = count($ready) < count($live);
        $hasConflicts = array_filter($live, fn (array $pr): bool => $pr['mergeableState'] === 'dirty') !== [];
        $isBehind = array_filter($ready, fn (array $pr): bool => $pr['mergeableState'] === 'behind') !== [];
        $isUnknownToGitHub = array_filter($ready, fn (array $pr): bool => in_array($pr['mergeableState'], [null, 'unknown'], true)) !== [];

        return match (true) {
            $hasChangesRequested => [ThreadState::YourTurn, 'Changes requested'],
            $hasConflicts => [ThreadState::YourTurn, 'Conflicts'],
            $hasFailingChecks => [ThreadState::YourTurn, 'CI failed'],
            $hasOpenFindings => [ThreadState::YourTurn, 'Yak found problems'],
            $isBehind => [ThreadState::YourTurn, 'Branch behind'],
            $hasDraft => [ThreadState::YourTurn, 'Draft · CI passed'],
            $isUnknownToGitHub => [ThreadState::ChecksRunning, 'Checking with GitHub'],
            default => [ThreadState::WaitingOnOthers, self::reviewersLine($ready)],
        };
    }

    /**
     * The pull requests that are neither merged nor closed.
     *
     * @param  Facts  $facts
     * @return list<PullRequestFacts>
     */
    private static function livePullRequests(array $facts): array
    {
        return array_values(array_filter($facts['pullRequests'], fn (array $pr): bool => $pr['state'] === 'open' || $pr['state'] === 'draft'));
    }

    /**
     * How the pull requests ended; null when none was merged.
     *
     * @param  list<PullRequestFacts>  $pullRequests
     */
    private static function mergedLine(array $pullRequests): ?string
    {
        $counts = array_count_values(array_column($pullRequests, 'state'));
        $merged = $counts['merged'] ?? 0;
        $closed = $counts['closed'] ?? 0;

        return match (true) {
            $merged === 0 => null,
            $closed === 0 => 'Merged',
            default => "{$merged} merged, {$closed} closed",
        };
    }

    /**
     * Whether GitHub lets this pull request merge now: a mergeable verdict and no required check failing.
     *
     * @param  PullRequestFacts  $pr
     */
    public static function canMergeNow(array $pr): bool
    {
        return in_array($pr['mergeableState'], self::MERGEABLE, true) && self::hasPassedRequiredChecks($pr);
    }

    /**
     * Whether the checks that block a merge passed. A failing check counts as passed only when the base branch
     * requires checks and GitHub still lets the pull request merge, so the failure is one of the optional checks.
     *
     * @param  PullRequestFacts  $pr
     */
    private static function hasPassedRequiredChecks(array $pr): bool
    {
        return match ($pr['ciStatus']) {
            'passing', 'none' => true,
            'failing' => $pr['hasRequiredChecks'] && $pr['mergeableState'] === 'unstable',
            default => false,
        };
    }

    /**
     * @param  list<PullRequestFacts>  $pullRequests
     */
    private static function reviewersLine(array $pullRequests): string
    {
        $reviewers = array_values(array_unique(array_merge(...array_map(fn (array $pr): array => $pr['requestedReviewers'], $pullRequests ?: [['requestedReviewers' => []]]))));

        return match (count($reviewers)) {
            0 => 'Needs another approval',
            1 => "Review by {$reviewers[0]}",
            default => "Review by {$reviewers[0]} and " . (count($reviewers) - 1) . ' more',
        };
    }

    /**
     * @param  list<ThreadState>  $childStates
     */
    private static function childSubline(array $childStates, ThreadState $state): string
    {
        $count = count(array_filter($childStates, fn (ThreadState $childState): bool => $childState === $state));

        return $count . ' of ' . count($childStates) . ' sub-threads · ' . str_replace('ci ', 'CI ', strtolower($state->label()));
    }
}
