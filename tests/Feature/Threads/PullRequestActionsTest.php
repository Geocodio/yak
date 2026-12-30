<?php

use App\Actions\RecordPullRequestOutcome;
use App\Channels\GitHub\AppService;
use App\Enums\ThreadStatus;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\Threads\ChangePullRequestJob;
use App\Jobs\Threads\CheckArmedMergeJob;
use App\Jobs\Threads\CloseEndedThreadJob;
use App\Jobs\Threads\FixMergeConflictsJob;
use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Jobs\Threads\MergePullRequestJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\ActionRun;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryRemoteReads;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\PullRequestMerger;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\Services\Threads\PullRequests\RepositoryMergeSettings;
use App\Services\Threads\ThreadAccess;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/** @return array{user: User, thread: Thread, row: ThreadRepository} */
function mergeWorld(array $row = [], array $user = []): array
{
    $person = User::factory()->withGitHub()->create(['github_access_token' => 'gho_person', 'github_access_token_expires_at' => null, ...$user]);
    $thread = Thread::factory()->create(['owner_user_id' => $person->id, 'created_by_user_id' => $person->id]);
    $pullRequest = ThreadRepository::factory()->for($thread)->withPullRequest(7)->create([
        'repo' => 'acme/api', 'pull_request_head_sha' => 'abc123def', 'pull_request_mergeable_state' => 'clean', 'ci_status' => 'passing', 'merge_position' => 1, ...$row,
    ]);
    RemoteRead::put('merge-settings:acme/api', ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => true]);

    return ['user' => $person, 'thread' => $thread, 'row' => $pullRequest];
}

/** GitHub's GraphQL answer for one pull request. */
function githubPullRequest(array $overrides = [], string $permission = 'WRITE', array $checks = []): array
{
    return ['data' => ['repository' => ['viewerPermission' => $permission, 'pullRequest' => [
        'id' => 'PR_node7', 'state' => 'OPEN', 'isDraft' => false, 'headRefOid' => 'abc123def', 'mergeStateStatus' => 'CLEAN', 'reviewDecision' => 'APPROVED', 'viewerCanMergeAsAdmin' => false,
        'baseRef' => ['branchProtectionRule' => ['requiredApprovingReviewCount' => 2]],
        'latestOpinionatedReviews' => ['nodes' => []],
        'commits' => ['nodes' => [['commit' => ['statusCheckRollup' => ['contexts' => ['nodes' => $checks]]]]]],
        ...$overrides,
    ]]]];
}

function failedCheck(string $name, bool $isRequired): array
{
    return ['__typename' => 'CheckRun', 'name' => $name, 'status' => 'COMPLETED', 'conclusion' => 'FAILURE', 'detailsUrl' => 'https://ci.example/1', 'isRequired' => $isRequired];
}

function passedCheck(string $name, bool $isRequired): array
{
    return ['__typename' => 'CheckRun', 'name' => $name, 'status' => 'COMPLETED', 'conclusion' => 'SUCCESS', 'detailsUrl' => 'https://ci.example/2', 'isRequired' => $isRequired];
}

function runMerge(array $world, string $sha = 'abc123def', ?string $method = null, bool $bypass = false): ActionRun
{
    $run = ActionRuns::start($world['thread'], MergePullRequestJob::kindFor($world['row']->id), $world['user']);
    (new MergePullRequestJob($run->id, $world['user']->id, $world['row']->id, $sha, $method, $bypass))->handle();

    return $run->refresh();
}

beforeEach(function () {
    Http::preventStrayRequests();
    // A merge queues the refresh of the pull request facts and of the sibling blocks.
    Queue::fake([RefreshPullRequestMergeabilityJob::class, RefreshSiblingBlocksJob::class]);
});

it('merges a clean pull request at once with the seen commit and the default method', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/acme/api/pulls/7/merge' => Http::response(['merged' => true])]);

    $run = runMerge($world);

    expect($run->status)->toBe('done')
        ->and($run->result)->toMatchArray(['outcome' => 'merged', 'method' => 'squash', 'branchDeleted' => true, 'rowId' => $world['row']->id]);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/pulls/7/merge') && $request['sha'] === 'abc123def' && $request['merge_method'] === 'squash' && $request->hasHeader('Authorization', 'Bearer gho_person'));
    expect($world['row']->refresh()->pull_request_state)->toBe('merged')
        ->and($world['user']->refresh()->last_merge_method)->toBe('squash');
    Queue::assertPushed(RefreshPullRequestMergeabilityJob::class);
});

