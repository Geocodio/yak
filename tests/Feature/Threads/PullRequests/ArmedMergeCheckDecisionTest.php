<?php

use App\Channels\GitHub\AppService;
use App\Events\ThreadEventBroadcast;
use App\Models\ReviewAddressRound;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Services\Threads\PullRequests\PullRequestMerger;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/MergeRuleHelpers.php';
require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function () {
    freezeTestClock();
    Event::fake([ThreadEventBroadcast::class]);
    Queue::fake();
    $this->notice = mergeRuleNotice();
    mergeRuleReview();
});

/** A round of fixes on #7. */
function mergeRuleRound(array $world, ?array $pushed, array $attributes = []): void
{
    ReviewAddressRound::factory()->create(['thread_id' => $world['thread']->id, 'pr_url' => $world['row']->pull_request_url, 'pushed_shas' => $pushed, 'state' => 'done', ...$attributes]);
}

/** @param  list<string>|null  $shas  what GitHub lists for the pull request, null when it cannot */
function mergeRuleCommits(?array $shas): void
{
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('knownAppBotLogin')->andReturn('yak-bot[bot]');
    $expectation = $github->shouldReceive('listPullRequestCommits');
    $shas === null ? $expectation->andThrow(new RuntimeException('down')) : $expectation->andReturn(array_map(fn (string $sha): array => ['sha' => $sha], $shas));
    app()->instance(AppService::class, $github);
}

it('judges a new head only after the running fix turn has stored what it pushed', function (bool $isOtherThread) {
    $world = mergeRuleWorld();
    $holder = $isOtherThread
        ? ThreadRepository::factory()->withPullRequest(7)->create(['repo' => 'acme/api', 'pull_request_url' => $world['row']->pull_request_url])
        : $world['row'];
    $holder->update(['review_fix_run_id' => TaskRun::factory()->create(['thread_id' => $holder->thread_id])->id]);

    expect(mergeRuleRun($world['armed'], mergeRuleState(['headSha' => 'fff999'])))->state->toBe('armed')->reason->toBeNull();
})->with(['on this row' => false, 'on the row of another thread' => true]);

it('does not hold back a merge of the seen head, or one that only tells, while a fix turn runs', function (string $head, bool $tellsOnly, string $state) {
    $world = mergeRuleWorld(['tells_only' => $tellsOnly]);
    $world['row']->update(['review_fix_run_id' => TaskRun::factory()->create(['thread_id' => $world['thread']->id])->id]);
    mergeRuleReview(['state' => 'reviewed']);

    expect(mergeRuleRun($world['armed'], mergeRuleState(['headSha' => $head]), $state === 'merged' ? mergeRuleMerger('merged') : null)->state)->toBe($state);
})->with([
    'the seen head' => ['abc123', false, 'merged'],
    'a new head, tells only' => ['fff999', true, 'cancelled'],
]);

it('pauses on a new head where Yak reviews nothing', function () {
    ['armed' => $armed] = mergeRuleWorld();

    $armed = mergeRuleRun($armed, mergeRuleState(['headSha' => 'fff999']));

    expect($armed)->state->toBe('paused')->reason->toBe('commit')->and($armed->detail)->toBe(['fromSha' => 'abc123', 'toSha' => 'fff999']);
    $this->notice->shouldHaveReceived('send')->once();
});

it('accepts a new head only when every commit after the seen one is a fix of Yak', function (?array $pushed, ?array $commits, string $state, string $reason) {
    $world = mergeRuleWorld(['waits_for_review' => true]);
    mergeRuleReview(['state' => 'reviewed', 'reviewedSha' => 'fff999']);
    if ($pushed !== null) {
        mergeRuleRound($world, $pushed);
    }
    mergeRuleCommits($commits);

    $armed = mergeRuleRun($world['armed'], mergeRuleState(['headSha' => 'fff999']));

    expect($armed)->state->toBe($state)->reason->toBe($reason)
        ->and($armed->detail)->toBe($reason === 'ready' ? ['sha' => 'fff999'] : ['fromSha' => 'abc123', 'toSha' => 'fff999']);
})->with([
    'only fixes, so it says ready and does not merge' => [['ccc', 'fff999'], ['older', 'abc123', 'ccc', 'fff999'], 'cancelled', 'ready'],
    'nothing pushed by Yak' => [null, ['abc123', 'fff999'], 'paused', 'commit'],
    'nothing pushed by Yak and a list that ends at the seen commit' => [null, ['abc123'], 'paused', 'commit'],
    'a person among the fixes' => [['fff999'], ['abc123', 'ccc', 'fff999'], 'paused', 'commit'],
    'the seen commit is not listed' => [['fff999'], ['fff999'], 'paused', 'commit'],
    'the list cannot be read' => [['fff999'], null, 'paused', 'commit'],
]);

