<?php

use App\Actions\RecordPullRequestOutcome;
use App\Channels\GitHub\AppService;
use App\Channels\GitHub\GitHubAsPerson;
use App\Enums\TurnState;
use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Models\ArmedMerge;
use App\Models\TaskRun;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\PullRequests\PullRequestMerger;
use App\Services\Threads\PullRequests\RepositoryMergeSettings;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\ThreadFamilyWork;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__ . '/../../../Support/MergeRuleHelpers.php';

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
    $this->github = Mockery::mock(GitHubAsPerson::class);
    RemoteRead::put('merge-settings:acme/api', ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => true]);
    $this->outcome = Mockery::spy(RecordPullRequestOutcome::class);
    $this->familyWork = Mockery::mock(ThreadFamilyWork::class);
    $this->familyWork->shouldReceive('reasonToStayOpen')->andReturn(null)->byDefault();
    $this->familyWork->shouldReceive('isKeptOpenAfterMerge')->andReturn(false)->byDefault();
});

/** Merges #7, which no thread holds unless `row` is given. */
function mergeRuleAttempt(array $arguments = []): array
{
    $test = test();

    return (new PullRequestMerger($test->github, app(RepositoryMergeSettings::class), $test->outcome, $test->familyWork))->attempt(...[
        'user' => User::factory()->make(), 'row' => ArmedMerge::rowWithoutThread('acme/api', 7), 'seenHeadSha' => 'abc123', 'requestedMethod' => null, 'bypass' => false, ...$arguments,
    ]);
}

function mergeRuleAnswer(array $overrides = []): void
{
    test()->github->shouldReceive('pullRequest')->andReturn(mergeRuleState($overrides));
}

function mergeRuleGitHubMerges(bool $ok = true, int $status = 200, ?string $message = null): void
{
    test()->github->shouldReceive('merge')->once()->andReturn(['ok' => $ok, 'status' => $status, 'message' => $message]);
}

it('refuses without merging when GitHub cannot be asked or the pull request cannot merge any more', function (Closure $answer, string $outcome, ?string $reason, ?string $headSha) {
    $expectation = $this->github->shouldReceive('pullRequest')->once();
    $given = $answer();
    $given instanceof Throwable ? $expectation->andThrow($given) : $expectation->andReturn($given);
    $this->github->shouldNotReceive('merge');

    expect(mergeRuleAttempt())->outcome->toBe($outcome)->reason->toBe($reason)->headSha->toBe($headSha);
})->with([
    'no token' => [fn () => new GitHubNeedsToken, 'needs_token', null, null],
    'no answer' => [fn () => new GitHubRequestFailed('GitHub did not answer.'), 'refused', 'GitHub did not answer.', null],
    'missing' => [fn () => null, 'refused', 'GitHub cannot find this pull request.', null],
    'merged' => [fn () => mergeRuleState(['state' => 'MERGED']), 'refused', 'This pull request is already merged.', null],
    'closed' => [fn () => mergeRuleState(['state' => 'CLOSED']), 'refused', 'This pull request is already closed.', null],
    'another head' => [fn () => mergeRuleState(['headSha' => 'fff999']), 'head_moved', null, 'fff999'],
]);

it('reads the merge state up to three times while GitHub works it out', function () {
    $this->github->shouldReceive('pullRequest')->times(3)->andReturn(mergeRuleState(['mergeStateStatus' => 'UNKNOWN']));
    $this->github->shouldNotReceive('merge');

    $result = mergeRuleAttempt();

    expect($result)->outcome->toBe('blocked')->headSha->toBe('abc123')->blockers->toBe([['kind' => 'other', 'label' => PullRequestMerger::STILL_WORKING_OUT, 'detail' => 'Try again in a moment.', 'fix' => null]]);
    Sleep::assertSleptTimes(2);
});

it('merges as soon as a later read is clean', function () {
    $this->github->shouldReceive('pullRequest')->twice()->andReturn(mergeRuleState(['mergeStateStatus' => 'UNKNOWN']), mergeRuleState());
    mergeRuleGitHubMerges();

    expect(mergeRuleAttempt())->outcome->toBe('merged');
});

it('merges what GitHub lets through', function (array $state) {
    mergeRuleAnswer($state);
    mergeRuleGitHubMerges();

    expect(mergeRuleAttempt())->outcome->toBe('merged')->blockers->toBe([]);
    Sleep::assertNeverSlept();
})->with(fn () => [
    'clean' => [[]],
    'hooks' => [['mergeStateStatus' => 'HAS_HOOKS']],
    'only an optional check fails' => [['mergeStateStatus' => 'UNSTABLE', 'checks' => [mergeRuleCheck('tests'), mergeRuleCheck('lint', 'failing', false)]]],
    'clean with a required check running' => [['checks' => [mergeRuleCheck('tests', 'running')]]],
    'requested changes that no rule requires' => [['reviewDecision' => 'CHANGES_REQUESTED']],
]);

