<?php

use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PullRequests\ExistingPullRequest;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\Repos\ThreadRepositoryBranches;
use App\Services\Threads\Repos\ThreadRepositoryRoles;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\UnpushedCommits;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LocalGitSandboxManager;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

const PERSONS_BRANCH = 'fix/sign-up';

/**
 * A copy of one prepared repository: origin has a person's commit on their branch, and the sandbox has it on its
 * default branch, as after a fetch and a reset. Building it takes a dozen git processes, copying it takes two.
 */
function sandboxWithPersonsCommit(string $directory): LocalGitSandboxManager
{
    static $template = null;

    if ($template === null) {
        $template = sys_get_temp_dir() . '/yak-person-template-' . uniqid();
        mkdir($template, 0777, true);
        $git = LocalGitSandboxManager::withRepository($template);
        $git->git(['checkout', 'main'], $git->workspace);
        commitFileInPersonsSandbox($git, 'theirs.txt');
        $git->git(['push', 'origin', 'HEAD:refs/heads/' . PERSONS_BRANCH], $git->workspace);
        register_shutdown_function(fn () => exec('rm -rf ' . escapeshellarg($template)));
    }

    Process::run(['cp', '-a', $template, $directory])->throw();
    $git = new LocalGitSandboxManager;
    [$git->bare, $git->workspace] = ["{$directory}/origin.git", "{$directory}/workspace"];
    $git->git(['remote', 'set-url', 'origin', $git->bare], $git->workspace);

    return $git;
}

function commitFileInPersonsSandbox(LocalGitSandboxManager $git, string $file): void
{
    file_put_contents("{$git->workspace}/{$file}", "{$file}\n");
    $git->git(['add', '-A'], $git->workspace);
    $git->git(['-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', 'commit', '-m', "Add {$file}"], $git->workspace);
}

function sandboxHead(LocalGitSandboxManager $git): string
{
    return $git->git(['rev-parse', 'HEAD'], $git->workspace);
}

function branchOnOrigin(LocalGitSandboxManager $git, string $branch): string
{
    return $git->git(['rev-parse', "refs/heads/{$branch}"]);
}

/** The person's open pull request 51, and what GitHub says about its branch. */
function fakePersonsPullRequest(object $test, array $head = [], bool $isProtected = false, array $others = []): string
{
    $name = $test->thread->primaryRepository->repository->github_full_name;
    $url = "https://github.com/{$name}/pull/51";
    Http::fake(gitHubTokenFake() + [
        "api.github.com/repos/{$name}/branches/*" => Http::response(['protected' => $isProtected, 'commit' => ['sha' => $test->personsHead]]),
        "api.github.com/repos/{$name}/pulls*" => Http::response([...$others, [
            'number' => 51, 'html_url' => $url, 'title' => 'Fix sign-up', 'draft' => false, 'created_at' => '2026-03-01T10:00:00Z',
            'base' => ['ref' => 'main'], 'head' => ['sha' => $test->personsHead, 'ref' => PERSONS_BRANCH, 'repo' => ['full_name' => $name], ...$head],
        ]]),
        "api.github.com/repos/{$name}/commits/*/check-suites*" => Http::response(['check_suites' => []]),
        "api.github.com/repos/{$name}/actions/*" => Http::response(['workflow_runs' => []]),
    ]);

    return $url;
}

/** A second pull request that merges into the person's branch. */
function pullRequestOnTopOfPersons(): array
{
    return [['number' => 52, 'html_url' => 'https://github.com/acme/app/pull/52', 'base' => ['ref' => PERSONS_BRANCH], 'head' => ['sha' => 'b', 'ref' => 'fix/other']]];
}

function onThreadBranch(LocalGitSandboxManager $git, string $branch = 'yak/thread-branch'): void
{
    $git->git(['checkout', '-B', $branch], $git->workspace);
}

beforeEach(function () {
    Queue::fake();
    Exceptions::fake();
    fakeAfterTurnCollaborators();
    configureFakeGitHubApp();
    $this->directory = sys_get_temp_dir() . '/yak-person-' . uniqid();
    $this->git = sandboxWithPersonsCommit($this->directory);
    app()->instance(SandboxManager::class, $this->git);
    app()->instance(ThreadGitHubCredentials::class, Mockery::mock(ThreadGitHubCredentials::class)->shouldIgnoreMissing());

    [$this->task, , $this->thread] = endedTurn(repositoryAttributes: ['default_branch' => 'main']);
    $this->thread->update(['branch' => 'yak/thread-branch']);
    $this->row = ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => $this->thread->repo, 'branch' => 'yak/thread-branch', 'sandbox_path' => $this->git->workspace]);
    $this->personsHead = sandboxHead($this->git);
});

