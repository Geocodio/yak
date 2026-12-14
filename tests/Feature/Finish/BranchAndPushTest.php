<?php

use App\Channels\GitHub\AppService;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\ThreadVisibility;
use App\Http\Resources\ThreadNoticeData;
use App\Jobs\AfterTurn\FinishResearchTurnJob;
use App\Jobs\CreatePullRequestJob;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadFamilyWork;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LocalGitSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->collaborators = fakeAfterTurnCollaborators();
    $this->collaborators['shell']->setCommitCount(0);
    $this->tempDir = sys_get_temp_dir() . '/yak-finish-' . uniqid();
    mkdir($this->tempDir, 0777, true);
    $this->git = LocalGitSandboxManager::withRepository($this->tempDir);
    app()->instance(SandboxManager::class, $this->git);

    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('ensureFresh');
    $credentials->shouldReceive('expire');
    app()->instance(ThreadGitHubCredentials::class, $credentials);
});

afterEach(fn () => File::deleteDirectory($this->tempDir));

function commitOnDefaultBranch(object $test, string $file): void
{
    $test->git->git(['checkout', 'main'], $test->git->workspace);
    file_put_contents("{$test->git->workspace}/{$file}", "{$file}\n");
    $test->git->git(['add', '-A'], $test->git->workspace);
    $test->git->git(['-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', 'commit', '-m', "Add {$file}"], $test->git->workspace);
}

function researchThreadWithoutBranch(object $test): array
{
    [$task, $run, $thread] = endedTurn(
        taskAttributes: ['mode' => TaskMode::Research, 'branch_name' => null],
        repositoryAttributes: ['default_branch' => 'main'],
        kind: TaskRunKind::Research,
    );
    $thread->update(['branch' => null]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'role' => RepositoryRole::Primary, 'branch' => null, 'sandbox_path' => $test->git->workspace]);

    return [$task, $run, $thread];
}

it('a research thread with commits and no branch name gets a yak/ branch, is pushed and opens a pull request', function () {
    [$task, $run, $thread] = researchThreadWithoutBranch($this);
    commitOnDefaultBranch($this, 'change.txt');

    runFinisher($run, FinishResearchTurnJob::class);

    $branch = "yak/thread-{$thread->id}";
    expect($thread->fresh()->branch)->toBe($branch)
        ->and($thread->primaryRepository->fresh()->branch)->toBe($branch)
        ->and($task->fresh()->branch_name)->toBe($branch)
        ->and($this->git->git(['rev-parse', "refs/heads/{$branch}"]))->toBe($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace));
    Queue::assertPushed(CreatePullRequestJob::class);
});

it('a research thread without commits gets no branch and opens nothing', function () {
    [$task, $run, $thread] = researchThreadWithoutBranch($this);
    $this->git->git(['checkout', 'main'], $this->git->workspace);

    runFinisher($run, FinishResearchTurnJob::class);

    expect($thread->fresh()->branch)->toBeNull()->and($task->fresh()->branch_name)->toBeNull();
    Queue::assertNotPushed(CreatePullRequestJob::class);
});

it('a push that fails writes unpushed_commits_error and the notice shows it', function () {
    [, $run, $thread] = researchThreadWithoutBranch($this);
    commitOnDefaultBranch($this, 'change.txt');
    $this->git->rejectPushes();

    runFinisher($run, FinishResearchTurnJob::class);

    expect($thread->fresh()->unpushed_commits_error)->not->toBeNull();
    expect(ThreadNoticeData::for($thread->fresh()))->toMatchArray(['kind' => 'push_failed']);
    Queue::assertNotPushed(CreatePullRequestJob::class);
});

it('an extra repository branch starts with yak/', function () {
    [, , $thread] = endedTurn(repositoryAttributes: ['default_branch' => 'main']);
    $thread->update(['branch' => null]);
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    $extra = ThreadRepository::factory()->create([
        'thread_id' => $thread->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Changes, 'branch' => null,
        'sandbox_path' => $this->git->workspace, 'setup_status' => 'ready',
    ]);
    $this->git->git(['checkout', 'main'], $this->git->workspace);
    commitOnDefaultBranch($this, 'docs.txt');

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    expect($extra->fresh()->branch)->toBe("yak/thread-{$thread->id}");
});

it('the workspace repository never gets a branch', function () {
    Repository::query()->where('slug', Repository::WORKSPACE_SLUG)->delete();
    [, , $thread] = endedTurn(repositoryAttributes: ['slug' => Repository::WORKSPACE_SLUG, 'is_workspace' => true, 'default_branch' => 'main']);
    $thread->update(['branch' => null]);
    $primary = ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => Repository::WORKSPACE_SLUG, 'role' => RepositoryRole::Primary, 'branch' => null, 'sandbox_path' => $this->git->workspace]);
    commitOnDefaultBranch($this, 'notes.txt');

    expect(app(EnsurePushedBranch::class)->pushPrimaryIfBehind($thread))->toBeFalse()
        ->and($thread->fresh()->branch)->toBeNull()
        ->and($primary->fresh()->branch)->toBeNull();
});