it('answers the merge without waiting for the thread to close, and says that the merge closes it', function () {
    Queue::fake([RefreshPullRequestMergeabilityJob::class, RefreshSiblingBlocksJob::class, CloseEndedThreadJob::class]);
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/acme/api/pulls/7/merge' => Http::response(['merged' => true])]);

    $run = runMerge($world);

    expect($run->result['outcome'])->toBe('merged')
        ->and($run->result['closesThread'])->toBeTrue()
        ->and($world['row']->refresh()->pull_request_state)->toBe('merged')
        ->and($world['thread']->refresh()->status)->toBe(ThreadStatus::Open);
    Queue::assertPushed(CloseEndedThreadJob::class, fn (CloseEndedThreadJob $job): bool => $job->threadId === $world['thread']->id && $job->hasRepositoryRows);

    Queue::pushed(CloseEndedThreadJob::class)->each(fn (CloseEndedThreadJob $job) => app()->call([$job, 'handle']));

    expect($world['thread']->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($world['thread']->close_reason)->toBe('pr_merged');
});

it('says that a merge leaves the thread open while another of its pull requests is open', function () {
    Queue::fake([RefreshPullRequestMergeabilityJob::class, RefreshSiblingBlocksJob::class, CloseEndedThreadJob::class]);
    $world = mergeWorld();
    ThreadRepository::factory()->for($world['thread'])->changes()->withPullRequest(8)->create(['repo' => 'acme/web', 'pull_request_head_sha' => 'bbb222', 'merge_position' => 2]);
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/acme/api/pulls/7/merge' => Http::response(['merged' => true])]);

    expect(runMerge($world)->result['closesThread'])->toBeFalse();
});

it('says that merging a closed sub-thread leaves the thread open while its main thread has work', function () {
    Queue::fake([RefreshPullRequestMergeabilityJob::class, RefreshSiblingBlocksJob::class, CloseEndedThreadJob::class]);
    $world = mergeWorld();
    $child = Thread::factory()->child($world['thread'])->create(['status' => ThreadStatus::Closed]);
    $world['row']->forceFill(['thread_id' => $child->id])->save();
    ThreadRepository::factory()->for($world['thread'])->changes()->withPullRequest(8)->create(['repo' => 'acme/web', 'pull_request_head_sha' => 'bbb222', 'merge_position' => 2]);
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/acme/api/pulls/7/merge' => Http::response(['merged' => true])]);

    expect(runMerge($world)->result['closesThread'])->toBeFalse();
});

it('keeps the choice of the person who merges before GitHub hears of the merge, and says what it does to the thread', function (?bool $keepsOpen, ?string $remainingWork, bool $closesThread) {
    Queue::fake([RefreshPullRequestMergeabilityJob::class, RefreshSiblingBlocksJob::class, CloseEndedThreadJob::class]);
    $world = mergeWorld();
    $world['thread']->forceFill(['remaining_work' => $remainingWork])->save();
    // The choice that waits with another person's merge is never theirs.
    ArmedMerge::factory()->create(['thread_id' => $world['thread']->id, 'thread_repository_id' => $world['row']->id, 'keeps_open' => true]);
    $choiceAtMerge = 'not merged';
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/acme/api/pulls/7/merge' => function () use ($world, &$choiceAtMerge) {
        $choiceAtMerge = $world['row']->fresh()->merge_keeps_open;

        return Http::response(['merged' => true]);
    }]);
    $run = ActionRuns::start($world['thread'], MergePullRequestJob::kindFor($world['row']->id), $world['user']);

    (new MergePullRequestJob($run->id, $world['user']->id, $world['row']->id, 'abc123def', null, false, false, $keepsOpen))->handle();

    expect($choiceAtMerge)->toBe($keepsOpen)
        ->and($world['row']->refresh()->merged_by_user_id)->toBe($world['user']->id)
        ->and($world['row']->merge_keeps_open)->toBe($keepsOpen)
        ->and($run->refresh()->result['closesThread'])->toBe($closesThread);
})->with([
    'keep open' => [true, null, false],
    'close although more is left' => [false, 'the docs', true],
    'no choice, more is left' => [null, 'the docs', false],
    'no choice, nothing is left' => [null, null, true],
]);

it('forgets the choice when GitHub refuses the merge', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/acme/api/pulls/7/merge' => Http::response(['message' => 'Repository rule violations found'], 405)]);
    $run = ActionRuns::start($world['thread'], MergePullRequestJob::kindFor($world['row']->id), $world['user']);

    (new MergePullRequestJob($run->id, $world['user']->id, $world['row']->id, 'abc123def', null, false, false, true))->handle();

    expect($run->refresh()->result['outcome'])->toBe('refused')
        ->and($world['row']->refresh()->merge_keeps_open)->toBeNull()
        ->and($world['row']->merged_by_user_id)->toBeNull();
});

it('keeps the choice after a lost answer of GitHub unless the pull request turns out to be open still', function (Closure $answer, Closure $secondRead, ?bool $expected) {
    Sleep::fake();
    $world = mergeWorld();
    Http::fake([
        'api.github.com/graphql' => Http::sequence()->push(githubPullRequest())->pushResponse($secondRead()),
        'api.github.com/repos/acme/api/pulls/7/merge' => $answer,
    ]);
    $run = ActionRuns::start($world['thread'], MergePullRequestJob::kindFor($world['row']->id), $world['user']);

    (new MergePullRequestJob($run->id, $world['user']->id, $world['row']->id, 'abc123def', null, false, false, false))->handle();

    expect($run->refresh()->result['outcome'])->toBe('refused')
        ->and($world['row']->refresh()->merge_keeps_open)->toBe($expected);
})->with([
    'no answer in time' => [fn () => throw new ConnectionException('timed out')],
    'a gateway error' => [fn () => Http::response('', 502)],
])->with([
    'it merged' => [fn () => Http::response(githubPullRequest(['state' => 'MERGED'])), false],
    'it is still open' => [fn () => Http::response(githubPullRequest()), null],
    'GitHub does not answer again' => [fn () => Http::response('', 502), false],
]);

it('keeps the thread open for work named after a merge that failed, and for a merge armed after it', function (bool $isArmed) {
    Sleep::fake();
    Queue::fake([CheckArmedMergeJob::class, RefreshPullRequestMergeabilityJob::class, RefreshSiblingBlocksJob::class]);
    $world = mergeWorld();
    // GitHub is down for the second read too when a merge is armed, so the old choice is still on the row then.
    Http::fake([
        'api.github.com/graphql' => Http::sequence()->push(githubPullRequest())->pushResponse($isArmed ? Http::response('', 502) : Http::response(githubPullRequest())),
        'api.github.com/repos/acme/api/pulls/7/merge' => Http::response('', 502),
    ]);
    $run = ActionRuns::start($world['thread'], MergePullRequestJob::kindFor($world['row']->id), $world['user']);
    (new MergePullRequestJob($run->id, $world['user']->id, $world['row']->id, 'abc123def', null, false, false, false))->handle();

    if ($isArmed) {
        app(ArmedMerges::class)->arm($world['thread'], $world['row']->refresh(), $world['user'], 'abc123def', null, 'menu', keepsOpen: true);
    } else {
        $world['thread']->forceFill(['remaining_work' => 'the docs'])->save();
    }

    app(RecordPullRequestOutcome::class)->record($world['row']->pull_request_url, merged: true);

    expect($world['thread']->refresh()->status)->toBe(ThreadStatus::Open);
})->with(['work named later' => [false], 'a merge armed later' => [true]]);

