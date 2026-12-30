<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositorySetupStatus;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskRunOutcome;
use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRepositoryTurnJob;
use App\Jobs\AfterTurn\FinishRetryTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\Threads\CheckCommitChecksStartedJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\PullRequests\PullRequestOpening;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\UnpushedCommits;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';
require_once __DIR__ . '/../../../Support/RepositoryPublishHelpers.php';

beforeEach(function () {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 0);
});

/** @return array{0: Thread, 1: ThreadRepository} a thread with one extra repository acme/web */
function threadWithExtraRepository(array $row = [], array $thread = [], string $ciSystem = 'github_actions'): array
{
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main', 'ci_system' => $ciSystem]);
    $thread = Thread::factory()->create(['title' => 'Rename the widget', 'branch' => 'yak/rename', 'sandbox_state' => ThreadSandboxState::Running, ...$thread]);
    $web = ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web', ...$row]);

    return [$thread, $web];
}

/** The extra repository of a thread whose turn a finisher job ends. */
function extraOfEndedTurn(Thread $thread): ThreadRepository
{
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);

    return ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'branch' => 'yak/x-web']);
}

function publishExtras(Thread $thread): void
{
    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);
}

it('publishes the extra repository after a turn although the primary has no new commits', function (string $job, TaskRunKind $kind) {
    fakeAfterTurnCollaborators();
    scriptedGitSandbox();
    [, $run, $thread] = endedTurn(kind: $kind);
    $web = extraOfEndedTurn($thread);

    runFinisher($run, $job);

    expect($web->refresh())->ci_status->toBe('running')->last_pushed_sha->toBe(PUBLISHED_SHA);
})->with([
    'initial' => [FinishRunYakTurnJob::class, TaskRunKind::Initial],
    'follow-up' => [FinishFollowUpTurnJob::class, TaskRunKind::FollowUp],
    'retry' => [FinishRetryTurnJob::class, TaskRunKind::Retry],
]);

it('publishes the extra repository of a follow-up whose task an earlier turn ended', function () {
    fakeAfterTurnCollaborators();
    scriptedGitSandbox();
    [$task, $run, $thread] = endedTurn(kind: TaskRunKind::FollowUp, taskAttributes: ['status' => TaskStatus::Success]);
    $web = extraOfEndedTurn($thread);

    runFinisher($run, FinishFollowUpTurnJob::class);

    expect($web->refresh()->last_pushed_sha)->toBe(PUBLISHED_SHA)
        ->and($run->refresh()->outcome)->toBe(TaskRunOutcome::Success);
});

it('publishes the extra repository before the dirty primary fails the turn', function () {
    $shell = new class extends FakeSandboxManager
    {
        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            $result = parent::run($containerName, $command, $timeout, $asRoot, $input, $output);

            return str_contains($command, 'git status --porcelain') ? Process::result(' M a.php') : $result;
        }
    };
    $shell->setCommitCount(0);
    fakeAfterTurnCollaborators(shell: $shell);
    scriptedGitSandbox();
    [$task, $run, $thread] = endedTurn();
    $web = extraOfEndedTurn($thread);

    runFinisher($run, FinishRunYakTurnJob::class);

    expect($web->refresh()->ci_status)->toBe('running')
        ->and($task->refresh()->status)->toBe(TaskStatus::Failed);
});

