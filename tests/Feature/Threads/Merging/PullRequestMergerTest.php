<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\ThreadStatus;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Threads\CloseEndedThreadJob;
use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Jobs\Threads\MergePullRequestJob;
use App\Models\ActionRun;
use App\Models\ArmedMerge;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\PullRequestMerger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__ . '/merging_helpers.php';

/**
 * GitHub answers each read and each merge with the next entry of its list, and repeats the last one. A closure entry runs.
 *
 * @param  list<mixed>  $reads
 * @param  list<mixed>  $merges
 */
function prMergeGitHub(array &$reads, array &$merges): void
{
    Http::fake(function (Request $request) use (&$reads, &$merges) {
        if (str_ends_with($request->url(), '/graphql')) {
            $next = count($reads) > 1 ? array_shift($reads) : $reads[0];
        } elseif ($request->method() === 'PUT' && str_ends_with($request->url(), '/merge')) {
            $next = count($merges) > 1 ? array_shift($merges) : $merges[0];
        } else {
            return null;
        }

        $next = $next instanceof Closure ? $next() : $next;

        return is_array($next) ? Http::response($next) : $next;
    });
}

/** Runs the Merge button's job and gives its finished run. */
function prMergeJob(Thread $thread, User $user, ThreadRepository $row, ?string $method = null, bool $bypass = false, bool $force = false, ?bool $keepsOpen = null): ActionRun
{
    $run = ActionRuns::start($thread, MergePullRequestJob::kindFor($row->id), $user);
    (new MergePullRequestJob($run->id, $user->id, $row->id, 'abc123def', $method, $bypass, $force, $keepsOpen))->handle();

    return $run->refresh();
}

/** @param  array<int, string>  $heads */
function prMergeAllJob(Thread $thread, User $user, array $heads, ?bool $keepsOpen = null): array
{
    $run = ActionRuns::start($thread, MergeAllPullRequestsJob::KIND, $user);
    (new MergeAllPullRequestsJob($run->id, $thread->id, $user->id, $heads, null, $keepsOpen))->handle();

    return $run->refresh()->result;
}

/** A pull request that no thread holds and a person who is not saved: the merger then saves nothing. */
function prMergeAttempt(array $options = []): array
{
    $person = User::factory()->withGitHub(fake()->unique()->numberBetween(10000, 999999))->make(['github_access_token' => 'gho_loose', 'github_access_token_expires_at' => null]);

    return app(PullRequestMerger::class)->attempt($person, ArmedMerge::rowWithoutThread('acme/api', 7), 'abc123def', null, $options['bypass'] ?? false, $options['force'] ?? false);
}

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    prMergeSettings('acme/api');
});

