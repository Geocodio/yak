<?php

use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\Repos\ThreadRepositoryBranches;
use App\Services\Threads\UnpushedCommits;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LocalGitSandboxManager;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

const PERSONS_BRANCH = 'fix/sign-up';

beforeEach(function () {
    Queue::fake();
    fakeAfterTurnCollaborators();
    configureFakeGitHubApp();
    $this->tempDir = sys_get_temp_dir() . '/yak-existing-' . uniqid();
    mkdir($this->tempDir, 0777, true);
    $this->git = LocalGitSandboxManager::withRepository($this->tempDir);
    app()->instance(SandboxManager::class, $this->git);
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('ensureFresh');
    app()->instance(ThreadGitHubCredentials::class, $credentials);

    [$this->task, , $this->thread] = endedTurn(repositoryAttributes: ['default_branch' => 'main']);
    $this->thread->update(['branch' => 'yak/thread-branch']);
    $this->row = ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => $this->thread->repo, 'role' => RepositoryRole::Primary, 'branch' => 'yak/thread-branch', 'sandbox_path' => $this->git->workspace]);

    // A person's pull request, whose commit the sandbox has on its default branch, as after a fetch and a reset.
    $this->git->git(['checkout', 'main'], $this->git->workspace);
    commitFile($this->git, 'theirs.txt');
    $this->git->git(['push', 'origin', 'HEAD:refs/heads/' . PERSONS_BRANCH], $this->git->workspace);
    $this->personsHead = headOf($this->git);
});

afterEach(fn () => File::deleteDirectory($this->tempDir));

function commitFile(LocalGitSandboxManager $git, string $file): void
{
    file_put_contents("{$git->workspace}/{$file}", "{$file}\n");
    $git->git(['add', '-A'], $git->workspace);
    $git->git(['-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', 'commit', '-m', "Add {$file}"], $git->workspace);
}

function headOf(LocalGitSandboxManager $git): string
{
    return $git->git(['rev-parse', 'HEAD'], $git->workspace);
}

/** @param  array<string, mixed>  $head */
function fakeOpenPullRequest(object $test, array $head = []): string
{
    $name = $test->thread->primaryRepository->repository->github_full_name;
    $url = "https://github.com/{$name}/pull/51";
    Http::fake(gitHubTokenFake() + [
        "api.github.com/repos/{$name}/pulls*" => Http::response([[
            'number' => 51, 'html_url' => $url, 'title' => 'Fix sign-up', 'draft' => false, 'created_at' => '2026-03-01T10:00:00Z',
            'head' => ['sha' => $test->personsHead, 'ref' => PERSONS_BRANCH, 'repo' => ['full_name' => $name], ...$head],
        ]]),
        'api.github.com/*' => Http::response([]),
    ]);

    return $url;
}

it('links the pull request of a person that the commits build on, and pushes the new commits to it', function () {
    $url = fakeOpenPullRequest($this);
    commitFile($this->git, 'mine.txt');

    app(UnpushedCommits::class)->push($this->thread);

    expect($this->git->git(['rev-parse', 'refs/heads/' . PERSONS_BRANCH]))->toBe(headOf($this->git))
        ->and($this->thread->fresh())->branch->toBe(PERSONS_BRANCH)->unpushed_commits_error->toBeNull()
        ->and($this->row->fresh())->pull_request_number->toBe(51)->pull_request_state->toBe('open')->last_pushed_sha->toBe(headOf($this->git));

    expect(PullRequestLinkData::forFamily($this->thread->fresh(), User::factory()->create()))->toHaveCount(1)
        ->{0}->toMatchArray(['number' => 51, 'url' => $url, 'state' => 'open']);

    // A retry pushes a task's branch by force, and a task's pull request gets a description from Yak.
    expect($this->task->fresh())->pr_url->toBeNull()->branch_name->not->toBe(PERSONS_BRANCH);
});