it('names what blocks a merge and how to fix it, and does not merge', function (array $state, array $expected) {
    mergeRuleAnswer($state);
    $this->github->shouldNotReceive('merge');

    $result = mergeRuleAttempt();

    expect($result['outcome'])->toBe('blocked')
        ->and(array_map(fn (array $blocker): array => [$blocker['kind'], $blocker['label'], $blocker['detail'], $blocker['fix']], $result['blockers']))->toBe($expected);
})->with(fn () => [
    'a rule Yak does not know' => [['mergeStateStatus' => 'BLOCKED'], [['other', 'Blocked by the repository rules', 'GitHub will not merge this yet.', null]]],
    'draft' => [['isDraft' => true], [['draft', 'Draft', 'This pull request is a draft.', null]]],
    'one failed check' => [['checks' => [mergeRuleCheck('tests', 'failing')]], [['failing_check', 'A required check failed', 'tests', 'ask_yak']]],
    'two failed checks' => [['checks' => [mergeRuleCheck('tests', 'failing'), mergeRuleCheck('lint', 'failing')]], [['failing_check', '2 required checks failed', 'tests, lint', 'ask_yak']]],
    'required check running, unstable' => [['mergeStateStatus' => 'UNSTABLE', 'checks' => [mergeRuleCheck('tests', 'running'), mergeRuleCheck('lint', 'running', false)]], [['other', 'Required checks are running', 'tests', null]]],
    'conflicts' => [['mergeStateStatus' => 'DIRTY'], [['conflicts', 'Merge conflicts', 'The branch conflicts with the base branch.', 'ask_yak']]],
    'behind' => [['mergeStateStatus' => 'BEHIND'], [['behind', 'Branch is behind', 'The base branch has new commits.', 'update_branch']]],
    'changes requested' => [['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED', 'changesRequestedBy' => ['sam', 'priya']], [['missing_approval', 'Changes requested', 'sam, priya asked for changes', null]]],
    'no approval, although clean' => [['reviewDecision' => 'REVIEW_REQUIRED'], [['missing_approval', 'Approval needed', 'No approval yet', 'request_review']]],
    'one of two approvals' => [['reviewDecision' => 'REVIEW_REQUIRED', 'approvals' => ['sam'], 'requiredApprovals' => 2], [['missing_approval', 'Approval needed', 'sam approved · 1 of 2 required', 'request_review']]],
    'changes requested of a person who could skip the rules' => [['reviewDecision' => 'CHANGES_REQUESTED', 'canBypass' => true, 'changesRequestedBy' => ['sam']], [['missing_approval', 'Changes requested', 'sam asked for changes', null]]],
]);

it('offers and makes a bypass only where GitHub lets the role skip the rules', function (array $state, bool $bypass, string $outcome, bool $canBypass, ?string $role) {
    mergeRuleAnswer(['mergeStateStatus' => 'BLOCKED', ...$state]);
    $outcome === 'merged' ? mergeRuleGitHubMerges() : $this->github->shouldNotReceive('merge');

    $result = mergeRuleAttempt(['bypass' => $bypass]);

    expect($result)->outcome->toBe($outcome);
    if ($outcome === 'blocked') {
        expect($result)->canBypass->toBe($canBypass)->bypassRole->toBe($role)->headSha->toBe('abc123');
    }
})->with([
    'admin' => [['canBypass' => true, 'viewerPermission' => 'ADMIN'], false, 'blocked', true, 'repository admin'],
    'maintainer' => [['canBypass' => true, 'viewerPermission' => 'MAINTAIN'], false, 'blocked', true, 'maintainer'],
    'a custom role' => [['canBypass' => true], false, 'blocked', true, 'your role'],
    'asked for' => [['canBypass' => true], true, 'merged', true, null],
    'asked for without the right' => [['canBypass' => false], true, 'blocked', false, null],
    'conflicts' => [['canBypass' => true, 'mergeStateStatus' => 'DIRTY'], true, 'blocked', false, null],
    'draft' => [['canBypass' => true, 'isDraft' => true], true, 'blocked', false, null],
]);

