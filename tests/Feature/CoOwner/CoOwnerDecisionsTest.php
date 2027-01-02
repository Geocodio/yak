<?php

use App\Channels\GitHub\GitHubIssue;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Jobs\CheckCiStartedJob;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerDecisionException;
use App\Services\CoOwner\CoOwnerDecisions;
use App\Services\CoOwner\CoOwnerResolver;
use App\Services\FollowUpTaskFactory;
use App\Services\Threads\Repos\JoinedRepositoryGate;
use App\Support\ChannelCard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

/**
 * Every GitHub call of a decision. An override replaces the stub with the same pattern.
 *
 * @param  array<string, mixed>  $overrides
 */
function decisionGitHub(array $overrides = [], string $role = 'write'): void
{
    Http::fake($overrides + gitHubTokenFake() + [
        'api.github.com/user/4242' => Http::response(['login' => 'amorgan']),
        'api.github.com/repos/o/r/collaborators/*/permission' => Http::response(['role_name' => $role]),
        'api.github.com/repos/o/r/compare/*' => Http::response(['files' => [['filename' => 'app/Auth.php', 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'patch' => '@@']], 'commits' => []]),
        'api.github.com/repos/o/r/pulls?*' => Http::response([]),
        'api.github.com/repos/o/r/pulls' => Http::response(['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7']),
        'api.github.com/repos/o/r/pulls/7' => Http::response(['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7']),
        'api.github.com/repos/o/r/issues/*/labels' => Http::response([]),
        'api.github.com/repos/o/r/pulls/*/requested_reviewers' => Http::response([]),
        'api.github.com/repos/o/r/assignees/amorgan' => Http::response([], 204),
        'api.github.com/repos/o/r/issues/*/assignees' => Http::response([], 201),
        'api.github.com/app' => Http::response(['slug' => 'yak']),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewDecision' => null, 'baseRef' => null]]]]),
        'api.github.com/repos/o/r/git/refs/*' => Http::response([], 204),
    ]);
}

function decisions(): CoOwnerDecisions
{
    return app(CoOwnerDecisions::class);
}

function decisionRefusal(Closure $decide): CoOwnerDecisionException
{
    try {
        $decide();
    } catch (CoOwnerDecisionException $exception) {
        return $exception;
    }

    test()->fail('The decision was not refused.');
}

function assertNoPullRequestOpened(): void
{
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls'));
}

function assertNoBranchDeleted(): void
{
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE');
}

function assertResolvedAnnounced(): void
{
    Bus::assertDispatched(SendCoOwnerMessagesJob::class, fn (SendCoOwnerMessagesJob $job): bool => $job->event === 'resolved');
}

beforeEach(function () {
    configureFakeGitHubApp();
    config()->set('yak.pr_title_writer.enabled', false);
    Bus::fake([CheckCiStartedJob::class, SendCoOwnerMessagesJob::class, SendNotificationJob::class, RunFollowUpJob::class, OpenRepositoryPullRequestJob::class]);
    $this->repository = Repository::factory()->create(['slug' => 'o-r', 'github_full_name' => 'o/r', 'default_branch' => 'main']);
    $this->requester = User::factory()->create(['name' => 'Rita Requester']);
    $this->approver = User::factory()->withGitHub()->create(['name' => 'Alex Morgan']);
    $this->task = YakTask::factory()->awaitingCoOwner()->create([
        'repo' => 'o-r',
        'branch_name' => 'yak/x',
        'source' => 'slack',
        'started_by_user_id' => $this->requester->id,
    ]);
    $this->request = CoOwnerRequest::factory()->create(['task_id' => $this->task->id, 'repository_id' => $this->repository->id]);
});