it('waits for the review while Yak is part of it, and remembers that', function (Closure $arrange) {
    $world = mergeRuleWorld();
    $arrange($world);

    expect(mergeRuleRun($world['armed'], mergeRuleState(['checks' => [mergeRuleCheck('tests', 'failing')]])))
        ->state->toBe('armed')->reason->toBeNull()->waits_for_review->toBeTrue();
    $this->notice->shouldNotHaveReceived('send');
})->with([
    'a review runs' => [fn () => mergeRuleReview(['state' => 'reviewing'], 'review')],
    'new commits wait out the quiet time' => [fn () => mergeRuleReview(['isBehindHead' => true], 'wait', now()->addMinutes(5)->toImmutable())],
    'a question is open' => [function (array $world): void {
        $review = addressReview(7, repo: 'acme/api');
        $asked = addressFinding($review, 'should_fix', ['is_question' => true]);
        ReviewQuestionCard::factory()->create(['thread_id' => $world['thread']->id, 'task_run_id' => TaskRun::factory()->create(['thread_id' => $world['thread']->id])->id, 'state' => 'open', 'steps' => [reviewStep("finding:{$asked->id}")]]);
        $world['row']->update(['pull_request_url' => $review->pr_url]);
        mergeRuleReview(['state' => 'reviewed']);
    }],
]);

it('waits for a round of fixes that started since the merge was armed', function () {
    $world = mergeRuleWorld();
    mergeRuleRound($world, null, ['created_at' => now()]);
    mergeRuleReview(['state' => 'reviewed', 'reviewedSha' => null]);

    expect(mergeRuleRun($world['armed'], mergeRuleState()))->state->toBe('armed')->waits_for_review->toBeTrue();
});

it('merges where no review is under way, whatever the review says', function (array $review, bool $hasOldRound) {
    $world = mergeRuleWorld();
    mergeRuleReview($review);
    if ($hasOldRound) {
        mergeRuleRound($world, null, ['created_at' => now()->subSecond()]);
    }

    expect(mergeRuleRun($world['armed'], mergeRuleState(), mergeRuleMerger('merged')))->state->toBe('merged')->waits_for_review->toBeFalse();
})->with([
    'never reviewed' => [['reviewedSha' => null], false],
    'new commits without a planned review' => [['isBehindHead' => true], false],
    'a round from before' => [['reviewedSha' => null], true],
]);

it('keeps waiting for the review once it was part of the merge', function () {
    ['armed' => $armed] = mergeRuleWorld(['waits_for_review' => true]);

    expect(mergeRuleRun($armed, mergeRuleState())->state)->toBe('armed');
});

it('counts the review of a thread that holds a pull request the asking thread does not', function () {
    $world = mergeRuleWorld(['thread_repository_id' => null]);
    mergeRuleReview(['state' => 'reviewing'], 'review')->shouldReceive('rowOfNumber')->with('acme/api', 7)->andReturn($world['row']);

    expect(mergeRuleRun($world['armed'], mergeRuleState()))->state->toBe('armed')->waits_for_review->toBeTrue();
});

it('goes on once Yak is done with its review', function (array $review) {
    ['armed' => $armed] = mergeRuleWorld(['waits_for_review' => true], ['ci_status' => 'passing', 'pull_request_mergeable_state' => $review['mergeable'] ?? 'clean']);
    unset($review['mergeable']);
    mergeRuleReview($review);

    expect(mergeRuleRun($armed, mergeRuleState(), mergeRuleMerger('merged'))->state)->toBe('merged');
})->with(['ready' => [['state' => 'reviewed']], 'reviewed with a block left' => [['mergeable' => 'behind']]]);

