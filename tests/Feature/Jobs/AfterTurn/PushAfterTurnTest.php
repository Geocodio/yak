<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\RepositoryRole;
use App\Enums\TaskRunKind;
use App\Exceptions\SandboxCommandFailed;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\CreatePullRequestJob;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\UnpushedCommits;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\LocalGitSandboxManager;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
    fakeAfterTurnCollaborators()['shell']->setCommitCount(0);
    $this->tempDir = sys_get_temp_dir() . '/yak-push-' . uniqid();
    $this->git = turnsGitRepository($this->tempDir);
    app()->instance(SandboxManager::class, $this->git);

    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('ensureFresh', 'expire');
    app()->instance(ThreadGitHubCredentials::class, $credentials);
});

afterEach(function () {
    File::deleteDirectory($this->tempDir);
});

/** A copy of a repository that is built once for each process: building one runs eight git commands. */
function turnsGitRepository(string $directory): LocalGitSandboxManager
{
    static $template = null;

    if ($template === null) {
        $template = sys_get_temp_dir() . '/yak-push-template-' . uniqid();
        mkdir($template);
        LocalGitSandboxManager::withRepository($template);
        register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($template)));
    }

    Process::run(['cp', '-a', $template, $directory])->throw();
    $git = new LocalGitSandboxManager;
    $git->bare = "{$directory}/origin.git";
    $git->workspace = "{$directory}/workspace";
    $git->git(['remote', 'set-url', 'origin', $git->bare], $git->workspace);

    return $git;
}

function turnsCommit(LocalGitSandboxManager $git): void
{
    file_put_contents("{$git->workspace}/change.txt", "change\n");
    $git->git(['add', '-A'], $git->workspace);
    $git->git(['-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', 'commit', '-m', 'Add change.txt'], $git->workspace);
}

function turnsAttachWorkspace(LocalGitSandboxManager $git, Thread $thread): ThreadRepository
{
    $thread->update(['branch' => $git->branch]);

    return ThreadRepository::factory()->create([
        'thread_id' => $thread->id, 'repo' => $thread->repo, 'role' => RepositoryRole::Primary, 'branch' => $git->branch, 'sandbox_path' => $git->workspace,
    ]);
}

it('pushes the commits of a turn that answered a question and marks CI as running once', function () {
    [$task, $run, $thread] = endedTurn(kind: TaskRunKind::FollowUp);
    $task->recordClarificationRound([sampleQuestion('scope')], 'Summary');
    $task->recordClarificationAnswers([], 'Use the staging bucket', 'Ada');
    $primary = turnsAttachWorkspace($this->git, $thread);
    $primary->forceFill(['ci_status' => 'passing', 'ci_checks' => [['name' => 'tests', 'state' => 'passing']]])->save();
    turnsCommit($this->git);
    expect($this->git->git(['branch', '--list', $this->git->branch]))->toBe('');

    runFinisher($run, FinishFollowUpTurnJob::class);

    $head = $this->git->git(['rev-parse', 'HEAD'], $this->git->workspace);
    expect($this->git->git(['rev-parse', "refs/heads/{$this->git->branch}"]))->toBe($head)
        ->and($primary->fresh())->ci_status->toBe('running')->ci_checks->toBeNull()->last_pushed_sha->toBe($head);

    $primary->fresh()->recordChecks('passing');
    app(UnpushedCommits::class)->push($thread->fresh());

    expect($primary->fresh()->ci_status)->toBe('passing');
});

it('does not overwrite work a person pushed to the branch', function () {
    $this->git->pushFromElsewhere('theirs.txt', 'theirs');
    $remoteHead = $this->git->git(['rev-parse', "refs/heads/{$this->git->branch}"]);
    [, , $thread] = endedTurn();
    turnsAttachWorkspace($this->git, $thread);
    turnsCommit($this->git);

    expect(app(EnsurePushedBranch::class)->pushPrimaryIfBehind($thread))->toBeFalse()
        ->and($this->git->git(['rev-parse', "refs/heads/{$this->git->branch}"]))->toBe($remoteHead);
});

it('pushes an unpushed thread branch before opening the pull request', function () {
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('ensureAwake')->andReturn(SandboxWake::ready());
    app()->instance(ThreadSandbox::class, $sandbox);
    [$task, , $thread] = endedTurn();
    turnsAttachWorkspace($this->git, $thread);
    $task->update(['branch_name' => $this->git->branch]);
    turnsCommit($this->git);

    expect(app(OpenPullRequest::class)->open($thread, User::factory()->create(), true))->toBe('opening')
        ->and($this->git->git(['rev-parse', "refs/heads/{$this->git->branch}"]))->toBe($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace));
    Queue::assertPushed(CreatePullRequestJob::class);
});