afterEach(fn () => File::deleteDirectory($this->directory));

it('links the pull request a new commit builds on, pushes to its branch and opens no second one', function () {
    $url = fakePersonsPullRequest($this);
    commitFileInPersonsSandbox($this->git, 'mine.txt');

    app(UnpushedCommits::class)->push($this->thread);

    expect(branchOnOrigin($this->git, PERSONS_BRANCH))->toBe(sandboxHead($this->git))
        ->and($this->thread->fresh())->branch->toBe(PERSONS_BRANCH)->unpushed_commits_error->toBeNull()
        ->and($this->row->fresh())->pull_request_number->toBe(51)->pull_request_state->toBe('open')->last_pushed_sha->toBe(sandboxHead($this->git));
    expect(PullRequestLinkData::forFamily($this->thread->fresh(), User::factory()->create()))->toHaveCount(1)
        ->{0}->toMatchArray(['number' => 51, 'url' => $url, 'state' => 'open']);
    // A retry force-pushes a task's branch and rewrites a task's description, so the task never carries the link.
    expect($this->task->fresh())->pr_url->toBeNull()->branch_name->toBe('yak/test-1');

    app(OpenPullRequest::class)->openAfterTurn($this->thread->fresh());
    Queue::assertNotPushed(CreatePullRequestJob::class);
});

it('links a pull request that already has every commit', function () {
    fakePersonsPullRequest($this);

    expect(app(EnsurePushedBranch::class)->pushPrimaryIfBehind($this->thread))->toBeFalse()
        ->and($this->row->fresh()->pull_request_number)->toBe(51);
});

it('links after the commits already reached the branch of the thread', function () {
    fakePersonsPullRequest($this);
    onThreadBranch($this->git);
    commitFileInPersonsSandbox($this->git, 'mine.txt');
    $this->git->git(['push', 'origin', 'yak/thread-branch'], $this->git->workspace);
    $this->row->update(['last_pushed_sha' => sandboxHead($this->git)]);

    app(UnpushedCommits::class)->push($this->thread);

    expect($this->row->fresh()->pull_request_number)->toBe(51)
        ->and(branchOnOrigin($this->git, PERSONS_BRANCH))->toBe(sandboxHead($this->git));
});

it('keeps pushing its own branch when the pull request belongs to another thread', function () {
    $url = fakePersonsPullRequest($this);
    ThreadRepository::factory()->create(['pull_request_url' => $url, 'pull_request_number' => 51]);
    onThreadBranch($this->git);
    commitFileInPersonsSandbox($this->git, 'mine.txt');

    app(UnpushedCommits::class)->push($this->thread);

    expect($this->row->fresh())->pull_request_url->toBeNull()->branch->toBe('yak/thread-branch')
        ->and(branchOnOrigin($this->git, PERSONS_BRANCH))->toBe($this->personsHead)
        ->and(branchOnOrigin($this->git, 'yak/thread-branch'))->toBe(sandboxHead($this->git));
});

it('does not link a pull request that is not the destination of the work', function (array $head, bool $isProtected, array $others, ?TaskStatus $taskStatus = null, bool $isCheckedOutOnly = false) {
    fakePersonsPullRequest($this, $head, $isProtected, $others);
    onThreadBranch($this->git);

    if ($isCheckedOutOnly) {
        $this->git->git(['reflog', 'expire', '--expire=now', '--all'], $this->git->workspace);
    } else {
        commitFileInPersonsSandbox($this->git, 'mine.txt');
    }

    if ($taskStatus !== null) {
        YakTask::query()->whereKey($this->task->id)->update(['status' => $taskStatus->value]);
    }

    app(ExistingPullRequest::class)->linkIfBuiltOn($this->thread, $this->row);

    expect($this->row->fresh())->pull_request_url->toBeNull()->branch->toBe('yak/thread-branch')
        ->and($this->thread->fresh()->branch)->toBe('yak/thread-branch');
    // A failure inside the link is only reported, so one would pass for a refusal. Redis is absent in tests.
    expect(collect(Exceptions::reported())->reject(fn (Throwable $exception): bool => $exception instanceof RedisException))->toBeEmpty();
    Queue::assertNotPushed(RefreshSiblingBlocksJob::class);
})->with([
    'the head is in a fork' => [['repo' => ['full_name' => 'somebody/fork']], false, []],
    'it has other commits' => [['sha' => str_repeat('a', 40)], false, []],
    'a branch name that is not safe in a sandbox command' => [['ref' => 'fix;id'], false, []],
    'a protected branch' => [[], true, []],
    'the base of another pull request' => [[], false, pullRequestOnTopOfPersons()],
    'a task waiting for the checks of its own branch' => [[], false, [], TaskStatus::AwaitingCi],
    'a task retrying its own branch' => [[], false, [], TaskStatus::Retrying],
    'a sandbox that only checked the pull request out' => [[], false, [], null, true],
]);