it('opens the pull request on approval, names the approver, labels it, asks for their review and tells everyone', function () {
    $this->approver->update(['name' => 'Ann *Bold*']);
    $thread = Thread::factory()->create();
    $this->task->update(['thread_id' => $thread->id]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'o-r-docs', 'role' => RepositoryRole::Changes, 'branch' => 'yak/row']);
    decisionGitHub();

    $task = decisions()->approve($this->request, $this->approver);

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->pr_url)->toBe('https://github.com/o/r/pull/7')
        ->and($task->responsible_user_id)->toBe($this->approver->id)
        ->and($task->responsible_name)->toBe('Ann *Bold*')
        ->and($this->request->fresh()->decided_at)->toEqual(now()->toImmutable())
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Approved)
        ->and($this->request->fresh()->decided_by_user_id)->toBe($this->approver->id)
        ->and($this->request->fresh()->decided_by_login)->toBe('amorgan');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls')
        && str_contains($request['body'], "### Where the risk is\n\nAnn \\*Bold\\* approved the touched concerns before this PR opened.")
        && ! str_contains($request['body'], 'Ann *Bold*')
        && ! str_contains($request['body'], 'CI passed before a co-owner approved')
        && ! str_contains($request['body'], '**Co-owner:**'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/7/labels') && $request['labels'] === ['yak', 'yak-co-owned']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls/7/requested_reviewers') && $request['reviewers'] === ['amorgan']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/7/assignees') && $request['assignees'] === ['amorgan']);
    Bus::assertDispatched(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->message === 'Approved by Ann *Bold*. PR created: https://github.com/o/r/pull/7');
    assertResolvedAnnounced();
    Bus::assertNotDispatched(OpenRepositoryPullRequestJob::class);
});

it('labels an approved change as large only above the line limit of the repository', function (int $linesOverLimit, bool $isLarge) {
    $limit = $this->repository->settings()->largeChangeLines();
    $this->request->update(['additions' => $limit - 100 + $linesOverLimit, 'deletions' => 100]);
    Bus::fake([CreatePullRequestJob::class, SendCoOwnerMessagesJob::class, SendNotificationJob::class]);
    decisionGitHub();

    decisions()->approve($this->request, $this->approver);

    Bus::assertDispatchedSync(CreatePullRequestJob::class, fn (CreatePullRequestJob $job): bool => $job->isLargeChange === $isLarge && $job->approvedRequest?->is($this->request));
})->with(['at the limit' => [0, false], 'one line over' => [1, true]]);

it('labels the pull request the branch already has and survives a refused review request', function () {
    decisionGitHub([
        'api.github.com/repos/o/r/pulls?*' => Http::response([['number' => 5, 'html_url' => 'https://github.com/o/r/pull/5']]),
        'api.github.com/repos/o/r/pulls/5' => Http::response(['number' => 5, 'html_url' => 'https://github.com/o/r/pull/5']),
        'api.github.com/repos/o/r/pulls/*/requested_reviewers' => Http::response(['message' => 'nope'], 422),
    ]);

    $task = decisions()->approve($this->request, $this->approver);

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->pr_number)->toBe(5)
        ->and($task->pr_opened_at)->not->toBeNull();
    assertNoPullRequestOpened();
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/5/labels') && $request['labels'] === ['yak-co-owned']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls/5/requested_reviewers'));
});

it('keeps the approval when a step after the pull request opens fails', function () {
    decisionGitHub(['api.github.com/repos/o/r/issues/*/labels' => fn () => throw new ConnectionException('boom')]);

    $task = decisions()->approve($this->request, $this->approver);

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->pr_url)->toBe('https://github.com/o/r/pull/7')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Approved);
});