it('a private research thread with commits has no remote branch after its turn and does not close', function () {
    [, $run, $thread] = researchThreadWithoutBranch($this);
    $thread->update(['visibility' => ThreadVisibility::Private]);
    commitOnDefaultBranch($this, 'change.txt');

    runFinisher($run, FinishResearchTurnJob::class);

    expect($thread->fresh()->branch)->toBeNull()
        ->and($this->git->git(['branch', '--list', "yak/thread-{$thread->id}"]))->toBe('')
        ->and($thread->fresh()->unpushed_commits_error)->not->toBeNull()
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($thread->fresh()))->not->toBeNull();
    Queue::assertNotPushed(CreatePullRequestJob::class);
});

it('after the owner confirms, the branch is pushed and the pull request opens', function () {
    [, $run, $thread] = researchThreadWithoutBranch($this);
    $owner = User::factory()->create();
    $thread->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    commitOnDefaultBranch($this, 'change.txt');
    runFinisher($run, FinishResearchTurnJob::class);

    app(OpenPullRequest::class)->open($thread->fresh(), $owner, true);

    $branch = "yak/thread-{$thread->id}";
    expect($thread->fresh()->branch)->toBe($branch)
        ->and($thread->fresh()->unpushed_commits_error)->toBeNull()
        ->and($this->git->git(['rev-parse', "refs/heads/{$branch}"]))->toBe($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace));
    Queue::assertPushed(CreatePullRequestJob::class);
});

it('reports an error and opens no pull request when GitHub cannot be reached', function () {
    [, $run, $thread] = researchThreadWithoutBranch($this);
    commitOnDefaultBranch($this, 'change.txt');
    $this->git->git(['remote', 'set-url', 'origin', "{$this->tempDir}/missing.git"], $this->git->workspace);

    runFinisher($run, FinishResearchTurnJob::class);

    expect($thread->fresh()->unpushed_commits_error)->toContain('Could not reach GitHub')->not->toContain("{$this->tempDir}/missing.git");
    expect(ThreadNoticeData::for($thread->fresh()))->toMatchArray(['kind' => 'push_failed']);
    Queue::assertNotPushed(CreatePullRequestJob::class);
});

it('repairs the GitHub login of the sandbox and pushes when the first try cannot reach GitHub', function () {
    [, $run, $thread] = researchThreadWithoutBranch($this);
    commitOnDefaultBranch($this, 'change.txt');
    $this->git->git(['remote', 'set-url', 'origin', "{$this->tempDir}/missing.git"], $this->git->workspace);

    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $isExpired = false;
    $credentials->shouldReceive('expire')->andReturnUsing(function () use (&$isExpired): void {
        $isExpired = true;
    });
    $credentials->shouldReceive('ensureFresh')->andReturnUsing(function () use (&$isExpired): void {
        if ($isExpired) {
            $this->git->git(['remote', 'set-url', 'origin', $this->git->bare], $this->git->workspace);
        }
    });
    app()->instance(ThreadGitHubCredentials::class, $credentials);

    runFinisher($run, FinishResearchTurnJob::class);

    expect($thread->fresh()->unpushed_commits_error)->toBeNull()
        ->and($this->git->git(['rev-parse', "refs/heads/yak/thread-{$thread->id}"]))->toBe($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace));
    Queue::assertPushed(CreatePullRequestJob::class);
});

it('pushes commits made on top of another branch, and opens a second pull request only when that branch has none', function (?array $openPullRequest) {
    [, $run, $thread] = researchThreadWithoutBranch($this);
    $this->git->branch = 'fix/sign-up';
    $this->git->pushFromElsewhere('theirs.txt', 'theirs');
    $this->git->git(['fetch', 'origin'], $this->git->workspace);
    $this->git->git(['checkout', 'main'], $this->git->workspace);
    $this->git->git(['reset', '--hard', 'origin/fix/sign-up'], $this->git->workspace);
    commitOnDefaultBranch($this, 'change.txt');

    $gitHub = Mockery::mock(AppService::class)->shouldIgnoreMissing();
    $gitHub->shouldReceive('findOpenPullRequestForBranch')->once()->with(Mockery::any(), Mockery::any(), 'fix/sign-up')->andReturn($openPullRequest);
    app()->instance(AppService::class, $gitHub);

    runFinisher($run, FinishResearchTurnJob::class);

    expect($this->git->git(['rev-parse', "refs/heads/yak/thread-{$thread->id}"]))->toBe($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace));
    $openPullRequest === null ? Queue::assertPushed(CreatePullRequestJob::class) : Queue::assertNotPushed(CreatePullRequestJob::class);
})->with(['an open pull request' => [['number' => 7]], 'no open pull request' => [null]]);
