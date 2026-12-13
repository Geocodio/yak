<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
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
        'api.github.com/repos/o/r/branches/*' => fn () => Http::response(['commit' => ['sha' => cache('gate-head', 'aaa')]]),
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/user/4242' => Http::response(['login' => 'mhansen']),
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