it('refuses a decision from someone who may not write to the repository and leaves the hold', function (string $decision, string $case, string $reason, string $message) {
    decisionGitHub($case === 'outage' ? ['api.github.com/user/4242' => Http::response([], 500)] : [], $case === 'reader' ? 'read' : 'write');
    $user = $case === 'unlinked' ? User::factory()->create() : $this->approver;

    $refusal = decisionRefusal(fn () => $decision === 'requestChanges'
        ? decisions()->requestChanges($this->request, $user, 'Change it')
        : decisions()->{$decision}($this->request, $user));

    expect($refusal->reason)->toBe($reason)
        ->and($refusal->getMessage())->toBe($message)
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
    assertNoPullRequestOpened();
    assertNoBranchDeleted();
})->with(['approve', 'reject', 'requestChanges'])->with([
    'read only' => ['reader', 'no_write_access', 'You need write access to o/r on GitHub to decide this request.'],
    'GitHub not connected' => ['unlinked', 'not_linked', 'Connect your GitHub account to decide this request.'],
    'GitHub down' => ['outage', 'access_check_failed', 'Yak could not check your access on GitHub. Try again in a minute.'],
]);

it('puts the request back when GitHub refuses the pull request', function (?string $staleUrl) {
    $this->task->update(['pr_url' => $staleUrl, 'responsible_user_id' => $this->requester->id, 'responsible_name' => 'Rita Requester']);
    decisionGitHub(['api.github.com/repos/o/r/pulls' => Http::response(['message' => 'Resource not accessible'], 403)]);

    $refusal = decisionRefusal(fn () => decisions()->approve($this->request, $this->approver));

    expect($refusal->reason)->toBe('github_failed')
        ->and($refusal->status)->toBe(403)
        ->and($refusal->getMessage())->toBe('Resource not accessible')
        ->and($this->request->fresh()->only('status', 'decided_by_user_id', 'decided_by_login', 'decided_at'))->toBe(['status' => CoOwnerRequestStatus::Pending, 'decided_by_user_id' => null, 'decided_by_login' => null, 'decided_at' => null])
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner)
        ->and($this->task->fresh()->responsible_user_id)->toBe($this->requester->id)
        ->and($this->task->fresh()->responsible_name)->toBe('Rita Requester');
    Bus::assertNotDispatched(SendCoOwnerMessagesJob::class);
})->with(['no earlier pull request' => null, 'an old pull request address on the task' => 'https://github.com/o/r/pull/1']);

it('leaves a request alone that another approver took over while the pull request failed', function () {
    $other = User::factory()->withGitHub(5, 'other')->create();
    decisionGitHub(['api.github.com/repos/o/r/pulls' => function () use ($other) {
        CoOwnerRequest::whereKey($this->request->id)->update(['decided_by_user_id' => $other->id]);

        return Http::response(['message' => 'nope'], 403);
    }]);

    expect(decisionRefusal(fn () => decisions()->approve($this->request, $this->approver))->reason)->toBe('github_failed')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Approved)
        ->and($this->request->fresh()->decided_by_user_id)->toBe($other->id)
        ->and($this->task->fresh()->responsible_user_id)->toBe($this->approver->id);
});

it('keeps the approval through a GitHub outage when asked to, and the same person can finish it', function (Closure $outage) {
    $isDown = true;
    decisionGitHub(['api.github.com/repos/o/r/pulls' => function () use (&$isDown, $outage) {
        return $isDown ? $outage() : Http::response(['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7']);
    }]);

    $refusal = decisionRefusal(fn () => decisions()->approve($this->request, $this->approver, keepsApprovalOnOutage: true));

    expect($refusal->reason)->toBe('github_unreachable')
        ->and($refusal->getMessage())->toBe('GitHub did not answer, so the pull request is not open yet. Your approval is kept. Retry to open it.')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Approved)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);

    $isDown = false;
    $other = User::factory()->withGitHub(4242, 'amorgan')->make(['id' => $this->approver->id + 100]);

    expect(decisionRefusal(fn () => decisions()->approve($this->request->fresh(), $other, keepsApprovalOnOutage: true))->reason)->toBe('already_resolved')
        ->and(decisions()->approve($this->request->fresh(), $this->approver, keepsApprovalOnOutage: true)->pr_url)->toBe('https://github.com/o/r/pull/7');
})->with([
    'a 500 answer' => [fn () => Http::response([], 500)],
    'no answer' => [fn () => throw new ConnectionException('timed out')],
]);