it('publishes after a turn for an event on a sibling, and commits no loose files of an errored one', function (array $event, int $commits) {
    fakeAfterTurnCollaborators();
    scriptedGitSandbox(['ls-files' => 'src/Widget.php']);
    [$thread, $web] = threadWithExtraRepository(['branch' => 'yak/x-web'], ['sandbox_container' => 'yak-thread-test']);
    $task = YakTask::factory()->create(['repo' => 'acme/web', 'status' => TaskStatus::Success, 'thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'kind' => TaskRunKind::RepositoryEvent, 'turn_state' => TurnState::Completed, 'last_result_event' => $event]);

    event(new TurnCompleted($run));
    Queue::assertPushed(FinishRepositoryTurnJob::class, fn (FinishRepositoryTurnJob $job): bool => $job->taskRunId === $run->id);
    runFinisher($run, FinishRepositoryTurnJob::class);

    // What the agent committed goes out either way, so that the only copy is not left in the sandbox.
    expect(scriptedGitCommands(' commit '))->toHaveCount($commits)
        ->and(scriptedGitCommands('push origin'))->toHaveCount(1)
        ->and($web->refresh()->ci_status)->toBe('running')
        ->and($task->refresh()->status)->toBe(TaskStatus::Success);
})->with([
    'a turn that worked' => [fn () => resultEvent(), 1],
    'an errored turn' => [fn () => resultEvent('Broke', ['is_error' => true, 'subtype' => 'error_during_execution']), 0],
]);

it('pushes only the changes repository, under the branch of the thread, without secret files', function () {
    scriptedGitSandbox(['ls-files' => "src/Widget.php\n.env", 'rev-list' => '2']);
    [$thread, $web] = threadWithExtraRepository(['sandbox_path' => '/workspace/web']);
    $docs = ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs', 'sandbox_path' => '/workspace/docs']);

    publishExtras($thread);

    expect($web->refresh())->branch->toBe('yak/rename')->ci_status->toBe('running')->last_pushed_sha->toBe(PUBLISHED_SHA)
        ->and(scriptedGitCommands(' add '))->toBe(['git -C /workspace/web add -- src/Widget.php'])
        ->and(scriptedGitCommands(' push '))->toBe(['git -C /workspace/web push origin HEAD:refs/heads/yak/rename'])
        ->and(scriptedGitCommands('/workspace/docs'))->toBe([])
        ->and($docs->refresh()->branch)->toBeNull();
    Queue::assertPushedOnce(CheckCommitChecksStartedJob::class);
    Queue::assertCount(1);
});

it('keeps a manifest that links a sandbox path out of the stray work commit', function () {
    scriptedGitSandbox(['ls-files' => "composer.json\nsrc/Widget.php\n", ' diff ' => "+        \"url\": \"/home/yak/extras/lib\"\n"]);
    [$thread] = threadWithExtraRepository(['branch' => 'yak/rename-web']);

    publishExtras($thread);

    expect(scriptedGitCommands(' add '))->toBe(['git -C /home/yak/extras/web add -- src/Widget.php']);
});

it('leaves a repository without commits, or one still to be cloned, without push and state', function (array $row, array $answers) {
    scriptedGitSandbox($answers);
    [$thread, $web] = threadWithExtraRepository($row);

    publishExtras($thread);

    expect(scriptedGitCommands(' push '))->toBe([])
        ->and($web->refresh())->branch->toBeNull()->ci_status->toBeNull();

    if ($row !== []) {
        expect(scriptedGitCommands())->toBe([]);
    }
})->with([
    'nothing ahead' => [[], ['rev-list' => '0']],
    'still cloning' => [['setup_status' => RepositorySetupStatus::Cloning], []],
    'not started yet' => [['setup_status' => RepositorySetupStatus::Pending], []],
]);

it('pushes a repository whose pull request merged only when it has later commits', function (string $head, ?int $number, int $pushes) {
    scriptedGitSandbox(['rev-parse' => $head]);
    [$thread, $web] = threadWithExtraRepository(['branch' => 'yak/rename', 'pull_request_url' => 'https://github.com/acme/web/pull/9', 'pull_request_number' => 9, 'pull_request_state' => 'merged', 'pull_request_head_sha' => 'aaa']);

    publishExtras($thread);

    expect($web->refresh()->pull_request_number)->toBe($number)
        ->and(scriptedGitCommands(' push '))->toHaveCount($pushes);
})->with(['nothing new' => ['aaa', 9, 0], 'a later commit' => ['bbb', null, 1]]);

it('opens at once what has no CI to wait for, or passed CI on this very commit before', function (string $ciSystem, array $row) {
    scriptedGitSandbox();
    [$thread, $web] = threadWithExtraRepository(['branch' => 'yak/rename', ...$row], ciSystem: $ciSystem);

    publishExtras($thread);

    expect($web->refresh()->ci_status)->toBe('passing');
    Queue::assertPushed(OpenRepositoryPullRequestJob::class, fn (OpenRepositoryPullRequestJob $job): bool => $job->threadRepositoryId === $web->id);
})->with([
    'no CI system' => ['none', []],
    'passed while it waited for the owner' => ['github_actions', ['last_pushed_sha' => PUBLISHED_SHA, 'last_commit_sha' => PUBLISHED_SHA, 'ci_status' => 'passing']],
]);

it('tries a missing pull request again when the thread pushes, only for a passed commit nobody is asked about', function (?string $ciStatus, ?CoOwnerRequestStatus $judged, bool $isOpening, int $jobs) {
    scriptedGitSandbox();
    [$thread, $web] = threadWithExtraRepository(['branch' => 'yak/rename', 'last_pushed_sha' => PUBLISHED_SHA, 'ci_status' => $ciStatus]);

    if ($judged !== null) {
        CoOwnerRequest::factory()->create(['thread_repository_id' => $web->id, 'judged_commit_sha' => PUBLISHED_SHA, 'status' => $judged]);
    }

    if ($isOpening) {
        app(PullRequestOpening::class)->claim($thread);
    }

    app(UnpushedCommits::class)->push($thread);

    Queue::assertPushed(OpenRepositoryPullRequestJob::class, $jobs);
    expect(scriptedGitCommands(' push '))->toBe([]);
})->with([
    'green' => ['passing', null, false, 1],
    'red' => ['failing', null, false, 0],
    'running' => ['running', null, false, 0],
    'a co-owner was asked' => ['passing', CoOwnerRequestStatus::Pending, false, 0],
    'a co-owner asked for changes' => ['passing', CoOwnerRequestStatus::ChangesRequested, false, 0],
    'a co-owner rejected it' => ['passing', CoOwnerRequestStatus::Rejected, false, 0],
    'the question was superseded' => ['passing', CoOwnerRequestStatus::Superseded, false, 1],
    'the click that opens them is under way' => ['passing', null, true, 0],
]);

it('opens a passed repository on a publish after a turn also while the primary pull request opens', function () {
    scriptedGitSandbox();
    [$thread] = threadWithExtraRepository(['branch' => 'yak/rename', 'last_pushed_sha' => PUBLISHED_SHA, 'ci_status' => 'passing']);
    app(PullRequestOpening::class)->claim($thread);

    publishExtras($thread);

    Queue::assertPushed(OpenRepositoryPullRequestJob::class, 1);
});

it('leaves loose files alone when the thread itself pushes', function (?TaskMode $mode, ?string $error, bool $isPrivate) {
    scriptedGitSandbox(['ls-files' => 'notes.md']);
    [$thread] = threadWithExtraRepository(['branch' => 'yak/rename'], ['unpushed_commits_error' => $error, 'unpushed_commits_at' => $error === null ? null : now()]);

    if ($isPrivate) {
        $thread->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();
    }

    if ($mode !== null) {
        YakTask::factory()->create(['thread_id' => $thread->id, 'mode' => $mode]);
    }

    app(UnpushedCommits::class)->push($thread);

    expect(scriptedGitCommands('rev-list'))->toHaveCount(1)
        ->and(scriptedGitCommands('ls-files'))->toBe([])
        ->and(scriptedGitCommands(' commit '))->toBe([])
        ->and(scriptedGitCommands(' push '))->toHaveCount($isPrivate ? 0 : 1)
        ->and($thread->refresh()->unpushed_commits_error)->toBe($isPrivate ? ThreadPublishGuard::HELD_MESSAGE : null);
})->with([
    'after a turn that failed or asked' => [null, null, false],
    'retrying a failed push' => [null, 'Could not push acme/web: nope', false],
    'research, retrying a failed push' => [TaskMode::Research, 'Could not push acme/web: nope', false],
    'research held for its owner' => [TaskMode::Research, null, true],
]);

it('flags the thread when GitHub refuses the push of a repository whose setup never finished', function () {
    scriptedGitSandbox([' push ' => Process::result(errorOutput: 'remote: Internal Server Error', exitCode: 128)]);
    [$thread] = threadWithExtraRepository(['branch' => 'yak/rename', 'setup_status' => RepositorySetupStatus::Setup], ciSystem: 'none');

    publishExtras($thread);

    expect($thread->fresh())->unpushed_commits_error->toBe('Could not push acme/web: remote: Internal Server Error')->unpushed_commits_attempts->toBe(0);
});

it('records a publish that fails before the push, also over the held message of a released thread', function (?string $error) {
    scriptedGitSandbox(['ls-files' => new RuntimeException('Instance is frozen')]);
    [$thread] = threadWithExtraRepository(thread: ['unpushed_commits_error' => $error, 'unpushed_commits_attempts' => $error === null ? 0 : UnpushedCommits::SWEEP_ATTEMPTS]);

    publishExtras($thread);

    expect($thread->fresh()->unpushed_commits_error)->toBe('Could not push acme/web: Instance is frozen');
})->with(['a clean thread' => null, 'released work' => ThreadPublishGuard::HELD_MESSAGE]);

it('keeps work that waits for the owner marked held when a repository fails in the thread push', function () {
    scriptedGitSandbox(['ls-files' => new RuntimeException('Instance is frozen')]);
    [$thread] = threadWithExtraRepository(thread: ['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id, 'unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]);

    app(UnpushedCommits::class)->push($thread);

    expect($thread->fresh()->unpushed_commits_error)->toBe(ThreadPublishGuard::HELD_MESSAGE);
});

it('retries the changes repositories on every push of the thread and counts the attempt', function () {
    scriptedGitSandbox([' push ' => Process::result(errorOutput: 'fatal: unable to access GitHub', exitCode: 128)]);
    [$thread] = threadWithExtraRepository(['branch' => 'yak/rename'], ['unpushed_commits_error' => 'Could not push acme/web: timeout', 'unpushed_commits_attempts' => 2, 'unpushed_commits_at' => now()]);

    app(UnpushedCommits::class)->push($thread);

    expect($thread->fresh())->unpushed_commits_error->toBe('Could not push acme/web: fatal: unable to access GitHub')->unpushed_commits_attempts->toBe(3);
});

it('counts one attempt for a turn whose push fails after the turn and again in the thread push', function () {
    $refused = Process::result(errorOutput: 'remote: Internal Server Error', exitCode: 128);
    scriptedGitSandbox([' push ' => $refused]);
    [$thread] = threadWithExtraRepository(['branch' => 'yak/rename']);

    publishExtras($thread);
    app(UnpushedCommits::class)->push($thread);

    expect($thread->fresh())->unpushed_commits_error->toBe('Could not push acme/web: remote: Internal Server Error')->unpushed_commits_attempts->toBe(1);
});

it('pushes again after a turn when GitHub cannot be reached for a moment', function () {
    scriptedGitSandbox([' push ' => [Process::result(errorOutput: 'fatal: Could not resolve host: github.com', exitCode: 128), '']]);
    [$thread, $web] = threadWithExtraRepository(['branch' => 'yak/rename']);
    $primary = $this->mock(EnsurePushedBranch::class);
    $primary->shouldReceive('pushPrimaryIfBehind')->twice()->andReturn(false);
    Sleep::fake();

    app(UnpushedCommits::class)->pushAfterTurn($thread);

    expect($thread->fresh()->unpushed_commits_error)->toBeNull()
        ->and($web->fresh()->last_pushed_sha)->toBe(PUBLISHED_SHA);
    Sleep::assertSleptTimes(1);
});