it('links a pull request that already has every commit', function () {
    fakeOpenPullRequest($this);

    expect(app(EnsurePushedBranch::class)->pushPrimaryIfBehind($this->thread))->toBeFalse()
        ->and($this->row->fresh()->pull_request_number)->toBe(51);
});

it('leaves the pull request of another thread, of a fork and of other commits alone', function (string $case) {
    $url = fakeOpenPullRequest($this, match ($case) {
        'fork' => ['repo' => ['full_name' => 'somebody/fork']],
        'other commits' => ['sha' => str_repeat('a', 40)],
        default => [],
    });

    if ($case === 'another thread') {
        ThreadRepository::factory()->create(['thread_id' => Thread::factory()->create()->id, 'pull_request_url' => $url, 'pull_request_number' => 51]);
    }

    $this->git->git(['checkout', '-B', 'yak/thread-branch'], $this->git->workspace);
    commitFile($this->git, 'mine.txt');

    app(UnpushedCommits::class)->push($this->thread);

    expect($this->row->fresh())->pull_request_url->toBeNull()->branch->toBe('yak/thread-branch')
        ->and($this->git->git(['rev-parse', 'refs/heads/' . PERSONS_BRANCH]))->toBe($this->personsHead)
        ->and($this->git->git(['rev-parse', 'refs/heads/yak/thread-branch']))->toBe(headOf($this->git));
})->with(['another thread', 'fork', 'other commits']);

it('says so when new commits are on a branch that the thread does not push', function () {
    Http::fake(gitHubTokenFake() + ['api.github.com/*' => Http::response([])]);
    commitFile($this->git, 'mine.txt');

    app(UnpushedCommits::class)->push($this->thread);

    expect($this->thread->fresh()->unpushed_commits_error)->toContain('New commits are on main, but this thread pushes yak/thread-branch');
});

it('links the pull request after Yak pushed the commits to a branch of the thread', function () {
    fakeOpenPullRequest($this);
    $this->git->git(['checkout', '-B', 'yak/thread-branch'], $this->git->workspace);
    commitFile($this->git, 'mine.txt');
    $this->git->git(['push', 'origin', 'yak/thread-branch'], $this->git->workspace);
    $this->row->update(['last_pushed_sha' => headOf($this->git)]);

    app(UnpushedCommits::class)->push($this->thread);

    expect($this->row->fresh()->pull_request_number)->toBe(51)
        ->and($this->git->git(['rev-parse', 'refs/heads/' . PERSONS_BRANCH]))->toBe(headOf($this->git));
});

it('links nothing while a task waits for the checks of its own branch', function () {
    fakeOpenPullRequest($this);
    $this->task->update(['status' => TaskStatus::AwaitingCi]);

    app(EnsurePushedBranch::class)->pushPrimaryIfBehind($this->thread);

    expect($this->row->fresh()->pull_request_url)->toBeNull();
});

it('keeps the branch of a person out of the other repositories of the thread', function () {
    $extra = ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'role' => RepositoryRole::Changes, 'branch' => null]);
    $this->thread->update(['branch' => PERSONS_BRANCH]);

    app(ThreadRepositoryBranches::class)->assign($this->thread);

    expect($extra->fresh()->branch)->toBe("yak/thread-{$this->thread->id}");
});

it('keeps a thread on the branch a person started it on, when that branch builds on another pull request', function () {
    fakeOpenPullRequest($this);
    $this->git->git(['checkout', '-B', 'stacked'], $this->git->workspace);
    $this->thread->update(['branch' => 'stacked', 'builds_on_existing_branch' => true]);
    $this->row->update(['branch' => 'stacked']);
    commitFile($this->git, 'mine.txt');

    app(UnpushedCommits::class)->push($this->thread);

    expect($this->git->git(['rev-parse', 'refs/heads/stacked']))->toBe(headOf($this->git))
        ->and($this->git->git(['rev-parse', 'refs/heads/' . PERSONS_BRANCH]))->toBe($this->personsHead)
        ->and($this->thread->fresh()->branch)->toBe('stacked')
        ->and($this->row->fresh()->pull_request_number)->toBeNull();
});