it('never pushes the default branch of the repository', function () {
    [, , $thread] = endedTurn(repositoryAttributes: ['default_branch' => 'main']);
    $this->git->git(['checkout', 'main'], $this->git->workspace);
    $this->git->branch = 'main';
    turnsAttachWorkspace($this->git, $thread);
    turnsCommit($this->git);
    $remoteHead = $this->git->git(['rev-parse', 'refs/heads/main']);

    expect(app(EnsurePushedBranch::class)->pushPrimaryIfBehind($thread))->toBeFalse()
        ->and($this->git->git(['rev-parse', 'refs/heads/main']))->toBe($remoteHead);
});

it('does not push a branch that has no commits beyond the default branch', function () {
    [, , $thread] = endedTurn(repositoryAttributes: ['default_branch' => 'main']);
    turnsAttachWorkspace($this->git, $thread);

    expect(app(EnsurePushedBranch::class)->pushPrimaryIfBehind($thread))->toBeFalse()
        ->and($this->git->git(['branch', '--list', $this->git->branch]))->toBe('');
});

it('flags the thread when the push after a turn fails, and clears the flag once a push works', function () {
    [, $run, $thread] = endedTurn(kind: TaskRunKind::FollowUp);
    $push = Mockery::mock(EnsurePushedBranch::class);
    $push->shouldReceive('pushPrimaryIfBehind')->twice()->andReturnUsing(
        fn () => throw new SandboxCommandFailed('WIP push failed (exit 128): Instance is frozen', 128),
        fn () => true,
    );
    app()->instance(EnsurePushedBranch::class, $push);

    runFinisher($run, FinishFollowUpTurnJob::class);

    expect($thread->fresh())->unpushed_commits_error->toContain('Instance is frozen')->unpushed_commits_attempts->toBe(1);

    app(UnpushedCommits::class)->push($thread->fresh());

    expect($thread->fresh())->unpushed_commits_error->toBeNull()->unpushed_commits_attempts->toBe(0);
});

it('waits and tries again when GitHub cannot be reached for a moment', function (string $subcommand) {
    [, $run, $thread] = endedTurn(kind: TaskRunKind::FollowUp);
    turnsAttachWorkspace($this->git, $thread);
    turnsCommit($this->git);
    $this->git->failNetwork($subcommand, times: 2);

    runFinisher($run, FinishFollowUpTurnJob::class);

    expect($thread->fresh()->unpushed_commits_error)->toBeNull()
        ->and($this->git->git(['rev-parse', "refs/heads/{$this->git->branch}"]))->toBe($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace));
    Sleep::assertSleptTimes(2);
})->with(['ls-remote', 'push']);

it('flags the thread after three tries, and gives every turn its own retries by the sweep', function () {
    [, $run, $thread] = endedTurn(kind: TaskRunKind::FollowUp);
    turnsAttachWorkspace($this->git, $thread);
    $thread->update(['unpushed_commits_error' => 'Could not reach GitHub', 'unpushed_commits_attempts' => UnpushedCommits::SWEEP_ATTEMPTS, 'unpushed_commits_at' => now()->subHour()]);
    turnsCommit($this->git);
    $this->git->failNetwork('ls-remote');

    runFinisher($run, FinishFollowUpTurnJob::class);

    expect($thread->fresh())->unpushed_commits_error->toContain('Could not resolve host')->unpushed_commits_attempts->toBe(1);
    Sleep::assertSleptTimes(2);
});

it('does not wait for the network in the sweep, which pushes one thread after another', function () {
    [, , $thread] = endedTurn(kind: TaskRunKind::FollowUp);
    turnsAttachWorkspace($this->git, $thread);
    $thread->update(['unpushed_commits_error' => 'Could not reach GitHub', 'unpushed_commits_attempts' => 1, 'unpushed_commits_at' => now()->subHour()]);
    turnsCommit($this->git);
    $this->git->failNetwork('ls-remote');

    app(UnpushedCommits::class)->push($thread->fresh());

    expect($thread->fresh())->unpushed_commits_error->toContain('Could not resolve host')->unpushed_commits_attempts->toBe(2);
    Sleep::assertNeverSlept();
});