it('names every blocker and never sends a merge that GitHub or Yak blocks', function () {
    $running = prMergeCheck(conclusion: null);
    $failed = prMergeCheck(conclusion: 'FAILURE');
    $optional = prMergeCheck('lint', false, 'FAILURE');
    $admin = ['viewerCanMergeAsAdmin' => true];
    $blocked = ['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED'];
    $changes = ['reviewDecision' => 'CHANGES_REQUESTED', 'latestOpinionatedReviews' => ['nodes' => [['state' => 'CHANGES_REQUESTED', 'author' => ['login' => 'ana']]]]];

    // name => [GitHub's pull request, checks, permission, options, canBypass, canMergeAnyway, bypassRole, [kind, fix] of each blocker]
    $cases = [
        'conflicts, also for an admin who bypasses' => [['mergeStateStatus' => 'DIRTY', ...$admin], [$failed], 'ADMIN', ['bypass' => true], false, false, null, [['failing_check', 'ask_yak'], ['conflicts', 'ask_yak']]],
        'a draft, also for an admin who bypasses' => [['mergeStateStatus' => 'DRAFT', 'isDraft' => true, ...$admin], [$failed], 'ADMIN', ['bypass' => true], false, false, null, [['draft', null], ['failing_check', 'ask_yak']]],
        'behind' => [['mergeStateStatus' => 'BEHIND'], [], 'WRITE', [], false, false, null, [['behind', 'update_branch']]],
        'bypass asked for, GitHub says no' => [$blocked, [], 'WRITE', ['bypass' => true], false, false, null, [['missing_approval', 'request_review']]],
        'a maintainer may bypass' => [[...$blocked, ...$admin], [], 'MAINTAIN', [], true, false, 'maintainer', [['missing_approval', 'request_review']]],
        'another role may bypass' => [[...$blocked, ...$admin], [], 'WRITE', [], true, false, 'your role', [['missing_approval', 'request_review']]],
        'a required check fails on an unstable pull request' => [['mergeStateStatus' => 'UNSTABLE'], [$failed], 'WRITE', ['force' => true], false, false, null, [['failing_check', 'ask_yak']]],
        'a required check still runs' => [['mergeStateStatus' => 'UNSTABLE'], [$running], 'WRITE', ['force' => true], false, false, null, [['other', null]]],
        'no required checks and one fails' => [['mergeStateStatus' => 'UNSTABLE'], [$optional], 'WRITE', ['bypass' => true], false, true, null, [['failing_check', 'ask_yak']]],
        'a rule of GitHub that Yak does not know' => [['mergeStateStatus' => 'BLOCKED'], [], 'WRITE', [], false, false, null, [['other', null]]],
        'a required approval, for an admin with a clean state' => [['reviewDecision' => 'REVIEW_REQUIRED', ...$admin], [], 'ADMIN', [], true, false, 'repository admin', [['missing_approval', 'request_review']]],
        'requested changes, for an admin with a clean state' => [[...$changes, ...$admin], [], 'ADMIN', [], true, false, 'repository admin', [['missing_approval', null]]],
        'force past a failing check does not skip a required approval' => [['reviewDecision' => 'REVIEW_REQUIRED'], [$optional], 'WRITE', ['force' => true], false, false, null, [['failing_check', 'ask_yak'], ['missing_approval', 'request_review']]],
        'force past a failing check does not skip requested changes' => [[...$changes, ...$admin], [$optional], 'ADMIN', ['force' => true], true, false, 'repository admin', [['failing_check', 'ask_yak'], ['missing_approval', null]]],
        'force does not skip what GitHub enforces' => [$blocked, [$optional], 'WRITE', ['force' => true], false, false, null, [['failing_check', 'ask_yak'], ['missing_approval', 'request_review']]],
    ];
    $reads = array_values(array_map(fn (array $case): array => prMergeAnswer($case[0], $case[1], $case[2]), $cases));
    $merges = [['merged' => true]];
    prMergeGitHub($reads, $merges);

    $actual = $expected = [];

    foreach ($cases as $name => [, , , $options, $canBypass, $canMergeAnyway, $bypassRole, $blockers]) {
        $result = prMergeAttempt($options);
        $actual[$name] = [$result['outcome'], $result['canBypass'], $result['canMergeAnyway'], $result['bypassRole'], array_map(fn (array $blocker): array => [$blocker['kind'], $blocker['fix']], $result['blockers'])];
        $expected[$name] = ['blocked', $canBypass, $canMergeAnyway, $bypassRole, $blockers];
    }

    expect($actual)->toBe($expected);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('saves on the row what GitHub said about a blocked merge, and queues one new read of it', function () {
    [$owner, $thread, $row] = prMergeWorld();
    $reads = [prMergeAnswer(['mergeStateStatus' => 'BEHIND'])];
    $merges = [['merged' => true]];
    prMergeGitHub($reads, $merges);

    prMergeJob($thread, $owner, $row);

    // The page compares later facts with these, so they agree with the blocker.
    expect($row->refresh()->pull_request_mergeable_state)->toBe('behind');
    Queue::assertPushed(RefreshPullRequestMergeabilityJob::class, 1);
});

it('words the blockers with the approvals and the checks', function () {
    $reads = [
        prMergeAnswer(['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED', 'baseRef' => ['branchProtectionRule' => ['requiredApprovingReviewCount' => 2]], 'latestOpinionatedReviews' => ['nodes' => [['state' => 'APPROVED', 'author' => ['login' => 'ana']]]]], [prMergeCheck(conclusion: 'FAILURE')]),
        prMergeAnswer(['mergeStateStatus' => 'UNSTABLE'], [prMergeCheck(conclusion: null)]),
    ];
    $merges = [['merged' => true]];
    prMergeGitHub($reads, $merges);

    expect(array_column(prMergeAttempt()['blockers'], 'detail'))->toBe(['tests', 'ana approved · 1 of 2 required'])
        ->and(prMergeAttempt()['blockers'][0]['label'])->toBe('Required checks are running');
});

it('merges what only optional things stand against, and past blockers only as asked and allowed', function () {
    $optional = prMergeCheck('lint', false, 'FAILURE');
    $cases = [
        'optional checks fail beside passing required ones' => [['mergeStateStatus' => 'UNSTABLE'], [prMergeCheck(), $optional], []],
        'force past Yak\'s own failing check rule' => [['mergeStateStatus' => 'UNSTABLE'], [$optional], ['force' => true]],
        'a clean one with a bypass asked for just merges' => [[], [], ['bypass' => true]],
        'bypass by a person who can' => [['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED', 'viewerCanMergeAsAdmin' => true], [], ['bypass' => true]],
        'requested changes that no rule requires' => [['reviewDecision' => 'CHANGES_REQUESTED', 'latestOpinionatedReviews' => ['nodes' => [['state' => 'CHANGES_REQUESTED', 'author' => ['login' => 'ana']]]]], [], []],
    ];
    $reads = array_values(array_map(fn (array $case): array => prMergeAnswer($case[0], $case[1]), $cases));
    $merges = [['merged' => true]];
    prMergeGitHub($reads, $merges);

    $actual = array_map(fn (array $case): string => prMergeAttempt($case[2])['outcome'], $cases);

    expect($actual)->toBe(array_fill_keys(array_keys($cases), 'merged'));
});

it('reads the merge state again while GitHub works it out, and blocks without a bypass when it stays unknown', function () {
    $unknown = prMergeAnswer(['mergeStateStatus' => 'UNKNOWN', 'viewerCanMergeAsAdmin' => true], permission: 'ADMIN');
    $reads = [$unknown, prMergeAnswer(), $unknown];
    $merges = [['merged' => true]];
    prMergeGitHub($reads, $merges);

    expect(prMergeAttempt()['outcome'])->toBe('merged');
    Sleep::assertSleptTimes(1);

    $result = prMergeAttempt(['bypass' => true]);

    expect([$result['outcome'], $result['canBypass'], $result['blockers'][0]['label']])->toBe(['blocked', false, 'GitHub is still working out the merge state']);
    Sleep::assertSleptTimes(3);
    Http::assertSentCount(6);
});

it('says why nothing merged: a moved head, an ended pull request, or what GitHub answers', function () {
    $reads = [
        prMergeAnswer(['headRefOid' => 'fff999']),
        prMergeAnswer(['state' => 'MERGED']),
        prMergeAnswer(['state' => 'CLOSED']),
        Http::response(['message' => 'Resource protected by organization SAML enforcement.'], 403),
        ['errors' => [['type' => 'RATE_LIMITED', 'message' => 'API rate limit exceeded']]],
        ['data' => ['repository' => null], 'errors' => [['type' => 'NOT_FOUND', 'message' => 'Could not resolve']]],
    ];
    $merges = [['merged' => true]];
    prMergeGitHub($reads, $merges);

    $actual = [];

    foreach (['moved', 'merged', 'closed', 'saml', 'rate limit', 'not found'] as $case) {
        $result = prMergeAttempt();
        $actual[$case] = [$result['outcome'], $result['reason'], $result['headSha']];
    }

    expect($actual)->toBe([
        'moved' => ['head_moved', null, 'fff999'],
        'merged' => ['refused', 'This pull request is already merged.', null],
        'closed' => ['refused', 'This pull request is already closed.', null],
        'saml' => ['refused', 'Resource protected by organization SAML enforcement.', null],
        'rate limit' => ['refused', 'API rate limit exceeded', null],
        'not found' => ['refused', 'GitHub cannot find this pull request.', null],
    ]);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('reports what GitHub answers to the merge itself, and leaves the row open', function () {
    [$owner, $thread, $row] = prMergeWorld();
    $reads = [prMergeAnswer()];
    $merges = [
        Http::response(['message' => 'Head branch was modified.'], 409),
        Http::response(['message' => 'Repository rule violations found'], 405),
        Http::response(['message' => 'Repository rule violations found'], 422),
    ];
    prMergeGitHub($reads, $merges);

    expect(prMergeJob($thread, $owner, $row, keepsOpen: true)->result['outcome'])->toBe('head_moved');

    foreach ([405, 422] as $status) {
        $run = prMergeJob($thread, $owner, $row, keepsOpen: true);
        expect([$run->status, $run->result['outcome'], $run->result['reason']])->toBe(['done', 'refused', 'Repository rule violations found']);
    }

    expect($row->refresh()->only('pull_request_state', 'merge_keeps_open', 'merged_by_user_id'))->toBe(['pull_request_state' => 'open', 'merge_keeps_open' => null, 'merged_by_user_id' => null]);
});

it('keeps the choice after a lost answer of GitHub unless the pull request turns out to be open still', function () {
    [$owner, $thread, $row] = prMergeWorld();
    $lost = ['no answer in time' => fn () => throw new ConnectionException('timed out'), 'a gateway error' => fn () => Http::response('', 502)];
    $second = ['it merged' => [fn () => prMergeAnswer(['state' => 'MERGED']), false], 'it is still open' => [fn () => prMergeAnswer(), null], 'GitHub does not answer' => [fn () => Http::response('', 502), false]];
    $reads = $merges = [];
    prMergeGitHub($reads, $merges);
    $actual = $expected = [];

    foreach ($lost as $how => $merge) {
        foreach ($second as $then => [$read, $kept]) {
            $reads = [prMergeAnswer(), $read];
            $merges = [$merge];
            $result = prMergeJob($thread, $owner, $row, keepsOpen: false)->result;
            $actual["{$how}, {$then}"] = [$result['outcome'], $row->refresh()->merge_keeps_open];
            $expected["{$how}, {$then}"] = ['refused', $kept];
        }
    }

    expect($actual)->toBe($expected);
});

it('asks for the token again when the person has none or GitHub refuses it', function () {
    [$owner, $thread, $row] = prMergeWorld(user: ['github_access_token' => null]);

    expect(prMergeJob($thread, $owner, $row)->result['outcome'])->toBe('needs_token')
        ->and(prMergeAllJob($thread, $owner, [$row->id => 'abc123def'])['outcome'])->toBe('needs_token');
    Http::assertNothingSent();

    $owner->forceFill(['github_access_token' => 'gho_revoked'])->save();
    Http::fake(['api.github.com/graphql' => Http::response(['message' => 'Bad credentials'], 401)]);

    expect(prMergeJob($thread, $owner, $row)->result['outcome'])->toBe('needs_token')
        ->and($owner->refresh()->github_access_token)->toBeNull();
});

it('merges a clean pull request with the seen commit and the choice of the person, and says what it does to the thread', function () {
    [$owner, $thread, $row] = prMergeWorld();
    // The choice that waits with an armed merge is never the choice of a merge by hand.
    prMergeArmed($thread, $row, $owner, ['keeps_open' => true]);
    $choiceAtMerge = 'not merged';
    $reads = [prMergeAnswer()];
    $merges = [function () use ($row, &$choiceAtMerge) {
        $choiceAtMerge = $row->fresh()->merge_keeps_open;

        return ['merged' => true];
    }];
    prMergeGitHub($reads, $merges);
    $actual = $expected = [];

    foreach ([
        'keep open' => [true, null, false],
        'close although more is left' => [false, 'the docs', true],
        'no choice, more is left' => [null, 'the docs', false],
        'no choice, nothing is left' => [null, null, true],
    ] as $case => [$keepsOpen, $remaining, $closes]) {
        $thread->forceFill(['remaining_work' => $remaining])->save();
        $row->forceFill(['pull_request_state' => 'open', 'merged_by_user_id' => null, 'merge_keeps_open' => null])->save();
        $run = prMergeJob($thread, $owner, $row, keepsOpen: $keepsOpen);
        $actual[$case] = [$choiceAtMerge, $row->refresh()->merge_keeps_open, $row->merged_by_user_id, $run->result['closesThread']];
        $expected[$case] = [$keepsOpen, $keepsOpen, $owner->id, $closes];
    }

    expect($actual)->toBe($expected)
        ->and($run->status)->toBe('done')
        ->and($run->result)->toMatchArray(['outcome' => 'merged', 'method' => 'squash', 'branchDeleted' => true, 'rowId' => $row->id])
        ->and($row->pull_request_state)->toBe('merged')
        ->and($owner->refresh()->last_merge_method)->toBe('squash')
        // The merge answers before the thread closes.
        ->and($thread->refresh()->status)->toBe(ThreadStatus::Open);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/repos/acme/api/pulls/7/merge') && $request['sha'] === 'abc123def' && $request['merge_method'] === 'squash' && $request->hasHeader('Authorization', 'Bearer gho_owner'));
    Queue::assertPushed(RefreshPullRequestMergeabilityJob::class);
    Queue::assertPushed(CloseEndedThreadJob::class, fn (CloseEndedThreadJob $job): bool => $job->threadId === $thread->id && $job->hasRepositoryRows);

    app()->call([Queue::pushed(CloseEndedThreadJob::class)->last(), 'handle']);

    expect($thread->refresh()->only('status', 'close_reason'))->toBe(['status' => ThreadStatus::Closed, 'close_reason' => 'pr_merged']);
});

it('says the thread stays open while another pull request or the main thread has work', function () {
    [$owner, $thread, $row] = prMergeWorld();
    prMergeExtraRow($thread, 8, 'acme/web', 'bbb2222');
    $reads = [prMergeAnswer()];
    $merges = [['merged' => true]];
    prMergeGitHub($reads, $merges);

    expect(prMergeJob($thread, $owner, $row)->result['closesThread'])->toBeFalse();

    $child = Thread::factory()->child($thread)->create(['status' => ThreadStatus::Closed]);
    $row->forceFill(['thread_id' => $child->id, 'pull_request_state' => 'open'])->save();

    expect(prMergeJob($thread, $owner, $row)->result['closesThread'])->toBeFalse();
});

it('uses the method that was asked for when the repository allows it, and remembers it', function () {
    [$owner, $thread, $row] = prMergeWorld();
    $reads = [prMergeAnswer()];
    $merges = [['merged' => true]];
    prMergeGitHub($reads, $merges);
    $methods = [];

    foreach (['merge', null, 'rebase'] as $requested) {
        $row->forceFill(['pull_request_state' => 'open'])->save();
        $methods[] = prMergeJob($thread, $owner, $row, $requested)->result['method'];
    }

    // Rebase is off in the repository, so the last method the person used goes out.
    expect($methods)->toBe(['merge', 'merge', 'merge'])
        ->and($owner->refresh()->last_merge_method)->toBe('merge');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT' && $request['merge_method'] !== 'merge');
});

it('keeps the thread open for work named after a merge that failed, and for a merge armed after it', function (bool $isArmed) {
    [$owner, $thread, $row] = prMergeWorld();
    // GitHub is down for the second read too when a merge is armed, so the old choice is still on the row then.
    $reads = [prMergeAnswer(), $isArmed ? Http::response('', 502) : prMergeAnswer()];
    $merges = [Http::response('', 502)];
    prMergeGitHub($reads, $merges);
    prMergeJob($thread, $owner, $row, keepsOpen: false);

    if ($isArmed) {
        app(ArmedMerges::class)->arm($thread, $row->refresh(), $owner, 'abc123def', null, 'menu', keepsOpen: true);
    } else {
        $thread->forceFill(['remaining_work' => 'the docs'])->save();
    }

    app(RecordPullRequestOutcome::class)->record($row->pull_request_url, merged: true);

    prMergeCloseThreads();

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
})->with(['work named later' => false, 'a merge armed later' => true]);

it('follows what the agent says is left for merge all without a choice, not the choice of a merge that waits', function (?string $remaining, bool $waitingChoice, bool $isWebhookFirst, bool $isOpen) {
    [$owner, $thread, $row] = prMergeWorld();
    $thread->forceFill(['remaining_work' => $remaining])->save();
    prMergeArmed($thread, $row, $owner, ['keeps_open' => $waitingChoice]);
    $reads = [prMergeAnswer()];
    $merges = [function () use ($row, $isWebhookFirst) {
        $isWebhookFirst && app(RecordPullRequestOutcome::class)->record($row->pull_request_url, merged: true);

        return ['merged' => true];
    }];
    prMergeGitHub($reads, $merges);

    $result = prMergeAllJob($thread, $owner, [$row->id => 'abc123def']);
    prMergeCloseThreads();

    expect([$result['outcome'], $result['closesThread'], $thread->refresh()->isOpen()])->toBe(['merged', ! $isOpen, $isOpen]);
})->with([
    'more is left, the waiting merge closes' => ['the docs', false, false, true],
    'the same, and the webhook is faster' => ['the docs', false, true, true],
    'nothing is left, the waiting merge keeps open' => [null, true, false, false],
]);

it('merges all given pull requests in the stored order and stops at the first that cannot merge', function () {
    [$owner, $thread, $first] = prMergeWorld();
    $second = prMergeExtraRow($thread, 8, 'acme/web', 'bbb2222');
    $third = prMergeExtraRow($thread, 9, 'acme/docs', 'ccc3333');
    $secondAnswer = prMergeAnswer(['headRefOid' => 'bbb2222']);
    $reads = [prMergeAnswer(), prMergeAnswer(['headRefOid' => 'bbb2222', 'mergeStateStatus' => 'BEHIND']), prMergeAnswer(), $secondAnswer];
    $merges = [['merged' => true]];
    prMergeGitHub($reads, $merges);

    $result = prMergeAllJob($thread, $owner, [$first->id => 'abc123def', $second->id => 'bbb2222', $third->id => 'ccc3333']);

    expect($result['outcome'])->toBe('stopped')
        ->and(array_column($result['merged'], 'number'))->toBe([7])
        ->and($result['stoppedAt']['number'])->toBe(8)
        ->and($result['stoppedAt']['result']['blockers'][0]['kind'])->toBe('behind')
        ->and($third->refresh()->pull_request_state)->toBe('open');

    // Given in reverse order, without the third one.
    $first->refresh()->forceFill(['pull_request_state' => 'open'])->save();
    $result = prMergeAllJob($thread, $owner, [$second->id => 'bbb2222', $first->id => 'abc123def'], keepsOpen: true);

    expect($result['outcome'])->toBe('merged')
        ->and(array_column($result['merged'], 'number'))->toBe([7, 8])
        ->and($result['stoppedAt'])->toBeNull()
        ->and($result['closesThread'])->toBeFalse()
        ->and($first->refresh()->merge_keeps_open)->toBeTrue()
        ->and($third->refresh()->pull_request_state)->toBe('open');
});

it('says that merge all closes the thread when it merged the last pull request without a choice', function () {
    [$owner, $thread, $row] = prMergeWorld();
    $reads = [prMergeAnswer()];
    $merges = [['merged' => true]];
    prMergeGitHub($reads, $merges);

    expect(prMergeAllJob($thread, $owner, [$row->id => 'abc123def'])['closesThread'])->toBeTrue();
});
