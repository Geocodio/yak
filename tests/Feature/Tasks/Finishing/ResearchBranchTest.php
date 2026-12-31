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
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadFamilyWork;
use Illuminate\Support\Facades\Queue;
use Tests\Support\LocalGitSandboxManager;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    Queue::fake();
    fakeAfterTurnCollaborators()['shell']->setCommitCount(0);
    $this->git = tasksG7Git();
});

afterEach(fn () => tasksG7RemoveGit($this->git));

/**
 * A research turn that ended in a thread without a branch, with a commit on the default branch of the sandbox.
 *
 * @return array{0: YakTask, 1: TaskRun, 2: Thread}
 */
function tasksG7Research(LocalGitSandboxManager $git, bool $hasCommit = true): array
{
    [$task, $run, $thread] = endedTurn(taskAttributes: ['mode' => TaskMode::Research, 'branch_name' => null], repositoryAttributes: ['default_branch' => 'main'], kind: TaskRunKind::Research);
    $thread->update(['branch' => null]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'branch' => null, 'sandbox_path' => $git->workspace]);
    $git->git(['checkout', 'main'], $git->workspace);

    if ($hasCommit) {
        tasksG7Commit($git, 'change.txt');
    }

    return [$task, $run, $thread];
}

it('gives a research thread with commits a yak/ branch, pushes it and opens a pull request', function () {
    [$task, $run, $thread] = tasksG7Research($this->git);

    runFinisher($run, FinishResearchTurnJob::class);

    $branch = "yak/thread-{$thread->id}";
    expect($thread->fresh()->branch)->toBe($branch)
        ->and($thread->primaryRepository->fresh()->branch)->toBe($branch)
        ->and($task->fresh()->branch_name)->toBe($branch)
        ->and($this->git->git(['rev-parse', "refs/heads/{$branch}"]))->toBe($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace));
    Queue::assertPushed(CreatePullRequestJob::class);
});

it('gives a research thread without commits no branch and opens nothing', function () {
    [$task, $run, $thread] = tasksG7Research($this->git, hasCommit: false);

    runFinisher($run, FinishResearchTurnJob::class);

    expect($thread->fresh()->branch)->toBeNull()->and($task->fresh()->branch_name)->toBeNull();
    Queue::assertNotPushed(CreatePullRequestJob::class);
});

it('shows a push that GitHub refuses, or that cannot reach GitHub, without the address of the remote', function (Closure $break, string $error) {
    [, $run, $thread] = tasksG7Research($this->git);
    $break($this->git);

    runFinisher($run, FinishResearchTurnJob::class);

    expect($thread->fresh()->unpushed_commits_error)->toContain($error)->not->toContain('missing.git')
        ->and(ThreadNoticeData::for($thread->fresh()))->toMatchArray(['kind' => 'push_failed']);
    Queue::assertNotPushed(CreatePullRequestJob::class);
})->with([
    'refused' => [fn (LocalGitSandboxManager $git) => $git->rejectPushes(), 'rejected'],
    'no GitHub' => [fn (LocalGitSandboxManager $git) => $git->git(['remote', 'set-url', 'origin', dirname($git->bare) . '/missing.git'], $git->workspace), 'Could not reach GitHub'],
]);

it('repairs the GitHub login of the sandbox and pushes when the first try cannot reach GitHub', function () {
    [, $run, $thread] = tasksG7Research($this->git);
    $this->git->git(['remote', 'set-url', 'origin', dirname($this->git->bare) . '/missing.git'], $this->git->workspace);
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
    [, $run, $thread] = tasksG7Research($this->git, hasCommit: false);
    $this->git->branch = 'fix/sign-up';
    $this->git->pushFromElsewhere('theirs.txt', 'theirs');
    $this->git->git(['fetch', 'origin'], $this->git->workspace);
    $this->git->git(['reset', '--hard', 'origin/fix/sign-up'], $this->git->workspace);
    tasksG7Commit($this->git, 'change.txt');
    $gitHub = Mockery::mock(AppService::class)->shouldIgnoreMissing();
    $gitHub->shouldReceive('findOpenPullRequestForBranch')->once()->with(Mockery::any(), Mockery::any(), 'fix/sign-up')->andReturn($openPullRequest);
    app()->instance(AppService::class, $gitHub);

    runFinisher($run, FinishResearchTurnJob::class);

    expect($this->git->git(['rev-parse', "refs/heads/yak/thread-{$thread->id}"]))->toBe($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace));
    Queue::assertPushed(CreatePullRequestJob::class, $openPullRequest === null ? 1 : 0);
})->with(['an open pull request' => [['number' => 7]], 'no open pull request' => [null]]);

it('keeps the commits of a private research thread in the sandbox until its owner publishes them', function () {
    [, $run, $thread] = tasksG7Research($this->git);
    $owner = User::factory()->create();
    $thread->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    $branch = "yak/thread-{$thread->id}";

    runFinisher($run, FinishResearchTurnJob::class);

    expect($thread->fresh()->branch)->toBeNull()
        ->and(tasksG7Branches($this->git))->toBe(['main'])
        ->and($thread->fresh()->unpushed_commits_error)->not->toBeNull()
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($thread->fresh()))->toBe('Commits are not pushed yet.');
    Queue::assertNotPushed(CreatePullRequestJob::class);

    app(OpenPullRequest::class)->open($thread->fresh(), $owner, true);

    expect($thread->fresh()->branch)->toBe($branch)
        ->and($thread->fresh()->unpushed_commits_error)->toBeNull()
        ->and($this->git->git(['rev-parse', "refs/heads/{$branch}"]))->toBe($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace));
    Queue::assertPushed(CreatePullRequestJob::class);
});

it('names the branch of an extra repository with yak/, and gives the workspace repository none', function () {
    [, , $thread] = tasksG7Research($this->git);
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    $extra = ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Changes, 'branch' => null, 'sandbox_path' => $this->git->workspace]);

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    expect($extra->fresh()->branch)->toBe("yak/thread-{$thread->id}");

    $thread->primaryRepository->update(['repo' => Repository::WORKSPACE_SLUG]);

    expect(app(EnsurePushedBranch::class)->pushPrimaryIfBehind($thread->fresh()))->toBeFalse()
        ->and($thread->fresh()->branch)->toBeNull();
});