it('merges past its own failing check rule only on force, and never past a rule of GitHub', function (array $state, bool $force, bool $canMergeAnyway, string $outcome) {
    mergeRuleAnswer(['checks' => [mergeRuleCheck('tests', 'failing', false)], ...$state]);
    $outcome === 'merged' ? mergeRuleGitHubMerges() : $this->github->shouldNotReceive('merge');

    $result = mergeRuleAttempt(['force' => $force]);

    expect($result)->outcome->toBe($outcome);
    if ($outcome === 'blocked') {
        expect($result['canMergeAnyway'])->toBe($canMergeAnyway);
    }
})->with(fn () => [
    'offered' => [[], false, true, 'blocked'],
    'forced' => [[], true, true, 'merged'],
    'draft' => [['isDraft' => true], true, false, 'blocked'],
    'approval missing' => [['reviewDecision' => 'REVIEW_REQUIRED'], true, false, 'blocked'],
    'behind' => [['mergeStateStatus' => 'BEHIND'], true, false, 'blocked'],
    'a required check' => [['checks' => [mergeRuleCheck('tests', 'failing')]], true, false, 'blocked'],
    'a required check beside it' => [['checks' => [mergeRuleCheck('tests'), mergeRuleCheck('lint', 'failing', false)], 'mergeStateStatus' => 'BLOCKED'], true, false, 'blocked'],
    'nothing failing' => [['checks' => [], 'mergeStateStatus' => 'BLOCKED'], true, false, 'blocked'],
]);

it('merges with the requested method when allowed, else the default', function (?string $requested, bool $hasSettings, ?string $last, string $method) {
    if (! $hasSettings) {
        RemoteRead::forget('merge-settings:acme/api');
        app()->instance(AppService::class, Mockery::mock(AppService::class)->shouldReceive('installationClient')->andThrow(new RuntimeException('down'))->getMock());
    }
    mergeRuleAnswer();
    $this->github->shouldReceive('merge')->once()->withArgs(fn (User $user, string $repo, int $number, string $sha, string $used): bool => [$repo, $number, $sha, $used] === ['acme/api', 7, 'abc123', $method])->andReturn(['ok' => true, 'status' => 200, 'message' => null]);
    $user = User::factory()->make(['last_merge_method' => $last]);

    expect(mergeRuleAttempt(['user' => $user, 'requestedMethod' => $requested]))->method->toBe($method)->branchDeleted->toBe($hasSettings)
        ->and($user->last_merge_method)->toBe($method);
})->with([
    'requested' => ['merge', true, null, 'merge'],
    'requested but off' => ['rebase', true, 'merge', 'merge'],
    'settings unknown' => ['rebase', false, null, 'rebase'],
    'the last one' => [null, true, 'merge', 'merge'],
    'nothing known' => [null, false, null, 'squash'],
]);

it('has the choice for the thread on the row before GitHub merges, then records the merge', function () {
    ['row' => $row, 'user' => $user] = mergeRuleWorld();
    mergeRuleAnswer();
    $this->github->shouldReceive('merge')->once()->andReturnUsing(function () use ($row, $user): array {
        expect($row->fresh())->merge_keeps_open->toBeTrue()->merged_by_user_id->toBe($user->id);

        return ['ok' => true, 'status' => 200, 'message' => null];
    });

    $result = mergeRuleAttempt(['user' => $user, 'row' => $row, 'keepsOpen' => true]);

    expect($result)->outcome->toBe('merged')->rowId->toBe($row->id)->closesThread->toBeTrue()->url->toBe($row->pull_request_url)
        ->and($user->fresh()->last_merge_method)->toBe('squash')
        ->and($row->fresh()->merge_keeps_open)->toBeTrue();
    $this->outcome->shouldHaveReceived('record')->once()->withArgs(fn (...$arguments): bool => $arguments[0] === $row->pull_request_url && $arguments[1] === true && in_array('yak', $arguments, true));
    Queue::assertPushed(RefreshPullRequestMergeabilityJob::class, 1);
    Queue::assertPushed(RefreshPullRequestMergeabilityJob::class, fn (RefreshPullRequestMergeabilityJob $job): bool => $job->repoFullName === 'acme/api' && $job->prNumber === 7);
});

it('says that the branch stays where the repository does not delete it', function () {
    RemoteRead::put('merge-settings:acme/api', ['squash' => true, 'merge' => true, 'rebase' => true, 'deletesBranchOnMerge' => false]);
    mergeRuleAnswer();
    mergeRuleGitHubMerges();

    expect(mergeRuleAttempt())->outcome->toBe('merged')->branchDeleted->toBeFalse();
});

it('records nothing on a pull request that no thread holds', function () {
    $threads = ThreadRepository::query()->count();
    mergeRuleAnswer();
    mergeRuleGitHubMerges();
    $row = ArmedMerge::rowWithoutThread('acme/api', 7);
    $row->pull_request_url = null;

    expect(mergeRuleAttempt(['row' => $row]))->outcome->toBe('merged')->closesThread->toBeFalse()
        ->and(ThreadRepository::query()->count())->toBe($threads);
    $this->outcome->shouldNotHaveReceived('record');
    Queue::assertNothingPushed();
});