it('tells a person who only asks to be told when no review will come', function (?array $review, string $state) {
    ['armed' => $armed] = mergeRuleWorld(['tells_only' => true]);
    mergeRuleReview($review);

    expect(mergeRuleRun($armed, mergeRuleState())->state)->toBe($state);
})->with([
    'review off' => [null, 'cancelled'],
    'skipped' => [['state' => 'skipped'], 'cancelled'],
    'not reviewed' => [['reviewedSha' => null], 'cancelled'],
    'unreviewed commits, none planned' => [['isBehindHead' => true], 'cancelled'],
]);

it('keeps a person who only asks to be told waiting while a review is due or runs', function (array $review, string $step, ?int $nextInMinutes) {
    ['armed' => $armed] = mergeRuleWorld(['tells_only' => true]);
    mergeRuleReview($review, $step, $nextInMinutes === null ? null : now()->addMinutes($nextInMinutes)->toImmutable());

    expect(mergeRuleRun($armed, mergeRuleState())->state)->toBe('armed');
})->with([
    'a review is planned' => [['isBehindHead' => true], 'wait', 5],
    'a review runs' => [['state' => 'reviewing'], 'review', null],
    'the review failed' => [['state' => 'failed'], 'stop', null],
]);

it('does not merge unreviewed commits while the review is part of the merge', function () {
    ['armed' => $armed] = mergeRuleWorld(['waits_for_review' => true]);
    mergeRuleReview(['isBehindHead' => true]);

    expect(mergeRuleRun($armed, mergeRuleState())->state)->toBe('armed');
});

it('holds and asks, with the most urgent reason first', function (array $state, string $reason, array $detail) {
    ['armed' => $armed] = mergeRuleWorld();

    $armed = mergeRuleRun($armed, mergeRuleState($state));

    expect($armed)->state->toBe('held')->reason->toBe($reason)->and($armed->detail ?? [])->toBe($detail);
    $this->notice->shouldHaveReceived('send')->once();
})->with(function () {
    $failing = mergeRuleCheck('tests', 'failing');
    $everything = ['changesRequestedBy' => ['sam'], 'mergeStateStatus' => 'DIRTY', 'isDraft' => true];

    return [
        'a required check failed while another runs' => [['checks' => [$failing, mergeRuleCheck('lint', 'running')], ...$everything], 'check_failed', ['checks' => ['tests']]],
        'a failing check where none is required' => [['checks' => [mergeRuleCheck('tests', 'failing', false)]], 'check_failed', ['checks' => ['tests']]],
        'changes requested' => [$everything, 'changes_requested', ['by' => ['sam']]],
        'conflicts' => [['mergeStateStatus' => 'DIRTY', 'isDraft' => true], 'conflicts', []],
        'behind' => [['mergeStateStatus' => 'BEHIND', 'isDraft' => true], 'behind', []],
        'draft' => [['isDraft' => true], 'draft', []],
    ];
});

it('waits for checks to finish or to appear', function (array $state, int $armedSecondsAgo) {
    ['armed' => $armed] = mergeRuleWorld(['armed_at' => now()->subSeconds($armedSecondsAgo)]);

    expect(mergeRuleRun($armed, mergeRuleState($state)))->state->toBe('armed')->reason->toBeNull();
    $this->notice->shouldNotHaveReceived('send');
})->with(fn () => [
    'no check yet' => [['checks' => []], 179],
    'a required check runs' => [['checks' => [mergeRuleCheck('tests', 'running')]], 600],
    'any check runs where none is required' => [['checks' => [mergeRuleCheck('lint', 'running', false), mergeRuleCheck('docs', 'passing', false)]], 600],
    'GitHub still works out the state' => [['mergeStateStatus' => 'UNKNOWN'], 600],
    'an approval is missing but checks run' => [['reviewDecision' => 'REVIEW_REQUIRED', 'checks' => [mergeRuleCheck('tests', 'running')]], 600],
]);