it('does not keep the approval when GitHub refuses rather than fails to answer', function () {
    decisionGitHub(['api.github.com/repos/o/r/pulls' => Http::response(['message' => 'Validation Failed'], 422)]);

    expect(decisionRefusal(fn () => decisions()->approve($this->request, $this->approver, keepsApprovalOnOutage: true))->reason)->toBe('github_failed')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
});

it('applies only the first of two decisions', function () {
    Bus::fake([CreatePullRequestJob::class, SendCoOwnerMessagesJob::class, SendNotificationJob::class]);
    decisionGitHub();
    decisions()->approve($this->request, $this->approver);

    $refusal = decisionRefusal(fn () => decisions()->reject(CoOwnerRequest::find($this->request->id), $this->approver));

    expect($refusal->reason)->toBe('already_resolved')
        ->and($refusal->getMessage())->toBe('Someone already decided this request.')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Approved)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Success);
    assertNoBranchDeleted();
});

it('sends requested changes back as a follow-up and asks the same person next time', function () {
    decisionGitHub();

    $followUp = decisions()->requestChanges($this->request, $this->approver, 'Also cover the null case');

    expect($followUp->only('parent_task_id', 'source', 'author_name', 'description'))->toBe(['parent_task_id' => $this->task->id, 'source' => 'slack', 'author_name' => 'Alex Morgan', 'description' => 'Also cover the null case'])
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::ChangesRequested)
        ->and($this->request->fresh()->feedback)->toBe('Also cover the null case')
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($this->task->fresh()->pr_url)->toBeNull()
        ->and(app(CoOwnerResolver::class)->resolve($this->repository, $followUp)['users'][0]->id)->toBe($this->approver->id);
    Bus::assertDispatched(RunFollowUpJob::class);
    assertResolvedAnnounced();
    assertNoPullRequestOpened();
});

it('keeps the GitHub issue on the follow-up so the issue hears about its pull request', function () {
    $this->task->update(['source' => 'github', 'external_id' => 'o/r#12', 'external_url' => 'https://github.com/o/r/issues/12', 'channel_card' => ChannelCard::gitHubIssue(12, 'CSV export stops', 'https://github.com/o/r/issues/12')]);
    decisionGitHub();

    $followUp = decisions()->requestChanges($this->request, $this->approver, 'Also cover the null case');

    expect(GitHubIssue::answeredOn($followUp)?->number)->toBe(12);
});

it('cancels the task and deletes its branch on reject and on withdraw', function (string $decision, CoOwnerRequestStatus $status, int $deleteAnswer) {
    decisionGitHub(['api.github.com/repos/o/r/git/refs/*' => Http::response([], $deleteAnswer)]);

    decisions()->{$decision}($this->request, $decision === 'reject' ? $this->approver : $this->requester);

    expect($this->request->fresh()->status)->toBe($status)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($this->task->fresh()->completed_at)->not->toBeNull();
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/repos/o/r/git/refs/heads/yak/x'));
    assertResolvedAnnounced();
})->with([
    'reject' => ['reject', CoOwnerRequestStatus::Rejected, 204],
    'withdraw' => ['withdraw', CoOwnerRequestStatus::Withdrawn, 204],
    'reject while GitHub refuses the deletion' => ['reject', CoOwnerRequestStatus::Rejected, 403],
]);

it('keeps a branch that existed before the thread', function () {
    $thread = Thread::factory()->create(['builds_on_existing_branch' => true, 'branch' => 'yak/x']);
    $this->task->update(['thread_id' => $thread->id]);
    decisionGitHub();

    decisions()->reject($this->request, $this->approver);

    expect($this->task->fresh()->status)->toBe(TaskStatus::Cancelled);
    assertNoBranchDeleted();
});

