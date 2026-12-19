<?php

use App\Enums\ThreadState;
use App\Services\Threads\ThreadStateRule;
use Carbon\CarbonImmutable;

function stateFacts(array $overrides = []): array
{
    return [
        'isOpen' => true,
        'closedAt' => null,
        'isClosedByPullRequests' => false,
        'needsYouLabel' => null,
        'isWorking' => false,
        'isQueued' => false,
        'isFixingConflicts' => false,
        'isWalkthroughRendering' => false,
        'isOwner' => true,
        'ownerName' => 'Sam',
        'waitForOthersText' => null,
        'lastActivityAt' => CarbonImmutable::parse('2026-12-16 09:00'),
        'dustAfterDays' => 7,
        'pullRequests' => [],
        'childStates' => [],
        ...$overrides,
    ];
}

function statePullRequest(array $overrides = []): array
{
    return [
        'state' => 'open',
        'ciStatus' => 'passing',
        'mergeableState' => 'clean',
        'hasRequiredChecks' => true,
        'isYakReviewRunning' => false,
        'isReviewedByViewer' => false,
        'isReviewRequestedFromViewer' => false,
        'hasChangesRequested' => false,
        'requestedReviewers' => [],
        ...$overrides,
    ];
}

function decideState(array $facts): array
{
    return ThreadStateRule::decide($facts, CarbonImmutable::parse('2026-12-16 12:00'));
}

it('decides each state for the viewer', function (array $facts, ThreadState $state, ?string $subline) {
    $decision = decideState($facts);

    expect($decision['state'])->toBe($state)
        ->and($decision['subline'])->toBe($subline);
})->with([
    'a question for the viewer' => [stateFacts(['needsYouLabel' => 'Asks you: which curve?', 'isWorking' => true]), ThreadState::NeedsYou, 'Asks you: which curve?'],
    'a teammate asks for a review' => [stateFacts(['isOwner' => false, 'pullRequests' => [statePullRequest(['isReviewRequestedFromViewer' => true])]]), ThreadState::ReviewForYou, 'Review requested'],
    'conflicts keep the checks from starting' => [stateFacts(['pullRequests' => [statePullRequest(['ciStatus' => 'pending', 'mergeableState' => 'dirty'])]]), ThreadState::YourTurn, 'Conflicts'],
    'conflicts that Yak works on' => [stateFacts(['isFixingConflicts' => true, 'pullRequests' => [statePullRequest(['mergeableState' => 'dirty'])]]), ThreadState::Working, 'Fixing merge conflicts'],
    'conflicts on a draft' => [stateFacts(['pullRequests' => [statePullRequest(['state' => 'draft', 'ciStatus' => 'pending', 'mergeableState' => 'dirty'])]]), ThreadState::YourTurn, 'Conflicts'],
    'own pull request with green checks' => [stateFacts(['pullRequests' => [statePullRequest()]]), ThreadState::ReviewForYou, 'Checks passed · your review'],
    'reviewed and mergeable' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true])]]), ThreadState::ReadyToMerge, 'You approved'],
    'reviewed with an optional failure' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'ciStatus' => 'failing', 'mergeableState' => 'unstable'])]]), ThreadState::ReadyToMerge, 'You approved · 1 optional failed'],
    'a review requested while a turn runs' => [stateFacts(['isOwner' => false, 'isWorking' => true, 'pullRequests' => [statePullRequest(['isReviewRequestedFromViewer' => true])]]), ThreadState::Working, null],
    'a review requested while Yak reviews' => [stateFacts(['isOwner' => false, 'pullRequests' => [statePullRequest(['isReviewRequestedFromViewer' => true, 'isYakReviewRunning' => true])]]), ThreadState::ChecksRunning, 'Yak reviewing'],
    'reviewed but a check fails on a branch that requires none' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'ciStatus' => 'failing', 'mergeableState' => 'unstable', 'hasRequiredChecks' => false])]]), ThreadState::YourTurn, 'Checks failed'],
    'reviewed but changes requested' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'hasChangesRequested' => true])]]), ThreadState::YourTurn, 'Changes requested'],
    'reviewed but the branch is behind' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'mergeableState' => 'behind'])]]), ThreadState::YourTurn, 'Branch behind'],
    'no pull request yet' => [stateFacts(), ThreadState::YourTurn, null],
    'a green draft' => [stateFacts(['pullRequests' => [statePullRequest(['state' => 'draft'])]]), ThreadState::YourTurn, 'Draft · checks passed'],
    'changes requested' => [stateFacts(['pullRequests' => [statePullRequest(['hasChangesRequested' => true])]]), ThreadState::YourTurn, 'Changes requested'],
    'a required check fails' => [stateFacts(['pullRequests' => [statePullRequest(['ciStatus' => 'failing', 'mergeableState' => 'blocked'])]]), ThreadState::YourTurn, 'Checks failed'],
    'a failure on a branch that requires no checks' => [stateFacts(['pullRequests' => [statePullRequest(['ciStatus' => 'failing', 'mergeableState' => 'unstable', 'hasRequiredChecks' => false])]]), ThreadState::YourTurn, 'Checks failed'],
    'a turn runs' => [stateFacts(['isWorking' => true, 'pullRequests' => [statePullRequest()]]), ThreadState::Working, null],
    'queued' => [stateFacts(['isQueued' => true]), ThreadState::Working, 'Queued'],
    'checks pending' => [stateFacts(['pullRequests' => [statePullRequest(['ciStatus' => 'pending'])]]), ThreadState::ChecksRunning, 'Checks running'],
    'Yak still reviewing holds the review' => [stateFacts(['pullRequests' => [statePullRequest(['isYakReviewRunning' => true])]]), ThreadState::ChecksRunning, 'Yak reviewing'],
    'the walkthrough still renders' => [stateFacts(['isWalkthroughRendering' => true, 'pullRequests' => [statePullRequest()]]), ThreadState::ChecksRunning, 'Rendering walkthrough'],
    'checks and the walkthrough both pending' => [stateFacts(['isWalkthroughRendering' => true, 'pullRequests' => [statePullRequest(['ciStatus' => 'pending'])]]), ThreadState::ChecksRunning, 'Checks running · rendering walkthrough'],
    'a requested review waits for the walkthrough' => [stateFacts(['isOwner' => false, 'isWalkthroughRendering' => true, 'pullRequests' => [statePullRequest(['isReviewRequestedFromViewer' => true])]]), ThreadState::ChecksRunning, 'Rendering walkthrough'],
    'a walkthrough without a pull request' => [stateFacts(['isWalkthroughRendering' => true]), ThreadState::YourTurn, null],
    'GitHub has not decided yet' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'mergeableState' => null])]]), ThreadState::ChecksRunning, 'Checking with GitHub'],
    'another approval required' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'mergeableState' => 'blocked', 'requestedReviewers' => ['ana']])]]), ThreadState::WaitingOnOthers, 'Review by ana'],
    'a question for someone else' => [stateFacts(['waitForOthersText' => 'Asks Sam: which curve?']), ThreadState::WaitingOnOthers, 'Asks Sam: which curve?'],
    'another person\'s turn' => [stateFacts(['isOwner' => false]), ThreadState::WaitingOnOthers, 'Waiting on Sam'],
    'another person\'s ready pull request' => [stateFacts(['isOwner' => false, 'pullRequests' => [statePullRequest(['isReviewedByViewer' => true])]]), ThreadState::WaitingOnOthers, 'Waiting on Sam'],
    'merged within a day' => [stateFacts(['isOpen' => false, 'isClosedByPullRequests' => true, 'closedAt' => CarbonImmutable::parse('2026-12-16 08:00'), 'pullRequests' => [statePullRequest(['state' => 'merged'])]]), ThreadState::Merged, 'Merged'],
    'one merged, one closed' => [stateFacts(['isOpen' => false, 'isClosedByPullRequests' => true, 'closedAt' => CarbonImmutable::parse('2026-12-16 08:00'), 'pullRequests' => [statePullRequest(['state' => 'merged']), statePullRequest(['state' => 'closed'])]]), ThreadState::Merged, '1 merged, 1 closed'],
    'merged two days ago' => [stateFacts(['isOpen' => false, 'isClosedByPullRequests' => true, 'closedAt' => CarbonImmutable::parse('2026-12-14 08:00'), 'pullRequests' => [statePullRequest(['state' => 'merged'])]]), ThreadState::Closed, null],
]);