it('says so when new commits are on a branch that the thread does not push', function () {
    Http::fake(gitHubTokenFake() + ['api.github.com/repos/*/pulls*' => Http::response([])]);
    commitFileInPersonsSandbox($this->git, 'mine.txt');

    app(UnpushedCommits::class)->push($this->thread);

    expect($this->thread->fresh()->unpushed_commits_error)->toContain('New commits are on main, but this thread pushes yak/thread-branch');
});

it('keeps the branch a person started the thread on, when it builds on another pull request', function () {
    fakePersonsPullRequest($this);
    onThreadBranch($this->git, 'stacked');
    $this->thread->update(['branch' => 'stacked', 'builds_on_existing_branch' => true]);
    $this->row->update(['branch' => 'stacked']);
    commitFileInPersonsSandbox($this->git, 'mine.txt');

    app(UnpushedCommits::class)->push($this->thread);

    expect(branchOnOrigin($this->git, 'stacked'))->toBe(sandboxHead($this->git))
        ->and(branchOnOrigin($this->git, PERSONS_BRANCH))->toBe($this->personsHead)
        ->and($this->thread->fresh()->branch)->toBe('stacked')
        ->and($this->row->fresh()->pull_request_number)->toBeNull();
});

it('links the pull request of a branch that a person chose, also when others share it', function () {
    fakePersonsPullRequest($this, isProtected: true, others: pullRequestOnTopOfPersons());
    onThreadBranch($this->git, PERSONS_BRANCH);
    $this->git->git(['reflog', 'expire', '--expire=now', '--all'], $this->git->workspace);
    $this->thread->update(['branch' => PERSONS_BRANCH, 'builds_on_existing_branch' => true]);
    $this->row->update(['branch' => PERSONS_BRANCH]);

    app(ExistingPullRequest::class)->linkIfBuiltOn($this->thread, $this->row);

    expect($this->row->fresh()->pull_request_number)->toBe(51);
});

it('links nothing to a private thread before its owner publishes it', function () {
    fakePersonsPullRequest($this);
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
    commitFileInPersonsSandbox($this->git, 'mine.txt');

    app(UnpushedCommits::class)->push($this->thread->fresh());

    expect($this->row->fresh()->pull_request_url)->toBeNull()
        ->and(branchOnOrigin($this->git, PERSONS_BRANCH))->toBe($this->personsHead);
    Queue::assertNotPushed(RefreshSiblingBlocksJob::class);

    ThreadPublishGuard::acknowledge($this->thread->fresh());
    app(UnpushedCommits::class)->push($this->thread->fresh());

    expect($this->row->fresh()->pull_request_number)->toBe(51)
        ->and(branchOnOrigin($this->git, PERSONS_BRANCH))->toBe(sandboxHead($this->git));
});

it('links nothing for a thread that lost its private access', function () {
    fakePersonsPullRequest($this);
    commitFileInPersonsSandbox($this->git, 'mine.txt');
    $this->thread->primaryRepository->repository->forceFill(['github_visibility' => 'public'])->save();
    $thread = $this->thread->fresh();

    app(ExistingPullRequest::class)->linkIfBuiltOn($thread, $this->row->fresh());

    expect($thread->lostPrivateAccess())->toBeTrue()
        ->and($this->row->fresh()->pull_request_url)->toBeNull()
        ->and($thread->fresh()->branch)->toBe('yak/thread-branch');
    Queue::assertNotPushed(RefreshSiblingBlocksJob::class);
});

it('gives the other repositories of the thread a branch of their own, not the branch of the person', function (RepositoryRole $role) {
    Repository::factory()->create(['slug' => 'acme/other', 'github_full_name' => 'acme/other']);
    $extra = ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/other', 'role' => $role, 'branch' => null]);
    $this->thread->update(['branch' => PERSONS_BRANCH]);

    $role === RepositoryRole::Context
        ? app(ThreadRepositoryRoles::class)->promoteToChanges($extra)
        : app(ThreadRepositoryBranches::class)->assign($this->thread);

    expect($extra->fresh()->branch)->toBe("yak/thread-{$this->thread->id}");
})->with(['a changes repository' => RepositoryRole::Changes, 'a context repository that gets changes' => RepositoryRole::Context]);