it('lets only the requester withdraw', function () {
    decisionGitHub();

    $refusal = decisionRefusal(fn () => decisions()->withdraw($this->request, $this->approver));

    expect($refusal->reason)->toBe('not_requester')
        ->and($refusal->getMessage())->toBe('Only the person who asked for this change can withdraw it.')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
    assertNoBranchDeleted();
});

it('lets the new owner withdraw once the requester handed the thread on, and the requester no longer', function (bool $isFromSlack) {
    $requester = User::factory()->create(['slack_user_id' => 'U1']);
    $owner = User::factory()->create();
    $this->task->update($isFromSlack ? ['started_by_user_id' => null, 'slack_user_id' => 'U1'] : ['started_by_user_id' => $requester->id]);
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id, 'former_owner_ids' => [$requester->id], 'branch' => 'yak/x']);
    $this->task->update(['thread_id' => $thread->id]);
    decisionGitHub();

    expect(decisionRefusal(fn () => decisions()->withdraw($this->request, $requester))->reason)->toBe('not_requester')
        ->and(decisionRefusal(fn () => decisions()->withdrawFromSlack($this->request, 'U1'))->reason)->toBe('not_requester')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);

    decisions()->withdraw($this->request, $owner);

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Withdrawn);
})->with(['started in Yak' => [false], 'asked in Slack' => [true]]);

it('lets a requester without a Yak account withdraw from the Slack identity that asked', function () {
    $this->task->update(['started_by_user_id' => null, 'slack_user_id' => 'U1']);
    decisionGitHub();

    expect(decisionRefusal(fn () => decisions()->withdrawFromSlack($this->request, 'U9'))->reason)->toBe('not_requester')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);

    decisions()->withdrawFromSlack($this->request, 'U1');

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Withdrawn)
        ->and($this->request->fresh()->decided_by_user_id)->toBeNull()
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Cancelled);
});

it('refuses a Slack withdraw when the task has no matching Slack requester', function (bool $isStartedByUser, ?string $slackUserId) {
    $this->task->update(['started_by_user_id' => $isStartedByUser ? $this->requester->id : null, 'slack_user_id' => $slackUserId]);

    expect(decisionRefusal(fn () => decisions()->withdrawFromSlack($this->request, 'U1'))->reason)->toBe('not_requester')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
})->with(['a Yak user started it' => [true, 'U1'], 'nobody on Slack asked' => [false, null]]);

it('withdraws the held request when the conversation is stopped, and refuses when there is none', function () {
    decisionGitHub();

    decisions()->withdrawForStop($this->task);

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Withdrawn)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and(decisionRefusal(fn () => decisions()->withdrawForStop($this->task->fresh()))->reason)->toBe('already_resolved');
});

it('expires the request and the task but keeps the branch', function () {
    decisions()->expire($this->request);

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Expired)
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Expired)
        ->and($this->task->fresh()->completed_at)->not->toBeNull();
    Http::assertNothingSent();
    assertResolvedAnnounced();
});

it('closes the open request when a reply starts a follow-up', function () {
    $followUp = app(FollowUpTaskFactory::class)->create($this->task, 'Please also add a test', 'slack');

    expect($followUp)->not->toBeNull()
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Superseded)
        ->and($this->request->fresh()->decided_at)->toEqual(now()->toImmutable())
        ->and($this->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($this->task->fresh()->completed_at)->not->toBeNull();
    assertResolvedAnnounced();
});

it('closes the open request and waits on CI again when new commits land', function () {
    decisionGitHub();

    decisions()->reopenForCi($this->task);

    expect($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Superseded)
        ->and($this->task->status)->toBe(TaskStatus::AwaitingCi)
        ->and($this->task->fresh()->completed_at)->toBeNull();
    assertResolvedAnnounced();
});

