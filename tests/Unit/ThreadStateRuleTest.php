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
        'isAwaitingChecks' => false,
        'hasOpenCard' => false,
        'hasUnfinishedWork' => false,
        'hasNewReply' => false,
        'remainingWork' => null,
        'unfinishedLine' => null,
        'isRecordingWalkthrough' => false,
        'isFixingConflicts' => false,
        'computerLine' => null,
        'isOnOwnComputer' => false,
        'isOwner' => true,
        'ownerName' => 'Sam',
        'waitForOthersText' => null,
        'feedbackLine' => null,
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
        'isYakFixing' => false,
        'hasOpenReviewFindings' => false,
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
    'own pull request with green checks' => [stateFacts(['pullRequests' => [statePullRequest()]]), ThreadState::ReviewForYou, 'CI passed · your review'],
    'reviewed and mergeable' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true])]]), ThreadState::ReadyToMerge, 'You approved'],
    'reviewed with an optional failure' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'ciStatus' => 'failing', 'mergeableState' => 'unstable'])]]), ThreadState::ReadyToMerge, 'You approved · 1 optional failed'],
    'a review requested while a turn runs' => [stateFacts(['isOwner' => false, 'isWorking' => true, 'pullRequests' => [statePullRequest(['isReviewRequestedFromViewer' => true])]]), ThreadState::Working, null],
    'a review requested while Yak reviews' => [stateFacts(['isOwner' => false, 'pullRequests' => [statePullRequest(['isReviewRequestedFromViewer' => true, 'isYakReviewRunning' => true])]]), ThreadState::ChecksRunning, 'Yak is checking'],
    'reviewed but a check fails on a branch that requires none' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'ciStatus' => 'failing', 'mergeableState' => 'unstable', 'hasRequiredChecks' => false])]]), ThreadState::YourTurn, 'CI failed'],
    'reviewed but changes requested' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'hasChangesRequested' => true])]]), ThreadState::YourTurn, 'Changes requested'],
    'reviewed but the branch is behind' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'mergeableState' => 'behind'])]]), ThreadState::YourTurn, 'Branch behind'],
    'on the computer of the viewer' => [stateFacts(['isOnOwnComputer' => true, 'computerLine' => 'On sierra']), ThreadState::Teleported, 'On sierra'],
    'on the computer of the viewer, with a pull request to review' => [stateFacts(['isOnOwnComputer' => true, 'computerLine' => 'On sierra', 'pullRequests' => [statePullRequest()]]), ThreadState::Teleported, 'On sierra'],
    'on the computer of the viewer, with failing checks' => [stateFacts(['isOnOwnComputer' => true, 'computerLine' => 'On sierra', 'pullRequests' => [statePullRequest(['ciStatus' => 'failing', 'mergeableState' => 'blocked'])]]), ThreadState::Teleported, 'On sierra'],
    'on the computer of the viewer, with a question' => [stateFacts(['isOnOwnComputer' => true, 'computerLine' => 'On sierra', 'needsYouLabel' => 'Sam asks for access']), ThreadState::NeedsYou, 'Sam asks for access'],
    'on the computer of a teammate' => [stateFacts(['computerLine' => 'On Sam’s computer', 'pullRequests' => [statePullRequest(['ciStatus' => 'pending'])]]), ThreadState::WaitingOnOthers, 'On Sam’s computer'],
    'on the computer of a teammate who asks for a review' => [stateFacts(['isOwner' => false, 'computerLine' => 'On Sam’s computer', 'pullRequests' => [statePullRequest(['isReviewRequestedFromViewer' => true])]]), ThreadState::ReviewForYou, 'Review requested'],
    'no pull request yet' => [stateFacts(), ThreadState::YourTurn, null],
    'the last turn was stopped' => [stateFacts(['unfinishedLine' => 'Stopped']), ThreadState::YourTurn, 'Stopped'],
    'stopped, with work that Yak named as still to do' => [stateFacts(['unfinishedLine' => 'Stopped', 'remainingWork' => 'the settings page']), ThreadState::YourTurn, 'Still to do: the settings page'],
    'stopped, with a pull request that says what to do' => [stateFacts(['unfinishedLine' => 'Stopped', 'pullRequests' => [statePullRequest()]]), ThreadState::ReviewForYou, 'CI passed · your review'],
    'a green draft' => [stateFacts(['pullRequests' => [statePullRequest(['state' => 'draft'])]]), ThreadState::YourTurn, 'Draft · CI passed'],
    'changes requested' => [stateFacts(['pullRequests' => [statePullRequest(['hasChangesRequested' => true])]]), ThreadState::YourTurn, 'Changes requested'],
    'a required check fails' => [stateFacts(['pullRequests' => [statePullRequest(['ciStatus' => 'failing', 'mergeableState' => 'blocked'])]]), ThreadState::YourTurn, 'CI failed'],
    'a failure on a branch that requires no checks' => [stateFacts(['pullRequests' => [statePullRequest(['ciStatus' => 'failing', 'mergeableState' => 'unstable', 'hasRequiredChecks' => false])]]), ThreadState::YourTurn, 'CI failed'],
    'a turn runs' => [stateFacts(['isWorking' => true, 'pullRequests' => [statePullRequest()]]), ThreadState::Working, null],
    'a walkthrough records' => [stateFacts(['isWorking' => true, 'isRecordingWalkthrough' => true, 'pullRequests' => [statePullRequest()]]), ThreadState::Working, 'Recording walkthrough'],
    'queued' => [stateFacts(['isQueued' => true]), ThreadState::Working, 'Queued'],
    'checks run before the pull request opens' => [stateFacts(['isAwaitingChecks' => true]), ThreadState::ChecksRunning, 'CI is running'],
    'checks pending' => [stateFacts(['pullRequests' => [statePullRequest(['ciStatus' => 'pending'])]]), ThreadState::ChecksRunning, 'CI is running'],
    'Yak still reviewing holds the review' => [stateFacts(['pullRequests' => [statePullRequest(['isYakReviewRunning' => true])]]), ThreadState::ChecksRunning, 'Yak is checking'],
    'reviewed while Yak fixes its findings' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'isYakFixing' => true])]]), ThreadState::Working, 'Fixing feedback'],
    'one of two reviewed pull requests still gets fixes' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true]), statePullRequest(['isReviewedByViewer' => true, 'isYakFixing' => true])]]), ThreadState::Working, 'Fixing feedback'],
    'reviewed, but Yak stopped and left findings open' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'hasOpenReviewFindings' => true])]]), ThreadState::YourTurn, 'Yak found problems'],
    'GitHub has not decided yet' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'mergeableState' => null])]]), ThreadState::ChecksRunning, 'Checking with GitHub'],
    'another approval required' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'mergeableState' => 'blocked', 'requestedReviewers' => ['ana']])]]), ThreadState::WaitingOnOthers, 'Review by ana'],
    'approved by the owner, a teammate still has to review' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'requestedReviewers' => ['ana']])]]), ThreadState::WaitingOnOthers, 'Review by ana'],
    'approved by the owner, a teammate still has to review one of two' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true]), statePullRequest(['isReviewedByViewer' => true, 'requestedReviewers' => ['ana']])]]), ThreadState::WaitingOnOthers, 'Review by ana'],
    'a teammate is asked, but the owner did not review yet' => [stateFacts(['pullRequests' => [statePullRequest(['requestedReviewers' => ['ana']])]]), ThreadState::ReviewForYou, 'CI passed · your review'],
    'mergeable, with hooks' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'mergeableState' => 'has_hooks'])]]), ThreadState::ReadyToMerge, 'You approved'],
    'GitHub answers unknown' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'mergeableState' => 'unknown'])]]), ThreadState::ChecksRunning, 'Checking with GitHub'],
    'two reviewers asked on two pull requests, one of them twice' => [stateFacts(['pullRequests' => [statePullRequest(['isReviewedByViewer' => true, 'requestedReviewers' => ['ana']]), statePullRequest(['isReviewedByViewer' => true, 'requestedReviewers' => ['ana', 'bo']])]]), ThreadState::WaitingOnOthers, 'Review by ana and 1 more'],
    'a question for someone else' => [stateFacts(['waitForOthersText' => 'Asks Sam: which curve?']), ThreadState::WaitingOnOthers, 'Asks Sam: which curve?'],
    'another person\'s turn' => [stateFacts(['isOwner' => false]), ThreadState::WaitingOnOthers, 'Waiting on Sam'],
    'another person\'s ready pull request' => [stateFacts(['isOwner' => false, 'pullRequests' => [statePullRequest(['isReviewedByViewer' => true])]]), ThreadState::WaitingOnOthers, 'Waiting on Sam'],
    'merged within a day' => [stateFacts(['isOpen' => false, 'isClosedByPullRequests' => true, 'closedAt' => CarbonImmutable::parse('2026-12-16 08:00'), 'pullRequests' => [statePullRequest(['state' => 'merged'])]]), ThreadState::Merged, 'Merged'],
    'one merged, one closed' => [stateFacts(['isOpen' => false, 'isClosedByPullRequests' => true, 'closedAt' => CarbonImmutable::parse('2026-12-16 08:00'), 'pullRequests' => [statePullRequest(['state' => 'merged']), statePullRequest(['state' => 'closed'])]]), ThreadState::Merged, '1 merged, 1 closed'],
    'merged two days ago' => [stateFacts(['isOpen' => false, 'isClosedByPullRequests' => true, 'closedAt' => CarbonImmutable::parse('2026-12-14 08:00'), 'pullRequests' => [statePullRequest(['state' => 'merged'])]]), ThreadState::Closed, null],
]);

