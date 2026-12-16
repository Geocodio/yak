<?php

use App\Channels\Slack\CoOwnerBlocks;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Http\Resources\CoOwnerPanelData;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerDecisions;
use App\Services\Remote\ActionRuns;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    configureFakeGitHubApp();
    config()->set('yak.pr_title_writer.enabled', false);
    Bus::fake([SendCoOwnerMessagesJob::class, SendNotificationJob::class]);
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: enforce\n", 'risk-profile.yml' => concernsYaml()]);

    Repository::workspace();
    $this->docs = Repository::factory()->create(['slug' => 'o-r', 'github_full_name' => 'o/r', 'default_branch' => 'main']);
    $this->thread = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG, 'branch' => null]);
    $this->task = YakTask::factory()->create(['repo' => Repository::WORKSPACE_SLUG, 'thread_id' => $this->thread->id, 'status' => TaskStatus::Success, 'source' => 'slack', 'mode' => TaskMode::Fix, 'started_by_user_id' => null, 'result_summary' => 'Changed the docs']);
    $this->row = ThreadRepository::factory()->for($this->thread)->changes()->create(['repo' => 'o-r', 'sandbox_path' => '/home/yak/extras/r', 'branch' => "yak/thread-{$this->thread->id}", 'ci_status' => 'passing']);
});

function workspaceGateFakes(): void
{
    Http::fake([
        'api.github.com/repos/o/r/branches/*' => fn () => cache('gate-unreadable') ? Http::response([], 500) : Http::response(['commit' => ['sha' => cache('gate-head', 'aaa')]]),
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/user/4242' => Http::response(['login' => 'jcooper']),
        'api.github.com/repos/o/r/collaborators/*/permission' => Http::response(['role_name' => 'write']),
        'api.github.com/repos/o/r/compare/*' => Http::response(['files' => [['filename' => 'AGENTS.md', 'status' => 'modified', 'additions' => 4, 'deletions' => 1]]]),
        'api.github.com/repos/o/r/pulls?*' => Http::response([]),
        'api.github.com/repos/o/r/pulls' => Http::response(['number' => 7, 'html_url' => 'https://github.com/o/r/pull/7']),
        'api.github.com/repos/o/r/issues/*/labels' => Http::response([]),
        'api.github.com/repos/o/r/pulls/*/requested_reviewers' => Http::response([]),
        '*' => Http::response([]),
    ]);
}

