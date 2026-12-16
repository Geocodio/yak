<?php

use App\Jobs\Threads\ChangePullRequestJob;
use App\Jobs\Threads\MergeAllPullRequestsJob;
use App\Jobs\Threads\MergePullRequestJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryRemoteReads;
use Tests\Support\SavedPage;

/*
 * The thread pages whose pull request menu the page tests (tests/Pages) open, with the answer of the menu's own request.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->withGitHub(4242, 'jane')->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com', 'github_access_token' => 'gho_jane', 'last_merge_method' => 'squash']);
    $this->thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'title' => 'Move invoices to cursor pagination', 'repo' => 'acme/api']);
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'description' => 'Move invoices to cursor pagination', 'repo' => 'acme/api']);
    User::factory()->withGitHub(4243, 'ben')->create(['name' => 'Ben Ortiz', 'email' => 'ben@example.com']);
    User::factory()->withGitHub(4244, 'ana')->create(['name' => 'Ana Silva', 'email' => 'ana@example.com']);
    $this->actingAs($this->jane);
});

/** A repository whose branch protection requires two checks and whose settings are known. */
function menuRepository(string $slug, bool $allowsRebase = true): Repository
{
    $repository = Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug]);
    RemoteRead::put(RepositoryRemoteReads::key($repository, 'required-checks'), ['present' => true, 'names' => ['tests', 'lint']]);
    RemoteRead::put("merge-settings:{$slug}", ['squash' => true, 'merge' => true, 'rebase' => $allowsRebase, 'deletesBranchOnMerge' => true]);

    return $repository;
}

/** @param array<string, mixed> $attributes */
function menuPullRequest(Thread $thread, int $number, string $repo, int $position, array $attributes = []): ThreadRepository
{
    return ThreadRepository::factory()->for($thread)->changes()->withPullRequest($number)->create([
        'repo' => $repo, 'branch' => "yak/change-{$number}", 'pull_request_title' => "Change number {$number}", 'pull_request_head_sha' => str_repeat((string) $number, 8) . 'abcdef01', 'pull_request_mergeable_state' => 'clean',
        'ci_status' => 'passing', 'ci_checks' => [['name' => 'tests', 'state' => 'passing', 'durationSeconds' => 160], ['name' => 'lint', 'state' => 'passing', 'durationSeconds' => 28]],
        'base_has_required_checks' => true, 'merge_position' => $position, 'pull_request_author_login' => 'jane', 'pull_request_opened_by_yak' => true, ...$attributes,
    ]);
}

function saveMenu(string $name): void
{
    SavedPage::thread("thread/pull-request-menu/{$name}", test()->thread->refresh(), [route('threads.pull-requests.show', test()->thread)]);
}

it('saves a thread with one pull request that is clean to merge, and an optional check that failed', function (): void {
    menuRepository('acme/api');
    menuPullRequest($this->thread, 418, 'acme/api', 1, [
        'pull_request_mergeable_state' => 'unstable', 'ci_status' => 'failing',
        'ci_checks' => [['name' => 'tests', 'state' => 'passing'], ['name' => 'lint', 'state' => 'passing'], ['name' => 'coverage', 'state' => 'failing', 'excerpt' => 'Coverage fell by 2%']],
        'pull_request_reviews' => ['ana' => ['state' => 'approved', 'commitSha' => '418418418418418418418418abcdef01']],
    ]);

    saveMenu('one-clean');
});

it('saves a thread with one pull request that is blocked: a failing required check and conflicts', function (): void {
    menuRepository('acme/api');
    menuPullRequest($this->thread, 418, 'acme/api', 1, [
        'pull_request_mergeable_state' => 'dirty', 'ci_status' => 'failing',
        'ci_checks' => [['name' => 'tests', 'state' => 'failing', 'excerpt' => '2 tests failed'], ['name' => 'lint', 'state' => 'passing']],
        'pull_request_requested_reviewers' => ['ana'],
    ]);

    saveMenu('one-blocked');
});