it('leaves the thread open when something still keeps its family open', function (?string $reason, bool $isKept) {
    ['row' => $row] = mergeRuleWorld();
    $this->familyWork->shouldReceive('reasonToStayOpen')->andReturn($reason);
    $this->familyWork->shouldReceive('isKeptOpenAfterMerge')->andReturn($isKept);
    mergeRuleAnswer();
    mergeRuleGitHubMerges();

    expect(mergeRuleAttempt(['row' => $row])['closesThread'])->toBeFalse();
})->with([['A pull request is still open.', false], [null, true]]);

it('reports a refused merge, records nothing, and takes the choice back', function (int $status, ?string $message, string $outcome, ?string $reason) {
    ['row' => $row, 'user' => $user] = mergeRuleWorld();
    $this->github->shouldReceive('pullRequest')->once()->andReturn(mergeRuleState());
    mergeRuleGitHubMerges(false, $status, $message);
    $turns = Mockery::mock(ThreadTurns::class);
    $turns->shouldNotReceive('stop');
    app()->instance(ThreadTurns::class, $turns);

    expect(mergeRuleAttempt(['user' => $user, 'row' => $row, 'keepsOpen' => true]))->outcome->toBe($outcome)->reason->toBe($reason)
        ->and($row->fresh())->merge_keeps_open->toBeNull()->merged_by_user_id->toBeNull()
        ->and($user->fresh()->last_merge_method)->toBeNull();
    $this->outcome->shouldNotHaveReceived('record');
    Queue::assertNothingPushed();
})->with([
    'the head moved' => [409, 'Head branch was modified', 'head_moved', null],
    'with a reason' => [405, 'Not mergeable', 'refused', 'Not mergeable'],
    'without one' => [422, null, 'refused', 'GitHub refused the merge.'],
]);

it('keeps the choice after a lost answer unless the pull request is open still', function (Closure $second, bool $isKept, int $status = 502) {
    ['row' => $row] = mergeRuleWorld();
    $reads = 0;
    $this->github->shouldReceive('pullRequest')->twice()->andReturnUsing(function () use (&$reads, $second): ?array {
        return ++$reads === 1 ? mergeRuleState() : $second();
    });
    mergeRuleGitHubMerges(false, $status);

    mergeRuleAttempt(['row' => $row, 'keepsOpen' => true]);

    expect($row->fresh()->merge_keeps_open)->toBe($isKept ? true : null);
})->with([
    'open' => [fn () => mergeRuleState(), false],
    'merged' => [fn () => mergeRuleState(['state' => 'MERGED']), true],
    'merged behind a plain 500' => [fn () => mergeRuleState(['state' => 'MERGED']), true, 500],
    'not found' => [fn () => null, true],
    'no token' => [fn () => throw new GitHubNeedsToken, true],
    'no answer' => [fn () => throw new GitHubRequestFailed('down'), true],
]);

it('stops the fix turn of the merged pull request, and only that', function (string $intent, bool $isOfRow, bool $doesStopFail, int $stops, bool $doesMerge = true) {
    ['row' => $row, 'thread' => $thread, 'user' => $user] = mergeRuleWorld();
    $turn = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $turn->id, 'source' => 'system', 'intent' => $intent]);
    $row->update(['review_fix_run_id' => $isOfRow ? $turn->id : TaskRun::factory()->create(['turn_state' => TurnState::Completed])->id]);
    $turns = Mockery::mock(ThreadTurns::class);
    $expectation = $turns->shouldReceive('stop')->times($stops)->withArgs(fn ($stopped, $actor, bool $pausesQueue): bool => $stopped->is($thread) && $actor->is($user) && ! $pausesQueue);
    if ($doesStopFail) {
        $expectation->andThrow(new RuntimeException('cannot stop'));
    }
    app()->instance(ThreadTurns::class, $turns);
    mergeRuleAnswer();
    mergeRuleGitHubMerges($doesMerge, $doesMerge ? 200 : 405);

    expect(mergeRuleAttempt(['user' => $user, 'row' => $row])['outcome'])->toBe($doesMerge ? 'merged' : 'refused');
})->with([
    'its fix turn' => [ReviewAddressFlow::INTENT_ADDRESS, true, false, 1],
    'stopping fails' => [ReviewAddressFlow::INTENT_ADDRESS, true, true, 1],
    'a fix turn of another pull request' => [ReviewAddressFlow::INTENT_ADDRESS, false, false, 0],
    'another kind of turn' => ['other', true, false, 0],
    'GitHub refuses the merge' => [ReviewAddressFlow::INTENT_ADDRESS, true, false, 0, false],
]);