it('the co-owner gate runs for that pull request', function () {
    workspaceGateFakes();

    OpenRepositoryPullRequestJob::dispatchSync($this->row->id);

    $request = CoOwnerRequest::query()->where('task_id', $this->task->id)->sole();
    expect($this->row->refresh()->pull_request_url)->toBeNull()
        ->and($request->repository_id)->toBe($this->docs->id)
        ->and($request->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($this->task->refresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls'));
});

it('opens the pull request of the repository that joined once a co-owner approves', function () {
    workspaceGateFakes();
    OpenRepositoryPullRequestJob::dispatchSync($this->row->id);
    $request = CoOwnerRequest::query()->where('task_id', $this->task->id)->sole();
    $approver = User::factory()->withGitHub()->create();

    app(CoOwnerDecisions::class)->approve($request, $approver);

    expect($this->row->refresh()->pull_request_url)->toBe('https://github.com/o/r/pull/7')
        ->and($this->task->refresh()->status)->toBe(TaskStatus::Success)
        ->and($request->refresh()->status)->toBe(CoOwnerRequestStatus::Approved);
});

it('opens the pull request at once when the gate is off', function () {
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: off\n", 'risk-profile.yml' => concernsYaml()]);
    workspaceGateFakes();

    OpenRepositoryPullRequestJob::dispatchSync($this->row->id);

    expect($this->row->refresh()->pull_request_url)->toBe('https://github.com/o/r/pull/7')
        ->and(CoOwnerRequest::query()->count())->toBe(0);
});

it('holds a joined repository in a thread that started in research mode', function () {
    workspaceGateFakes();
    $this->task->update(['mode' => TaskMode::Research]);

    OpenRepositoryPullRequestJob::dispatchSync($this->row->id);

    expect(CoOwnerRequest::query()->where('task_id', $this->task->id)->sole()->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($this->row->refresh()->pull_request_url)->toBeNull();
});

it('judges new commits again after a request is pending', function () {
    workspaceGateFakes();
    cache(['gate-head' => 'aaa']);
    OpenRepositoryPullRequestJob::dispatchSync($this->row->id);
    cache(['gate-head' => 'bbb']);

    OpenRepositoryPullRequestJob::dispatchSync($this->row->id);

    $requests = CoOwnerRequest::query()->where('task_id', $this->task->id)->orderBy('id')->get();
    expect($requests)->toHaveCount(2)
        ->and($requests[0]->status)->toBe(CoOwnerRequestStatus::Superseded)
        ->and($requests[1]->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($requests[1]->judged_commit_sha)->toBe('bbb');
});

it('does not open a pull request for commits that came after the approved commit', function () {
    workspaceGateFakes();
    cache(['gate-head' => 'aaa']);
    OpenRepositoryPullRequestJob::dispatchSync($this->row->id);
    $request = CoOwnerRequest::query()->where('task_id', $this->task->id)->sole();
    cache(['gate-head' => 'bbb']);

    app(CoOwnerDecisions::class)->approve($request, User::factory()->withGitHub()->create());

    expect($this->row->refresh()->pull_request_url)->toBeNull();
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls'));
});

it('holds the second pull request of a primary repository for a co-owner when a person without write access made the new commit', function () {
    workspaceGateFakes();
    $thread = Thread::factory()->create(['repo' => 'o-r', 'branch' => 'yak/after-merge']);
    $task = YakTask::factory()->create(['repo' => 'o-r', 'thread_id' => $thread->id, 'branch_name' => 'yak/after-merge', 'status' => TaskStatus::Success, 'source' => 'slack', 'mode' => TaskMode::Fix, 'started_by_user_id' => null, 'result_summary' => 'Changed the docs']);
    $primary = ThreadRepository::factory()->for($thread)->create(['repo' => 'o-r', 'branch' => 'yak/after-merge', 'ci_status' => 'passing', 'pull_request_url' => null]);

    OpenRepositoryPullRequestJob::dispatchSync($primary->id);

    expect($primary->refresh()->pull_request_url)->toBeNull()
        ->and(CoOwnerRequest::query()->where('task_id', $task->id)->sole()->status)->toBe(CoOwnerRequestStatus::Pending);
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls'));
});

function primaryRowOfOwnRepository(string $taskBranch, string $rowBranch): array
{
    $thread = Thread::factory()->create(['repo' => 'o-r', 'branch' => $rowBranch]);
    $task = YakTask::factory()->create(['repo' => 'o-r', 'thread_id' => $thread->id, 'branch_name' => $taskBranch, 'status' => TaskStatus::Success, 'source' => 'slack', 'mode' => TaskMode::Fix, 'started_by_user_id' => null, 'result_summary' => 'Changed the docs']);
    $row = ThreadRepository::factory()->for($thread)->create(['repo' => 'o-r', 'branch' => $rowBranch, 'ci_status' => 'passing', 'pull_request_url' => null]);

    return [$task, $row];
}

it('does not open the pull request of a primary repository for commits that came after the approved commit, and judges them again', function () {
    workspaceGateFakes();
    [$task, $row] = primaryRowOfOwnRepository('yak/after-merge', 'yak/after-merge');
    cache(['gate-head' => 'aaa']);
    OpenRepositoryPullRequestJob::dispatchSync($row->id);
    $request = CoOwnerRequest::query()->where('task_id', $task->id)->sole();
    cache(['gate-head' => 'bbb']);

    app(CoOwnerDecisions::class)->approve($request, User::factory()->withGitHub()->create());

    $requests = CoOwnerRequest::query()->where('task_id', $task->id)->orderBy('id')->get();
    expect($row->refresh()->pull_request_url)->toBeNull()
        ->and($requests)->toHaveCount(2)
        ->and($requests[1]->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($requests[1]->judged_commit_sha)->toBe('bbb');
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls'));
});

it('judges the branch that gets published, not the branch of the task', function () {
    workspaceGateFakes();
    [$task, $row] = primaryRowOfOwnRepository('yak/task-branch', 'yak/row-branch');

    OpenRepositoryPullRequestJob::dispatchSync($row->id);

    expect($row->refresh()->pull_request_url)->toBeNull()
        ->and(CoOwnerRequest::query()->where('task_id', $task->id)->sole()->status)->toBe(CoOwnerRequestStatus::Pending);
    Http::assertSent(fn ($r) => str_contains($r->url(), '/compare/') && str_contains($r->url(), 'row-branch'));
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/compare/') && str_contains($r->url(), 'task-branch'));
});

it('opens the pull request of an approved primary row for the branch that was judged', function () {
    workspaceGateFakes();
    [$task, $row] = primaryRowOfOwnRepository('yak/task-branch', 'yak/row-branch');
    OpenRepositoryPullRequestJob::dispatchSync($row->id);
    $request = CoOwnerRequest::query()->where('task_id', $task->id)->sole();

    app(CoOwnerDecisions::class)->approve($request, User::factory()->withGitHub()->create());

    expect($row->refresh()->pull_request_url)->toBe('https://github.com/o/r/pull/7');
    Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls') && $r['head'] === 'yak/row-branch');
});

it('judges a primary row again when the head could not be read at the request', function () {
    workspaceGateFakes();
    [$task, $row] = primaryRowOfOwnRepository('yak/after-merge', 'yak/after-merge');
    cache(['gate-unreadable' => true]);
    OpenRepositoryPullRequestJob::dispatchSync($row->id);
    $request = CoOwnerRequest::query()->where('task_id', $task->id)->sole();
    cache(['gate-unreadable' => false]);

    app(CoOwnerDecisions::class)->approve($request, User::factory()->withGitHub()->create());

    $requests = CoOwnerRequest::query()->where('task_id', $task->id)->orderBy('id')->get();
    expect($row->refresh()->pull_request_url)->toBeNull()
        ->and($requests)->toHaveCount(2)
        ->and($requests[1]->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($requests[1]->judged_commit_sha)->toBe('aaa');
    Http::assertNotSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/pulls'));
});

it('names the branch of the row in the messages, the panel and the compare link, from the first message on', function () {
    workspaceGateFakes();
    [$task, $row] = primaryRowOfOwnRepository('yak/task-branch', 'yak/row-branch');
    $markAtCreation = null;
    CoOwnerRequest::creating(function (CoOwnerRequest $request) use (&$markAtCreation): void {
        $markAtCreation = $request->thread_repository_id;
    });

    OpenRepositoryPullRequestJob::dispatchSync($row->id);

    $request = CoOwnerRequest::query()->where('task_id', $task->id)->sole()->load('task', 'repository');
    $blocks = json_encode(CoOwnerBlocks::threadHeld($request), JSON_UNESCAPED_SLASHES);
    expect($markAtCreation)->toBe($row->id)
        ->and($request->judgedBranch())->toBe('yak/row-branch')
        ->and($blocks)->toContain('CI passed on yak/row-branch')->toContain('o/r/compare/main...' . $request->judged_commit_sha)->not->toContain('task-branch')
        ->and(CoOwnerPanelData::forRequest($request, User::factory()->create()))->toMatchArray(['branch' => 'yak/row-branch']);
});

it('tells the co-owner panel that the GitHub account is taken, from the failed connect run', function () {
    workspaceGateFakes();
    [$task, $row] = primaryRowOfOwnRepository('yak/task-branch', 'yak/row-branch');
    OpenRepositoryPullRequestJob::dispatchSync($row->id);
    $request = CoOwnerRequest::query()->where('task_id', $task->id)->sole()->load('task', 'repository');
    $viewer = User::factory()->create();
    $run = ActionRuns::start($viewer, 'github.connect', $viewer);
    $run->forceFill(['result' => ['taken' => ['name' => 'Casey Brown', 'login' => 'amorgan']]])->save();
    $run->fail('That GitHub account is already linked.');

    expect(CoOwnerPanelData::forRequest($request, $viewer)['linkError'])
        ->toBe(['kind' => 'taken', 'code' => null, 'ownerName' => 'Casey Brown', 'ownerLogin' => 'amorgan']);
});