it('follows what the agent says is left for a merge without a choice, not the choice of another merge that waits', function (?string $remainingWork, bool $waitingChoice, bool $isWebhookFirst, bool $isOpen) {
    Queue::fake([CheckArmedMergeJob::class, RefreshPullRequestMergeabilityJob::class, RefreshSiblingBlocksJob::class]);
    $world = mergeWorld();
    $world['thread']->forceFill(['remaining_work' => $remainingWork])->save();
    app(ArmedMerges::class)->arm($world['thread'], $world['row'], $world['user'], 'abc123def', null, 'menu', keepsOpen: $waitingChoice);
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/acme/api/pulls/7/merge' => function () use ($world, $isWebhookFirst) {
        $isWebhookFirst && app(RecordPullRequestOutcome::class)->record($world['row']->pull_request_url, merged: true);

        return Http::response(['merged' => true]);
    }]);
    $run = ActionRuns::start($world['thread'], MergeAllPullRequestsJob::KIND, $world['user']);

    // As the desktop app starts it: with no choice.
    (new MergeAllPullRequestsJob($run->id, $world['thread']->id, $world['user']->id, [$world['row']->id => 'abc123def'], null))->handle();

    expect($run->refresh()->result['outcome'])->toBe('merged')
        ->and($run->result['closesThread'])->toBe(! $isOpen)
        ->and($world['thread']->refresh()->isOpen())->toBe($isOpen);
})->with([
    'more is left, the waiting merge closes' => ['the docs', false, false, true],
    'the same, and the webhook is faster' => ['the docs', false, true, true],
    'nothing is left, the waiting merge keeps open' => [null, true, false, false],
]);

it('passes the choice from the request to the merge jobs', function (array $payload, ?bool $keepsOpen) {
    $world = mergeWorld();
    Queue::fake();

    $this->actingAs($world['user'])->postJson(route('threads.pull-requests.merge', ['thread' => $world['thread'], 'row' => $world['row']->id]), ['head_sha' => 'abc123def', ...$payload])->assertStatus(202);
    $this->actingAs($world['user'])->postJson(route('threads.pull-requests.merge-all', $world['thread']), ['heads' => [(string) $world['row']->id => 'abc123def'], ...$payload])->assertStatus(202);

    Queue::assertPushed(MergePullRequestJob::class, fn (MergePullRequestJob $job): bool => $job->keepsOpen === $keepsOpen);
    Queue::assertPushed(MergeAllPullRequestsJob::class, fn (MergeAllPullRequestsJob $job): bool => $job->keepsOpen === $keepsOpen);
})->with([
    'keep open' => [['keep_open' => true], true],
    'close' => [['keep_open' => false], false],
    'not said' => [[], null],
]);

it('merges an unstable pull request when only optional checks fail', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['mergeStateStatus' => 'UNSTABLE'], 'WRITE', [passedCheck('tests', true), failedCheck('lint', false)])), 'api.github.com/repos/*' => Http::response(['merged' => true])]);

    expect(runMerge($world)->result['outcome'])->toBe('merged');
});