it('waits for every pull request before calling a family ready to merge', function () {
    $decision = decideState(stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true]), statePullRequest(['state' => 'draft'])]]));

    expect($decision['state'])->toBe(ThreadState::YourTurn);
});

it('takes the most urgent sub-thread state, but not a sub-thread that is ready', function () {
    $urgent = decideState(stateFacts(['isOwner' => false, 'childStates' => [ThreadState::NeedsYou, ThreadState::Working]]));
    $ready = decideState(stateFacts(['childStates' => [ThreadState::ReadyToMerge], 'pullRequests' => [statePullRequest(['state' => 'draft'])]]));

    expect($urgent['state'])->toBe(ThreadState::NeedsYou)
        ->and($urgent['subline'])->toBe('1 of 2 sub-threads · needs you')
        ->and($ready['state'])->toBe(ThreadState::YourTurn);
});

it('lets a thread collect dust only in the quiet states', function () {
    $old = CarbonImmutable::parse('2026-12-06 12:00');

    expect(decideState(stateFacts(['lastActivityAt' => $old]))['isDusty'])->toBeTrue()
        ->and(decideState(stateFacts(['lastActivityAt' => $old]))['idleDays'])->toBe(10)
        ->and(decideState(stateFacts(['lastActivityAt' => $old, 'dustAfterDays' => 14]))['isDusty'])->toBeFalse()
        ->and(decideState(stateFacts(['lastActivityAt' => $old, 'dustAfterDays' => 0]))['isDusty'])->toBeFalse()
        ->and(decideState(stateFacts(['lastActivityAt' => $old, 'needsYouLabel' => 'Asks you']))['isDusty'])->toBeFalse()
        ->and(decideState(stateFacts(['lastActivityAt' => $old, 'pullRequests' => [statePullRequest(['isReviewedByViewer' => true])]]))['isDusty'])->toBeFalse();
});