it('calls an open thread merged once its pull requests are and nothing is left for the viewer', function (array $facts, ThreadState $state, ?string $subline) {
    $decision = decideState(stateFacts(['pullRequests' => [statePullRequest(['state' => 'merged'])], ...$facts]));

    expect($decision['state'])->toBe($state)
        ->and($decision['subline'])->toBe($subline);
})->with([
    'nothing is left' => [[], ThreadState::Merged, 'Merged'],
    'one merged, one closed' => [['pullRequests' => [statePullRequest(['state' => 'merged']), statePullRequest(['state' => 'closed'])]], ThreadState::Merged, '1 merged, 1 closed'],
    'the thread of somebody else' => [['isOwner' => false], ThreadState::Merged, 'Merged'],
    'none merged, all closed' => [['pullRequests' => [statePullRequest(['state' => 'closed'])]], ThreadState::YourTurn, null],
    'another one is open' => [['pullRequests' => [statePullRequest(['state' => 'merged']), statePullRequest(['ciStatus' => 'failing', 'mergeableState' => 'blocked'])]], ThreadState::YourTurn, 'CI failed'],
    'a turn runs' => [['isWorking' => true], ThreadState::Working, null],
    'a question for the viewer' => [['needsYouLabel' => 'Asks you: which curve?'], ThreadState::NeedsYou, 'Asks you: which curve?'],
    'a question for someone else' => [['waitForOthersText' => 'Asks Sam: which curve?'], ThreadState::WaitingOnOthers, 'Asks Sam: which curve?'],
    'a reply after the merge that the viewer has not read' => [['hasNewReply' => true], ThreadState::YourTurn, null],
    'commits that no pull request holds' => [['hasUnfinishedWork' => true], ThreadState::YourTurn, null],
    'a card on the page waits' => [['hasOpenCard' => true], ThreadState::YourTurn, null],
    'work that Yak named as still to do' => [['remainingWork' => 'the settings page'], ThreadState::YourTurn, 'Still to do: the settings page'],
    'a sub-thread works' => [['childStates' => [ThreadState::Merged, ThreadState::Working]], ThreadState::Working, null],
    'a sub-thread works on what is still to do' => [['remainingWork' => 'the settings page', 'childStates' => [ThreadState::Working]], ThreadState::Working, null],
    'a sub-thread asks the viewer' => [['childStates' => [ThreadState::NeedsYou, ThreadState::Merged]], ThreadState::NeedsYou, '1 of 2 sub-threads · needs you'],
    'a sub-thread waits for somebody' => [['childStates' => [ThreadState::WaitingOnOthers, ThreadState::Merged]], ThreadState::WaitingOnOthers, '1 of 2 sub-threads · waiting on others'],
    'the sub-threads are idle' => [['childStates' => [ThreadState::YourTurn, ThreadState::Merged]], ThreadState::Merged, 'Merged'],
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

it('is not the turn of the owner while a sub-thread goes on, unless the family has something to act on', function (array $facts, ThreadState $state, ?string $subline) {
    $decision = decideState(stateFacts($facts));

    expect($decision['state'])->toBe($state)
        ->and($decision['subline'])->toBe($subline);
})->with([
    'one works, one is done' => [['childStates' => [ThreadState::YourTurn, ThreadState::Working]], ThreadState::Working, null],
    'one waits for its checks' => [['childStates' => [ThreadState::YourTurn, ThreadState::ChecksRunning]], ThreadState::ChecksRunning, null],
    'work comes before checks' => [['childStates' => [ThreadState::ChecksRunning, ThreadState::Working]], ThreadState::Working, null],
    'one works, one asks the owner' => [['childStates' => [ThreadState::Working, ThreadState::NeedsYou]], ThreadState::NeedsYou, '1 of 2 sub-threads · needs you'],
    'one works, the checks of another failed' => [['childStates' => [ThreadState::YourTurn, ThreadState::Working], 'pullRequests' => [statePullRequest(['ciStatus' => 'failing', 'mergeableState' => 'blocked'])]], ThreadState::YourTurn, 'CI failed'],
    'one works, but a card on the page waits for the owner' => [['hasOpenCard' => true, 'childStates' => [ThreadState::Working]], ThreadState::YourTurn, null],
    'all are done' => [['childStates' => [ThreadState::YourTurn, ThreadState::YourTurn]], ThreadState::YourTurn, null],
]);

it('keeps a main thread on a computer in Teleported unless a sub-thread asks the viewer something', function (array $facts, ThreadState $state) {
    expect(decideState(stateFacts($facts))['state'])->toBe($state);
})->with([
    'idle and working sub-threads' => [['isOnOwnComputer' => true, 'computerLine' => 'On sierra', 'childStates' => [ThreadState::YourTurn, ThreadState::Working]], ThreadState::Teleported],
    'a sub-thread to review' => [['isOnOwnComputer' => true, 'computerLine' => 'On sierra', 'childStates' => [ThreadState::ReviewForYou]], ThreadState::Teleported],
    'a sub-thread that asks' => [['isOnOwnComputer' => true, 'computerLine' => 'On sierra', 'childStates' => [ThreadState::YourTurn, ThreadState::NeedsYou]], ThreadState::NeedsYou],
    'only the sub-thread is on the computer' => [['isWorking' => true, 'childStates' => [ThreadState::Teleported]], ThreadState::Working],
]);

it('lets a thread collect dust only in the quiet states', function () {
    $old = CarbonImmutable::parse('2026-12-06 12:00');

    expect(decideState(stateFacts(['lastActivityAt' => $old]))['isDusty'])->toBeTrue()
        ->and(decideState(stateFacts(['lastActivityAt' => $old]))['idleDays'])->toBe(10)
        ->and(decideState(stateFacts(['lastActivityAt' => $old, 'dustAfterDays' => 10]))['isDusty'])->toBeTrue()
        ->and(decideState(stateFacts(['lastActivityAt' => $old, 'dustAfterDays' => 14]))['isDusty'])->toBeFalse()
        ->and(decideState(stateFacts(['lastActivityAt' => $old, 'dustAfterDays' => 0]))['isDusty'])->toBeFalse()
        ->and(decideState(stateFacts(['lastActivityAt' => $old, 'pullRequests' => [statePullRequest(['state' => 'merged'])]]))['isDusty'])->toBeTrue()
        ->and(decideState(stateFacts(['lastActivityAt' => $old, 'needsYouLabel' => 'Asks you']))['isDusty'])->toBeFalse()
        ->and(decideState(stateFacts(['lastActivityAt' => $old, 'isOnOwnComputer' => true]))['isDusty'])->toBeFalse()
        ->and(decideState(stateFacts(['lastActivityAt' => $old, 'pullRequests' => [statePullRequest(['isReviewedByViewer' => true])]]))['isDusty'])->toBeFalse();
});