it('answers head_moved and merges nothing when the head is not the one the page showed', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['headRefOid' => 'fff999']))]);

    $run = runMerge($world, 'abc123def');

    expect($run->result)->toMatchArray(['outcome' => 'head_moved', 'headSha' => 'fff999']);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('answers head_moved when GitHub answers 409 to the merge', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/*' => Http::response(['message' => 'Head branch was modified.'], 409)]);

    expect(runMerge($world)->result['outcome'])->toBe('head_moved');
});

it('lists every blocker with its fix and whether the person can bypass', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest([
        'mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED', 'viewerCanMergeAsAdmin' => true,
        'latestOpinionatedReviews' => ['nodes' => [['state' => 'APPROVED', 'author' => ['login' => 'ana']]]],
    ], 'ADMIN', [failedCheck('tests', true)]))]);

    $result = runMerge($world)->result;

    expect($result['outcome'])->toBe('blocked')
        ->and($result['canBypass'])->toBeTrue()
        ->and($result['bypassRole'])->toBe('repository admin')
        ->and(collect($result['blockers'])->map(fn (array $blocker): array => [$blocker['kind'], $blocker['fix']])->all())->toBe([['failing_check', 'ask_yak'], ['missing_approval', 'request_review']])
        ->and($result['blockers'][1]['detail'])->toBe('ana approved · 1 of 2 required');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('names conflicts, a branch that is behind, and a draft as blockers', function (string $status, bool $isDraft, string $kind, ?string $fix) {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['mergeStateStatus' => $status, 'isDraft' => $isDraft]))]);

    $blockers = runMerge($world)->result['blockers'];

    expect(collect($blockers)->firstWhere('kind', $kind)['fix'])->toBe($fix)
        // The page compares later facts with these, so they agree with the blocker.
        ->and($world['row']->refresh()->pull_request_mergeable_state)->toBe(strtolower($status));
    Queue::assertPushed(RefreshPullRequestMergeabilityJob::class, 1);
})->with([
    'conflicts' => ['DIRTY', false, 'conflicts', 'ask_yak'],
    'behind' => ['BEHIND', false, 'behind', 'update_branch'],
    'draft' => ['DRAFT', true, 'draft', null],
]);

it('merges past the blockers only when bypass is asked for and GitHub says the person can', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED', 'viewerCanMergeAsAdmin' => true], 'ADMIN')), 'api.github.com/repos/*' => Http::response(['merged' => true])]);

    expect(runMerge($world, bypass: true)->result['outcome'])->toBe('merged');
});

it('does not bypass when GitHub says the person cannot, even when asked', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED', 'viewerCanMergeAsAdmin' => false]))]);

    $result = runMerge($world, bypass: true)->result;

    expect($result)->toMatchArray(['outcome' => 'blocked', 'canBypass' => false, 'bypassRole' => null]);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('never offers or makes a bypass past conflicts or a draft, which no role can merge', function (array $overrides) {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['viewerCanMergeAsAdmin' => true, ...$overrides], 'ADMIN', [failedCheck('tests', true)]))]);

    $result = runMerge($world, bypass: true)->result;

    expect($result)->toMatchArray(['outcome' => 'blocked', 'canBypass' => false, 'bypassRole' => null]);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
})->with([
    'conflicts' => [['mergeStateStatus' => 'DIRTY']],
    'draft' => [['mergeStateStatus' => 'DRAFT', 'isDraft' => true]],
]);

it('does not bypass when the pull request is clean and bypass is asked for: it just merges', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/*' => Http::response(['merged' => true])]);

    expect(runMerge($world, bypass: true)->result['outcome'])->toBe('merged');
});

it('reports GitHub\'s own reason when it refuses the merge', function (int $status) {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/*' => Http::response(['message' => 'Repository rule violations found'], $status)]);

    $run = runMerge($world);

    expect($run->status)->toBe('done')
        ->and($run->result)->toMatchArray(['outcome' => 'refused', 'reason' => 'Repository rule violations found']);
    expect($world['row']->refresh()->pull_request_state)->toBe('open');
})->with([405, 422]);

it('answers needs_token and forgets the token when GitHub answers 401', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(['message' => 'Bad credentials'], 401)]);

    expect(runMerge($world)->result['outcome'])->toBe('needs_token');
    expect($world['user']->refresh()->github_access_token)->toBeNull();
});

it('answers needs_token without calling GitHub when the person has no token', function () {
    $world = mergeWorld(user: ['github_access_token' => null]);

    expect(runMerge($world)->result['outcome'])->toBe('needs_token');
    Http::assertNothingSent();
});

it('uses the last method the person merged with when the repository allows it, else the first allowed', function () {
    expect(RepositoryMergeSettings::defaultMethod(['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => false], User::factory()->make(['last_merge_method' => 'merge'])))->toBe('merge')
        ->and(RepositoryMergeSettings::defaultMethod(['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => false], User::factory()->make(['last_merge_method' => 'rebase'])))->toBe('squash')
        ->and(RepositoryMergeSettings::defaultMethod(['squash' => false, 'merge' => true, 'rebase' => true, 'deletesBranchOnMerge' => false], User::factory()->make(['last_merge_method' => null])))->toBe('merge')
        ->and(RepositoryMergeSettings::defaultMethod(null, null))->toBeNull();
});

it('remembers the method on the person and merges with it next time', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/*' => Http::response(['merged' => true])]);

    runMerge($world, method: 'merge');

    expect($world['user']->refresh()->last_merge_method)->toBe('merge');

    $second = ThreadRepository::factory()->for($world['thread'])->withPullRequest(8)->create(['repo' => 'acme/lib', 'pull_request_head_sha' => 'abc123def', 'merge_position' => 2]);
    RemoteRead::put('merge-settings:acme/lib', ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => true]);
    $run = ActionRuns::start($world['thread'], MergePullRequestJob::kindFor($second->id), $world['user']);
    (new MergePullRequestJob($run->id, $world['user']->id, $second->id, 'abc123def', null, false))->handle();

    expect($run->refresh()->result['method'])->toBe('merge');
});

it('falls back to the default method when the requested one is off in the repository', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest()), 'api.github.com/repos/*' => Http::response(['merged' => true])]);

    expect(runMerge($world, method: 'rebase')->result['method'])->toBe('squash');
});

it('converts to draft and marks ready for review, and does nothing when it is already so', function (string $action, bool $isDraftNow, string $mutation, bool $sendsMutation) {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::sequence()->push(githubPullRequest(['isDraft' => $isDraftNow]))->push(['data' => []])]);

    $run = ActionRuns::start($world['thread'], ChangePullRequestJob::kindFor($action, $world['row']->id), $world['user']);
    (new ChangePullRequestJob($run->id, $action, $world['user']->id, $world['row']->id))->handle();

    expect($run->refresh()->result)->toBe(['outcome' => 'done', 'reason' => null]);
    Http::assertSent(fn (Request $request): bool => str_contains($request->body(), $mutation) === $sendsMutation || ! $sendsMutation);
    expect(collect(Http::recorded())->filter(fn (array $pair): bool => str_contains($pair[0]->body(), 'mutation'))->count())->toBe($sendsMutation ? 1 : 0);
})->with([
    'to draft' => ['draft', false, 'convertPullRequestToDraft', true],
    'to ready' => ['ready', true, 'markPullRequestReadyForReview', true],
    'already draft' => ['draft', true, 'convertPullRequestToDraft', false],
]);

it('updates the branch with the expected head and asks for a review', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/repos/acme/api/pulls/7/update-branch' => Http::response(['message' => 'Updating pull request branch.'], 202), 'api.github.com/repos/acme/api/pulls/7/requested_reviewers' => Http::response([], 201)]);

    foreach ([['update-branch', 'abc123def', []], ['request-review', null, ['ana', 'bob']]] as [$action, $head, $reviewers]) {
        $run = ActionRuns::start($world['thread'], ChangePullRequestJob::kindFor($action, $world['row']->id), $world['user']);
        (new ChangePullRequestJob($run->id, $action, $world['user']->id, $world['row']->id, $head, $reviewers))->handle();
        expect($run->refresh()->result['outcome'])->toBe('done');
    }

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/update-branch') && $request['expected_head_sha'] === 'abc123def');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/requested_reviewers') && $request['reviewers'] === ['ana', 'bob']);
});

it('asks the new reviewer before it takes the old request back, and stores both at once', function () {
    $world = mergeWorld();
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $world['row']->update(['pull_request_requested_reviewers' => ['ana']]);
    Http::fake(['api.github.com/repos/acme/api/pulls/7/requested_reviewers' => Http::response([], 200)]);
    Queue::fake();

    $this->actingAs($world['user'])->postJson(route('threads.pull-requests.request-review', [$world['thread'], $world['row']->id]), ['reviewers' => ['Bob'], 'removed' => ['ana']])->assertAccepted();
    Queue::assertPushed(ChangePullRequestJob::class, function (ChangePullRequestJob $job): bool {
        $job->handle();

        return true;
    });

    expect(collect(Http::recorded())->map(fn (array $pair): array => [$pair[0]->method(), $pair[0]['reviewers']])->all())->toBe([['POST', ['Bob']], ['DELETE', ['ana']]])
        ->and($world['row']->refresh()->pull_request_requested_reviewers)->toBe(['bob'])
        ->and($world['row']->pull_request_review_requested_at)->not->toBeNull();
});

it('keeps the reviewers when GitHub refuses the new one', function () {
    $world = mergeWorld();
    $world['row']->update(['pull_request_requested_reviewers' => ['ana']]);
    Http::fake(['api.github.com/repos/*' => Http::response(['message' => 'Reviews may only be requested from collaborators.'], 422)]);

    $run = ActionRuns::start($world['thread'], ChangePullRequestJob::kindFor('request-review', $world['row']->id), $world['user']);
    (new ChangePullRequestJob($run->id, 'request-review', $world['user']->id, $world['row']->id, null, ['bob'], ['ana']))->handle();

    expect($run->refresh()->result)->toBe(['outcome' => 'refused', 'reason' => 'Reviews may only be requested from collaborators.'])
        ->and($world['row']->refresh()->pull_request_requested_reviewers)->toBe(['ana']);
});

it('reports GitHub\'s refusal of a small action and a missing token', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/repos/*' => Http::response(['message' => 'merge conflict between base and head'], 422)]);

    $run = ActionRuns::start($world['thread'], ChangePullRequestJob::kindFor('update-branch', $world['row']->id), $world['user']);
    (new ChangePullRequestJob($run->id, 'update-branch', $world['user']->id, $world['row']->id, 'abc123def'))->handle();

    expect($run->refresh()->result)->toBe(['outcome' => 'refused', 'reason' => 'merge conflict between base and head']);

    $world['user']->forceFill(['github_access_token' => null])->save();
    $run = ActionRuns::start($world['thread'], ChangePullRequestJob::kindFor('draft', $world['row']->id), $world['user']);
    (new ChangePullRequestJob($run->id, 'draft', $world['user']->id, $world['row']->id))->handle();

    expect($run->refresh()->result['outcome'])->toBe('needs_token');
});

it('merges all in the stored order and stops at the first pull request that cannot merge', function () {
    $world = mergeWorld();
    $second = ThreadRepository::factory()->for($world['thread'])->changes()->withPullRequest(8)->create(['repo' => 'acme/web', 'pull_request_head_sha' => 'bbb222', 'merge_position' => 2]);
    $third = ThreadRepository::factory()->for($world['thread'])->changes()->withPullRequest(9)->create(['repo' => 'acme/docs', 'pull_request_head_sha' => 'ccc333', 'merge_position' => 3]);
    RemoteRead::put('merge-settings:acme/web', ['squash' => true, 'merge' => true, 'rebase' => true, 'deletesBranchOnMerge' => false]);
    Http::fake([
        'api.github.com/graphql' => Http::sequence()
            ->push(githubPullRequest())
            ->push(githubPullRequest(['headRefOid' => 'bbb222', 'mergeStateStatus' => 'BEHIND'])),
        'api.github.com/repos/acme/api/pulls/7/merge' => Http::response(['merged' => true]),
    ]);

    $run = ActionRuns::start($world['thread'], MergeAllPullRequestsJob::KIND, $world['user']);
    (new MergeAllPullRequestsJob($run->id, $world['thread']->id, $world['user']->id, [$world['row']->id => 'abc123def', $second->id => 'bbb222', $third->id => 'ccc333'], null))->handle();

    $result = $run->refresh()->result;
    expect($result['outcome'])->toBe('stopped')
        ->and($result['merged'])->toHaveCount(1)
        ->and($result['merged'][0]['number'])->toBe(7)
        ->and($result['stoppedAt']['number'])->toBe(8)
        ->and($result['stoppedAt']['result']['outcome'])->toBe('blocked')
        ->and($result['stoppedAt']['result']['blockers'][0]['kind'])->toBe('behind');
    expect($third->refresh()->pull_request_state)->toBe('open');
});

it('merges all when every pull request is clean', function (?bool $keepsOpen) {
    $world = mergeWorld();
    $second = ThreadRepository::factory()->for($world['thread'])->changes()->withPullRequest(8)->create(['repo' => 'acme/web', 'pull_request_head_sha' => 'bbb222', 'merge_position' => 2]);
    RemoteRead::put('merge-settings:acme/web', ['squash' => true, 'merge' => true, 'rebase' => true, 'deletesBranchOnMerge' => false]);
    Http::fake(['api.github.com/graphql' => Http::sequence()->push(githubPullRequest())->push(githubPullRequest(['headRefOid' => 'bbb222'])), 'api.github.com/repos/*' => Http::response(['merged' => true])]);

    $run = ActionRuns::start($world['thread'], MergeAllPullRequestsJob::KIND, $world['user']);
    (new MergeAllPullRequestsJob($run->id, $world['thread']->id, $world['user']->id, [$world['row']->id => 'abc123def', $second->id => 'bbb222'], null, $keepsOpen))->handle();

    expect($run->refresh()->result['outcome'])->toBe('merged')
        ->and($run->result['merged'])->toHaveCount(2)
        ->and($run->result['stoppedAt'])->toBeNull()
        ->and($run->result['closesThread'])->toBe($keepsOpen !== true);
})->with(['no choice' => [null], 'keep open' => [true]]);

it('queues each action from its request and makes no outside call', function (string $route, array $payload) {
    $world = mergeWorld();
    Queue::fake();

    $response = $this->actingAs($world['user'])->postJson(route($route, ['thread' => $world['thread'], 'row' => $world['row']->id]), $payload);

    $response->assertStatus(202)->assertJsonPath('status', 'pending');
    Http::assertNothingSent();
    Queue::assertPushed(str_contains($route, 'merge') ? MergePullRequestJob::class : ChangePullRequestJob::class);
})->with([
    'merge' => ['threads.pull-requests.merge', ['head_sha' => 'abc123def', 'method' => 'squash']],
    'draft' => ['threads.pull-requests.draft', []],
    'ready' => ['threads.pull-requests.ready', []],
    'update branch' => ['threads.pull-requests.update-branch', ['head_sha' => 'abc123def']],
    'request review' => ['threads.pull-requests.request-review', ['reviewers' => ['ana']]],
]);

it('answers 403 to a person who can see the thread but not drive it, and queues nothing', function (string $route, array $payload) {
    $world = mergeWorld();
    Queue::fake();
    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());
    $parameters = ['thread' => $world['thread'], 'row' => $world['row']->id];

    $this->actingAs($world['user'])->postJson($route === 'threads.pull-requests.merge-all' ? route($route, ['thread' => $world['thread']]) : route($route, $parameters), $payload)->assertForbidden();

    Queue::assertNothingPushed();
})->with([
    'merge' => ['threads.pull-requests.merge', ['head_sha' => 'abc123def']],
    'merge all' => ['threads.pull-requests.merge-all', ['heads' => [1 => 'abc123def']]],
    'draft' => ['threads.pull-requests.draft', []],
    'ready' => ['threads.pull-requests.ready', []],
    'update branch' => ['threads.pull-requests.update-branch', ['head_sha' => 'abc123def']],
    'request review' => ['threads.pull-requests.request-review', ['reviewers' => ['ana']]],
]);

it('a second merge click joins the pending run instead of queueing another', function () {
    $world = mergeWorld();
    Queue::fake();
    $url = route('threads.pull-requests.merge', ['thread' => $world['thread'], 'row' => $world['row']->id]);

    $first = $this->actingAs($world['user'])->postJson($url, ['head_sha' => 'abc123def'])->json('id');
    $second = $this->actingAs($world['user'])->postJson($url, ['head_sha' => 'abc123def'])->json('id');

    expect($second)->toBe($first);
    Queue::assertPushed(MergePullRequestJob::class, 1);
});

it('refuses a merge without the seen head, a method the repository never had, or a row outside the thread', function () {
    $world = mergeWorld();
    $other = ThreadRepository::factory()->for(Thread::factory()->create())->withPullRequest(3)->create();
    Queue::fake();

    $this->actingAs($world['user'])->postJson(route('threads.pull-requests.merge', ['thread' => $world['thread'], 'row' => $world['row']->id]), [])->assertUnprocessable();
    $this->actingAs($world['user'])->postJson(route('threads.pull-requests.merge', ['thread' => $world['thread'], 'row' => $world['row']->id]), ['head_sha' => 'abc123def', 'method' => 'fast-forward'])->assertUnprocessable();
    $this->actingAs($world['user'])->postJson(route('threads.pull-requests.merge', ['thread' => $world['thread'], 'row' => $other->id]), ['head_sha' => 'abc123def'])->assertNotFound();
    Queue::assertNothingPushed();
});

it('queues merge all only with heads of this thread\'s open pull requests', function () {
    $world = mergeWorld();
    Queue::fake();
    $url = route('threads.pull-requests.merge-all', $world['thread']);

    $this->actingAs($world['user'])->postJson($url, ['heads' => ['999' => 'abc123def']])->assertUnprocessable();
    $this->actingAs($world['user'])->postJson($url, ['heads' => [(string) $world['row']->id => 'abc123def']])->assertStatus(202);
    Queue::assertPushed(MergeAllPullRequestsJob::class, fn (MergeAllPullRequestsJob $job): bool => $job->seenHeadShas === [$world['row']->id => 'abc123def']);
    Http::assertNothingSent();
});

it('queues merge all for a subset of the open pull requests', function () {
    $world = mergeWorld();
    $second = ThreadRepository::factory()->for($world['thread'])->changes()->withPullRequest(8)->create(['repo' => 'acme/web', 'pull_request_head_sha' => 'bbb222', 'merge_position' => 2]);
    Queue::fake();

    $this->actingAs($world['user'])->postJson(route('threads.pull-requests.merge-all', $world['thread']), ['heads' => [(string) $world['row']->id => 'abc123def']])->assertStatus(202);
    Queue::assertPushed(MergeAllPullRequestsJob::class, fn (MergeAllPullRequestsJob $job): bool => $job->seenHeadShas === [$world['row']->id => 'abc123def']);
    $this->actingAs($world['user'])->postJson(route('threads.pull-requests.merge-all', $world['thread']), ['heads' => [(string) $world['row']->id => 'abc123def', (string) $second->id + 1000 => 'bbb222']])->assertUnprocessable();
});

it('merges exactly the pull requests it is given, in the stored order', function () {
    $world = mergeWorld();
    $second = ThreadRepository::factory()->for($world['thread'])->changes()->withPullRequest(8)->create(['repo' => 'acme/web', 'pull_request_head_sha' => 'bbb222', 'merge_position' => 2]);
    $third = ThreadRepository::factory()->for($world['thread'])->changes()->withPullRequest(9)->create(['repo' => 'acme/docs', 'pull_request_head_sha' => 'ccc333', 'merge_position' => 3]);
    RemoteRead::put('merge-settings:acme/web', ['squash' => true, 'merge' => true, 'rebase' => true, 'deletesBranchOnMerge' => false]);
    Http::fake(['api.github.com/graphql' => Http::sequence()->push(githubPullRequest())->push(githubPullRequest(['headRefOid' => 'bbb222'])), 'api.github.com/repos/*' => Http::response(['merged' => true])]);

    $run = ActionRuns::start($world['thread'], MergeAllPullRequestsJob::KIND, $world['user']);
    (new MergeAllPullRequestsJob($run->id, $world['thread']->id, $world['user']->id, [$second->id => 'bbb222', $world['row']->id => 'abc123def'], null))->handle();

    expect(array_column($run->refresh()->result['merged'], 'number'))->toBe([7, 8])
        ->and($third->refresh()->pull_request_state)->toBe('open');
});

it('says why GitHub did not answer instead of saying the pull request is missing', function (array $answer, string $reason) {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(...$answer)]);

    $result = runMerge($world)->result;

    expect($result['outcome'])->toBe('refused')->and($result['reason'])->toBe($reason);
})->with([
    'saml' => [[['message' => 'Resource protected by organization SAML enforcement.'], 403], 'Resource protected by organization SAML enforcement.'],
    'rate limit' => [[['errors' => [['type' => 'RATE_LIMITED', 'message' => 'API rate limit exceeded']]], 200], 'API rate limit exceeded'],
    'not found' => [[['data' => ['repository' => null], 'errors' => [['type' => 'NOT_FOUND', 'message' => 'Could not resolve']]], 200], 'GitHub cannot find this pull request.'],
]);

it('does not treat failures as optional when the pull request targets another branch', function (string $base, bool $startsFix) {
    config()->set('yak.channels.github.installation_id', 99);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'default_branch' => 'main']);
    $github = $this->mock(AppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(['base' => ['ref' => $base]]);
    $github->shouldReceive('requiredStatusChecks')->andReturn(['present' => true, 'names' => ['tests']]);
    $world = mergeWorld(['role' => 'changes', 'ci_checks' => [['name' => 'tests', 'state' => 'passing'], ['name' => 'coverage', 'state' => 'failing']]]);
    $world['row']->update(['sandbox_path' => '/workspace/api']);
    Queue::fake([RetryRepositoryCiJob::class]);

    app(RepositoryCiRetry::class)->handleResult($world['row'], false, 'boom', 'abc');

    $startsFix ? Queue::assertPushed(RetryRepositoryCiJob::class) : Queue::assertNotPushed(RetryRepositoryCiJob::class);
})->with([
    'default base' => ['main', false],
    'release base' => ['release/1', true],
]);

it('asks Yak to fix merge conflicts, not the checks', function () {
    $world = mergeWorld(['pull_request_mergeable_state' => 'dirty', 'ci_status' => 'passing', 'role' => 'changes']);
    Queue::fake();

    $this->actingAs($world['user'])->postJson(route('threads.pull-requests.fix', ['thread' => $world['thread'], 'repository' => $world['row']->id]))->assertStatus(202);

    Queue::assertPushed(FixMergeConflictsJob::class, 1);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
});

it('does not start a CI fix when only checks the base branch does not require fail', function (array $required, bool $startsFix) {
    config()->set('yak.channels.github.installation_id', 99);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $github = $this->mock(AppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(['base' => ['ref' => 'main']]);
    $github->shouldReceive('requiredStatusChecks')->andReturn($required);
    $world = mergeWorld(['role' => 'changes', 'ci_checks' => [['name' => 'tests', 'state' => 'passing'], ['name' => 'coverage', 'state' => 'failing']]]);
    $world['row']->update(['sandbox_path' => '/workspace/api']);
    Queue::fake([RetryRepositoryCiJob::class]);

    app(RepositoryCiRetry::class)->handleResult($world['row'], false, 'boom', 'abc');

    $startsFix ? Queue::assertPushed(RetryRepositoryCiJob::class) : Queue::assertNotPushed(RetryRepositoryCiJob::class);
    expect($world['row']->refresh()->ci_status)->toBe($startsFix ? 'failing' : 'passing');
})->with([
    'optional check fails' => [['present' => true, 'names' => ['tests']], false],
    'required check fails' => [['present' => true, 'names' => ['tests', 'coverage']], true],
    'required checks unknown' => [['present' => true, 'names' => []], true],
    'a required check reported as a commit status' => [['present' => true, 'names' => ['tests', 'ci/legacy-status']], true],
    'no required checks' => [['present' => false, 'names' => []], true],
]);

it('shows the menu props from stored facts without calling GitHub', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    RemoteRead::put(RepositoryRemoteReads::key($repository, 'required-checks'), ['present' => true, 'names' => ['tests', 'lint']]);
    $world = mergeWorld(['ci_checks' => [['name' => 'tests', 'state' => 'passing'], ['name' => 'lint', 'state' => 'passing'], ['name' => 'coverage', 'state' => 'failing']], 'pull_request_mergeable_state' => 'unstable', 'ci_status' => 'failing', 'base_has_required_checks' => true, 'pull_request_author_login' => 'amorgan']);
    $world['user']->forceFill(['last_merge_method' => 'rebase'])->save();
    Queue::fake();

    $response = $this->actingAs($world['user'])->getJson(route('threads.pull-requests.show', $world['thread']))->assertOk();

    $response->assertJsonPath('hasGitHubToken', true)
        ->assertJsonPath('pullRequests.0.requiredChecks', ['passed' => 2, 'total' => 2])
        ->assertJsonPath('pullRequests.0.optionalFailures', ['coverage'])
        ->assertJsonPath('pullRequests.0.merge.isMergeable', true)
        ->assertJsonPath('pullRequests.0.merge.defaultMethod', 'squash')
        ->assertJsonPath('pullRequests.0.merge.position', 1)
        ->assertJsonPath('pullRequests.0.merge.methods.2.isAllowed', false)
        ->assertJsonPath('pullRequests.0.approval.canMarkReviewed', true)
        ->assertJsonPath('state', 'ready');
    expect($response->json('connectGitHubUrl'))->toContain('return=%2Fthreads%2F');
    Http::assertNothingSent();
});

it('leaves the required count out when the row has no per-check details', function (?array $checks) {
    $repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    RemoteRead::put(RepositoryRemoteReads::key($repository, 'required-checks'), ['present' => true, 'names' => ['tests', 'lint']]);
    $world = mergeWorld(['ci_checks' => $checks, 'ci_status' => 'passing', 'pull_request_mergeable_state' => 'clean', 'base_has_required_checks' => true]);
    Queue::fake();

    $this->actingAs($world['user'])->getJson(route('threads.pull-requests.show', $world['thread']))
        ->assertOk()
        ->assertJsonPath('pullRequests.0.requiredChecks', null)
        ->assertJsonPath('pullRequests.0.ci.status', 'passing');
})->with(['no list' => [null], 'an empty list' => [[]]]);

it('opens the pull request when only optional checks fail on a row without one', function () {
    config()->set('yak.channels.github.installation_id', 99);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $github = $this->mock(AppService::class);
    $github->shouldReceive('requiredStatusChecks')->andReturn(['present' => true, 'names' => ['tests']]);
    $world = mergeWorld(['role' => 'changes', 'pull_request_number' => null, 'pull_request_url' => null, 'ci_checks' => [['name' => 'tests', 'state' => 'passing'], ['name' => 'coverage', 'state' => 'failing']]]);
    Queue::fake([RetryRepositoryCiJob::class, OpenRepositoryPullRequestJob::class]);

    app(RepositoryCiRetry::class)->handleResult($world['row'], false, 'boom', 'abc');

    Queue::assertPushed(OpenRepositoryPullRequestJob::class);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
    expect($world['row']->refresh()->ci_status)->toBe('passing');
});

it('does not merge an unstable pull request that has a failing required check', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['mergeStateStatus' => 'UNSTABLE'], 'WRITE', [failedCheck('tests', true)]))]);

    expect(runMerge($world)->result['outcome'])->toBe('blocked');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('reads the merge state again while GitHub answers UNKNOWN and merges once it resolves', function () {
    Sleep::fake();
    $world = mergeWorld();
    Http::fake([
        'api.github.com/graphql' => Http::sequence()->push(githubPullRequest(['mergeStateStatus' => 'UNKNOWN']))->push(githubPullRequest()),
        'api.github.com/repos/acme/api/pulls/7/merge' => Http::response(['merged' => true]),
    ]);

    expect(runMerge($world)->result['outcome'])->toBe('merged');
    Sleep::assertSleptTimes(1);
});

it('blocks without a bypass when the merge state stays UNKNOWN', function () {
    Sleep::fake();
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['mergeStateStatus' => 'UNKNOWN', 'viewerCanMergeAsAdmin' => true], 'ADMIN'))]);

    $result = runMerge($world, bypass: true)->result;

    expect($result['outcome'])->toBe('blocked')
        ->and($result['canBypass'])->toBeFalse()
        ->and($result['blockers'][0]['label'])->toBe('GitHub is still working out the merge state');
    Sleep::assertSleptTimes(2);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('answers needs_token for merge all when the person has no GitHub token', function () {
    $world = mergeWorld([], ['github_access_token' => null]);
    $run = ActionRuns::start($world['thread'], MergeAllPullRequestsJob::KIND, $world['user']);

    (new MergeAllPullRequestsJob($run->id, $world['thread']->id, $world['user']->id, [$world['row']->id => 'abc123def'], null))->handle();

    expect($run->refresh()->result['outcome'])->toBe('needs_token');
    Http::assertNothingSent();
});

it('says who started a run and whether the viewer is that person', function () {
    $world = mergeWorld();
    ActionRuns::start($world['thread'], MergePullRequestJob::kindFor($world['row']->id), $world['user'])->succeed(['outcome' => 'merged']);
    Queue::fake();

    $this->actingAs($world['user'])->getJson(route('threads.pull-requests.show', $world['thread']))
        ->assertJsonPath('pullRequests.0.actionRuns.merge.startedBy', ['name' => $world['user']->name, 'isYou' => true]);

    $other = User::factory()->create();
    $world['thread']->forceFill(['visibility' => 'team'])->save();
    $this->actingAs($other)->getJson(route('threads.pull-requests.show', $world['thread']))
        ->assertJsonPath('pullRequests.0.actionRuns.merge.startedBy', ['name' => $world['user']->name, 'isYou' => false]);
});

it('blocks while required checks are running, even when GitHub says the pull request is unstable', function () {
    $world = mergeWorld();
    $running = ['__typename' => 'CheckRun', 'name' => 'tests', 'status' => 'IN_PROGRESS', 'conclusion' => null, 'detailsUrl' => null, 'isRequired' => true];
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['mergeStateStatus' => 'UNSTABLE'], 'WRITE', [$running]))]);

    $result = runMerge($world)->result;

    expect($result['outcome'])->toBe('blocked')
        ->and($result['blockers'][0]['label'])->toBe('Required checks are running');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('refuses a pull request that is already merged or closed', function (string $state) {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['state' => $state]))]);

    $result = runMerge($world)->result;

    expect($result['outcome'])->toBe('refused')
        ->and($result['reason'])->toBe('This pull request is already ' . strtolower($state) . '.');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
})->with(['MERGED', 'CLOSED']);

it('blocks a red pull request on a base without required checks, and merges it anyway only on force', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['mergeStateStatus' => 'UNSTABLE'], 'WRITE', [failedCheck('lint', false)])), 'api.github.com/repos/*' => Http::response(['merged' => true])]);

    $blocked = runMerge($world)->result;

    expect($blocked)->toMatchArray(['outcome' => 'blocked', 'canMergeAnyway' => true, 'canBypass' => false])
        ->and($blocked['blockers'][0])->toMatchArray(['kind' => 'failing_check', 'fix' => 'ask_yak']);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');

    $run = ActionRuns::start($world['thread'], MergePullRequestJob::kindFor($world['row']->id), $world['user']);
    (new MergePullRequestJob($run->id, $world['user']->id, $world['row']->id, 'abc123def', null, false, true))->handle();

    expect($run->refresh()->result['outcome'])->toBe('merged');
});

it('stops at a missing approval or requested changes even when GitHub would let an admin merge at once', function (string $decision, array $checks, bool $force) {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['mergeStateStatus' => 'CLEAN', 'reviewDecision' => $decision, 'viewerCanMergeAsAdmin' => true, 'latestOpinionatedReviews' => ['nodes' => $decision === 'CHANGES_REQUESTED' ? [['state' => 'CHANGES_REQUESTED', 'author' => ['login' => 'ana']]] : []]], 'ADMIN', $checks))]);

    $result = app(PullRequestMerger::class)->attempt($world['user'], $world['row'], 'abc123def', null, false, $force);

    expect($result)->toMatchArray(['outcome' => 'blocked', 'canMergeAnyway' => false])
        ->and(array_column($result['blockers'], 'kind'))->toContain('missing_approval');
    Http::assertNotSent(fn ($request): bool => $request->method() === 'PUT');
})->with(['REVIEW_REQUIRED', 'CHANGES_REQUESTED'])->with([
    'a merge' => [[], false],
    'a forced merge past a failing check' => [fn (): array => [failedCheck('lint', false)], true],
]);

it('merges past requested changes that no rule requires for a person who cannot skip the rules', function () {
    $world = mergeWorld();
    Http::fake([
        'api.github.com/graphql' => Http::response(githubPullRequest(['mergeStateStatus' => 'CLEAN', 'reviewDecision' => 'CHANGES_REQUESTED', 'viewerCanMergeAsAdmin' => false, 'latestOpinionatedReviews' => ['nodes' => [['state' => 'CHANGES_REQUESTED', 'author' => ['login' => 'ana']]]]])),
        'api.github.com/repos/*' => Http::response(['merged' => true]),
    ]);

    expect(runMerge($world)->result['outcome'])->toBe('merged');
});

it('does not let force skip what GitHub enforces', function () {
    $world = mergeWorld();
    Http::fake(['api.github.com/graphql' => Http::response(githubPullRequest(['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED'], 'WRITE', [failedCheck('lint', false)]))]);

    $run = ActionRuns::start($world['thread'], MergePullRequestJob::kindFor($world['row']->id), $world['user']);
    (new MergePullRequestJob($run->id, $world['user']->id, $world['row']->id, 'abc123def', null, false, true))->handle();

    expect($run->refresh()->result)->toMatchArray(['outcome' => 'blocked', 'canMergeAnyway' => false]);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});