it('saves a thread whose merge ran and was blocked, with the person able to bypass', function (): void {
    menuRepository('acme/api');
    $row = menuPullRequest($this->thread, 418, 'acme/api', 1, ['pull_request_mergeable_state' => 'blocked']);
    $run = ActionRuns::start($this->thread, MergePullRequestJob::kindFor($row->id), $this->jane);
    $run->succeed([
        'outcome' => 'blocked', 'rowId' => $row->id, 'number' => 418, 'method' => null, 'branchDeleted' => false, 'headSha' => $row->pull_request_head_sha, 'reason' => null, 'canBypass' => true, 'bypassRole' => 'repository admin', 'url' => $row->pull_request_url,
        'blockers' => [
            ['kind' => 'failing_check', 'label' => 'A required check failed', 'detail' => 'tests', 'fix' => 'ask_yak'],
            ['kind' => 'behind', 'label' => 'Branch is behind', 'detail' => 'The base branch has new commits.', 'fix' => 'update_branch'],
            ['kind' => 'missing_approval', 'label' => 'Approval needed', 'detail' => 'Ana approved · 1 of 2 required', 'fix' => 'request_review'],
        ],
    ]);

    saveMenu('merge-blocked');
});

it('saves a thread whose merge is running, and one that was refused by GitHub', function (): void {
    menuRepository('acme/api');
    $row = menuPullRequest($this->thread, 418, 'acme/api', 1);
    ActionRuns::start($this->thread, MergePullRequestJob::kindFor($row->id), $this->jane)->heartbeat('Asking GitHub');
    saveMenu('merge-running');

    ActionRuns::latest($this->thread, MergePullRequestJob::kindFor($row->id))?->succeed([
        'outcome' => 'refused', 'rowId' => $row->id, 'number' => 418, 'method' => 'squash', 'branchDeleted' => false, 'headSha' => null, 'reason' => 'Repository rule violations found', 'blockers' => [], 'canBypass' => false, 'bypassRole' => null, 'url' => $row->pull_request_url,
    ]);
    saveMenu('merge-refused');
});

it('saves a thread whose pull request merged', function (): void {
    menuRepository('acme/api');
    $row = menuPullRequest($this->thread, 418, 'acme/api', 1, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    $run = ActionRuns::start($this->thread, MergePullRequestJob::kindFor($row->id), $this->jane);
    $run->succeed(['outcome' => 'merged', 'rowId' => $row->id, 'number' => 418, 'method' => 'squash', 'branchDeleted' => true, 'headSha' => null, 'reason' => null, 'blockers' => [], 'canBypass' => false, 'bypassRole' => null, 'url' => $row->pull_request_url]);

    saveMenu('merged');
});

it('saves a thread with several pull requests in merge order: clean, a draft and one that is behind', function (): void {
    menuRepository('acme/api');
    menuRepository('acme/web', allowsRebase: false);
    menuRepository('acme/docs');
    menuPullRequest($this->thread, 418, 'acme/api', 1);
    menuPullRequest($this->thread, 419, 'acme/web', 2, ['pull_request_is_draft' => true, 'ci_status' => 'passing']);
    menuPullRequest($this->thread, 420, 'acme/docs', 3, ['pull_request_mergeable_state' => 'behind', 'merge_reason' => 'The docs describe the new API.']);

    saveMenu('several');
});

it('saves a thread whose merge all stopped at a pull request that could not merge', function (): void {
    menuRepository('acme/api');
    menuRepository('acme/web');
    $first = menuPullRequest($this->thread, 418, 'acme/api', 1, ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
    $second = menuPullRequest($this->thread, 419, 'acme/web', 2, ['pull_request_mergeable_state' => 'behind']);
    $run = ActionRuns::start($this->thread, MergeAllPullRequestsJob::KIND, $this->jane);
    $run->succeed([
        'outcome' => 'stopped',
        'merged' => [['rowId' => $first->id, 'number' => 418, 'repo' => 'acme/api', 'method' => 'squash', 'branchDeleted' => true]],
        'stoppedAt' => ['rowId' => $second->id, 'number' => 419, 'repo' => 'acme/web', 'result' => [
            'outcome' => 'blocked', 'rowId' => $second->id, 'number' => 419, 'method' => null, 'branchDeleted' => false, 'headSha' => $second->pull_request_head_sha, 'reason' => null, 'canBypass' => false, 'bypassRole' => null, 'url' => $second->pull_request_url,
            'blockers' => [['kind' => 'behind', 'label' => 'Branch is behind', 'detail' => 'The base branch has new commits.', 'fix' => 'update_branch']],
        ]],
    ]);
    ActionRuns::start($this->thread, ChangePullRequestJob::kindFor('update-branch', $second->id), $this->jane)->succeed(['outcome' => 'done', 'reason' => null]);

    saveMenu('merge-all-stopped');
});

it('saves a thread whose person has not connected GitHub yet', function (): void {
    $this->jane->forceFill(['github_access_token' => null, 'github_refresh_token' => null])->save();
    menuRepository('acme/api');
    menuPullRequest($this->thread, 418, 'acme/api', 1);

    saveMenu('no-token');
});