it('merges once nothing is left to wait for', function (array $state, int $armedSecondsAgo) {
    ['armed' => $armed] = mergeRuleWorld(['armed_at' => now()->subSeconds($armedSecondsAgo)]);

    expect(mergeRuleRun($armed, mergeRuleState($state), mergeRuleMerger('merged'))->state)->toBe('merged');
})->with(fn () => [
    'still no check after three minutes' => [['checks' => []], 180],
    'only an optional check runs or fails' => [['checks' => [mergeRuleCheck('tests'), mergeRuleCheck('lint', 'running', false), mergeRuleCheck('docs', 'failing', false)]], 600],
]);

it('holds for an approval that does not come by waiting', function () {
    ['armed' => $armed] = mergeRuleWorld();

    $armed = mergeRuleRun($armed, mergeRuleState(['reviewDecision' => 'REVIEW_REQUIRED', 'approvals' => ['sam'], 'requiredApprovals' => 2]));

    expect($armed)->state->toBe('held')->reason->toBe('approval_needed')->and($armed->detail)->toBe(['approvals' => ['sam'], 'required' => 2]);
});

it('only says that the pull request is ready when asked to tell', function () {
    ['armed' => $armed] = mergeRuleWorld(['tells_only' => true]);

    $armed = mergeRuleRun($armed, mergeRuleState());

    expect($armed)->state->toBe('cancelled')->reason->toBe('ready')->and($armed->detail)->toBe(['sha' => 'abc123']);
    $this->notice->shouldHaveReceived('send')->once();
});

it('merges the pinned commit as the person, without bypass, with the chosen method and thread choice', function (bool $isBranchDeleted) {
    ['armed' => $armed, 'user' => $user, 'row' => $row] = mergeRuleWorld(['method' => 'rebase', 'keeps_open' => true]);
    $merger = Mockery::mock(PullRequestMerger::class)->makePartial();
    $merger->shouldReceive('attempt')->once()
        ->withArgs(fn (...$arguments) => $arguments[0]->is($user) && $arguments[1]->is($row) && array_slice($arguments, 2) === ['abc123', 'rebase', false, false, true])
        ->andReturn(['outcome' => 'merged', 'branchDeleted' => $isBranchDeleted]);

    $armed = mergeRuleRun($armed, mergeRuleState(), $merger);

    expect($armed)->state->toBe('merged')->reason->toBe('merged')->and($armed->detail)->toBe(['sha' => 'abc123', 'branchDeleted' => $isBranchDeleted]);
    $this->notice->shouldHaveReceived('send')->once();
})->with([true, false]);

it('records why the merge itself did not go through', function (string $outcome, array $fields, string $state, ?string $reason, ?array $detail) {
    ['armed' => $armed] = mergeRuleWorld();

    $armed = mergeRuleRun($armed, mergeRuleState(), mergeRuleMerger($outcome, $fields));

    expect($armed)->state->toBe($state)->reason->toBe($reason)->and($armed->detail)->toBe($detail);
    $state === 'armed' ? $this->notice->shouldNotHaveReceived('send') : $this->notice->shouldHaveReceived('send')->once();
})->with(function () {
    $blocker = fn (string $label): array => ['kind' => 'other', 'label' => $label, 'detail' => '', 'fix' => null];

    return [
        'the head moved' => ['head_moved', ['headSha' => 'fff999'], 'paused', 'commit', ['fromSha' => 'abc123', 'toSha' => 'fff999']],
        'the token is gone' => ['needs_token', [], 'failed', 'needs_token', ['message' => 'Mathias needs to connect GitHub again.']],
        'refused' => ['refused', ['reason' => 'Not allowed'], 'failed', 'refused', ['message' => 'Not allowed']],
        'a lasting block' => ['blocked', ['blockers' => [$blocker(PullRequestMerger::CHECKS_RUNNING), $blocker('Blocked by the repository rules')]], 'held', 'blocked', ['blockers' => ['Blocked by the repository rules']]],
        'state not worked out' => ['blocked', ['blockers' => [$blocker(PullRequestMerger::STILL_WORKING_OUT)]], 'armed', null, null],
        'checks started running' => ['blocked', ['blockers' => [$blocker(PullRequestMerger::CHECKS_RUNNING)]], 'armed', null, null],
    ];
});