it('does not close a hold whose approval is in flight or a task that is no longer held', function (CoOwnerRequestStatus $requestStatus, TaskStatus $taskStatus) {
    decisionGitHub();
    $this->request->update(['status' => $requestStatus]);
    $this->task->update(['status' => $taskStatus]);

    decisions()->supersede($this->task);

    expect($this->task->fresh()->status)->toBe($taskStatus)
        ->and($this->request->fresh()->status)->toBe($requestStatus);
    Bus::assertNotDispatched(SendCoOwnerMessagesJob::class);
})->with([
    'approval in flight' => [CoOwnerRequestStatus::Approved, TaskStatus::AwaitingCoOwner],
    'task already waiting on CI' => [CoOwnerRequestStatus::Pending, TaskStatus::AwaitingCi],
]);

it('publishes the judged repository of a thread only while its branch is unchanged', function (bool $isUnchanged) {
    $row = ThreadRepository::factory()->create(['repo' => 'o-r', 'role' => RepositoryRole::Changes, 'branch' => 'yak/row']);
    $this->request->update(['thread_repository_id' => $row->id]);
    $this->mock(JoinedRepositoryGate::class)->shouldReceive('isStillJudged')->andReturn($isUnchanged);
    decisionGitHub();

    decisions()->approve($this->request, $this->approver);

    $opensRow = fn (OpenRepositoryPullRequestJob $job): bool => $job->threadRepositoryId === $row->id && $job->isApprovedByCoOwner === $isUnchanged;
    $isUnchanged ? Bus::assertDispatchedSync(OpenRepositoryPullRequestJob::class, $opensRow) : Bus::assertDispatched(OpenRepositoryPullRequestJob::class, $opensRow);
    assertNoPullRequestOpened();
})->with(['unchanged' => true, 'new commits since it was judged' => false]);

it('publishes every joined repository of a task whose own repository is another one', function () {
    $thread = Thread::factory()->create();
    $this->task->update(['repo' => 'primary', 'thread_id' => $thread->id]);
    $row = fn (string $repo, RepositoryRole $role, ?string $url = null): ThreadRepository => ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $repo, 'role' => $role, 'branch' => 'yak/row', 'pull_request_url' => $url]);
    $row('primary', RepositoryRole::Primary);
    $unchanged = $row('o-r', RepositoryRole::Changes);
    $moved = $row('o-r-docs', RepositoryRole::Changes);
    $row('o-r-done', RepositoryRole::Changes, 'https://github.com/o/r/pull/3');
    $this->partialMock(JoinedRepositoryGate::class)->shouldReceive('isStillJudged')->andReturnUsing(fn (CoOwnerRequest $request, ThreadRepository $judged): bool => $judged->is($unchanged));
    decisionGitHub();

    decisions()->approve($this->request, $this->approver);

    Bus::assertDispatchedSync(OpenRepositoryPullRequestJob::class, fn (OpenRepositoryPullRequestJob $job): bool => $job->threadRepositoryId === $unchanged->id && $job->isApprovedByCoOwner);
    Bus::assertDispatched(OpenRepositoryPullRequestJob::class, fn (OpenRepositoryPullRequestJob $job): bool => $job->threadRepositoryId === $moved->id && ! $job->isApprovedByCoOwner);
    Bus::assertDispatchedTimes(OpenRepositoryPullRequestJob::class, 2);
    Bus::assertDispatchedSyncTimes(OpenRepositoryPullRequestJob::class, 1);
    assertNoPullRequestOpened();
});

it('puts the request back and says what went wrong when GitHub does not answer', function () {
    decisionGitHub(['api.github.com/repos/o/r/pulls' => fn () => throw new ConnectionException('timed out')]);

    $refusal = decisionRefusal(fn () => decisions()->approve($this->request, $this->approver));

    expect($refusal->reason)->toBe('github_failed')
        ->and($refusal->status)->toBeNull()
        ->and($refusal->getMessage())->toBe('timed out')
        ->and($this->request->fresh()->status)->toBe(CoOwnerRequestStatus::Pending);
});
