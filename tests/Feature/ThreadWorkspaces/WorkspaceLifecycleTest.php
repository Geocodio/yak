<?php

use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\RunnerState;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\Middleware\EnsureRepoReady;
use App\Jobs\ProcessCIResultJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeSandboxManager as FakeThreadSandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadChangeTotals;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadDiffCapture;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

/** @return array{0: YakTask, 1: TaskRun, 2: Thread} */
function restEndedWorkspaceTurn(?FakeSandboxManager $shell = null): array
{
    config()->set('yak.channels.github.installation_id', 0);
    fakeAfterTurnCollaborators(shell: $shell);
    [$task, $run, $thread] = endedTurn(kind: TaskRunKind::Initial);
    Repository::workspace();
    $thread->forceFill(['repo' => Repository::WORKSPACE_SLUG, 'branch' => null])->save();
    $task->forceFill(['repo' => Repository::WORKSPACE_SLUG, 'branch_name' => null])->save();
    ThreadRepository::factory()->for($thread)->create(['repo' => Repository::WORKSPACE_SLUG, 'role' => 'primary', 'sandbox_path' => '/workspace']);

    return [$task, $run, $thread];
}

it('ends a turn with files in the workspace without a branch, a push or a pull request', function () {
    Queue::fake();
    $shell = new FakeSandboxManager;
    [$task, $run] = restEndedWorkspaceTurn($shell);

    runFinisher($run, FinishRunYakTurnJob::class);

    expect($task->refresh()->status)->toBe(TaskStatus::Success)
        ->and($task->branch_name)->toBeNull()
        ->and(collect($shell->commands)->filter(fn ($command) => str_contains(json_encode($command), 'git push'))->all())->toBe([]);
    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('publishes a repository joined later with its own branch while the workspace stays out', function () {
    Queue::fake();
    $shell = new FakeSandboxManager;
    $shell->setCommitCount(0);
    [$task, $run, $thread] = restEndedWorkspaceTurn($shell);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    $web = ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web', 'branch' => 'yak/x-web']);
    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result('1'));
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result('0123456789abcdef0123456789abcdef01234567'));

    runFinisher($run, FinishRunYakTurnJob::class);

    expect($web->refresh()->ci_status)->toBe('running')
        ->and($task->refresh()->status)->toBe(TaskStatus::Success);
});

it('never counts the workspace row as a repository that gets a pull request', function () {
    $thread = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG]);
    $row = ThreadRepository::factory()->for($thread)->create(['repo' => Repository::WORKSPACE_SLUG, 'role' => 'primary', 'sandbox_path' => '/workspace', 'branch' => 'yak/thread-1']);

    expect($row->isWorkspace())->toBeTrue()
        ->and($row->isChangesRepo())->toBeFalse();

    $sandbox = new FakeThreadSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);

    expect(app(EnsurePushedBranch::class)->pushPrimaryIfBehind($thread))->toBeFalse();
});

it('leaves the workspace out of the change totals', function () {
    $sandbox = new FakeThreadSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    $thread = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG]);

    $diff = app(ThreadDiffCapture::class)->capture($thread);

    expect($diff)->not->toBeNull()
        ->and($diff->files_count)->toBe(0)
        ->and($diff->additions)->toBe(0)
        ->and(collect($sandbox->calls)->filter(fn ($call) => str_contains(json_encode($call['arguments']), 'rev-parse'))->all())->toBe([]);
    expect(ThreadChangeTotals::forThread($thread))->toBe(['additions' => 0, 'deletions' => 0, 'changedFiles' => 0]);
});

it('closes a thread whose files are only in the workspace', function () {
    $sandbox = new FakeThreadSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    Repository::workspace();
    $thread = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG, 'branch' => null, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-ws']);
    ThreadRepository::factory()->for($thread)->create(['repo' => Repository::WORKSPACE_SLUG, 'role' => 'primary', 'sandbox_path' => '/workspace']);

    app(ThreadCloser::class)->close($thread, 'manual');

    expect($thread->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($thread->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and(collect($sandbox->calls)->filter(fn ($call) => str_contains(json_encode($call['arguments']), 'push'))->all())->toBe([]);
});

it('ends a follow-up in the workspace without a branch, a push or a failure', function () {
    Queue::fake();
    $shell = new FakeSandboxManager;
    [$task, $run] = restEndedWorkspaceTurn($shell);
    $run->forceFill(['kind' => TaskRunKind::FollowUp])->save();

    runFinisher($run, FinishFollowUpTurnJob::class);

    expect($task->refresh()->status)->toBe(TaskStatus::Success)
        ->and(collect($shell->commands)->filter(fn ($command) => str_contains(json_encode($command), 'git push'))->all())->toBe([]);
    Queue::assertNotPushed(ProcessCIResultJob::class);
});

function restEmptyWorkspaceThread(array $attributes = []): Thread
{
    Repository::workspace();

    return Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG, 'branch' => null, ...$attributes]);
}

it('builds the sandbox from the base template with an empty git folder', function () {
    Process::fake(['*' => Process::result()]);
    $thread = restEmptyWorkspaceThread();

    $manager = new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class));
    $manager->create($thread);
    $manager->start($thread);

    Process::assertRan(fn ($p) => is_array($p->command) && $p->command[0] === 'incus' && $p->command[1] === 'copy' && $p->command[2] === config('yak.sandbox.base_template', 'yak-base') && $p->command[3] === "yak-thread-{$thread->id}");
    Process::assertRan(fn ($p) => is_array($p->command) && in_array('mkdir -p "$1" && chown 1001 "$1"', $p->command, true));
    Process::assertRan(fn ($p) => is_array($p->command) && array_slice($p->command, -3) === ['git', 'init', '--quiet']);
});

it('gives a repository thread no empty git folder', function () {
    Process::fake(['*' => Process::result()]);
    $thread = Thread::factory()->create();

    (new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class)))->start($thread);

    Process::assertNotRan(fn ($p) => is_array($p->command) && in_array('init', $p->command, true));
});

it('never waits for a template, a setup task or a snapshot', function () {
    $repository = Repository::workspace();
    $repository->forceFill(['sandbox_snapshot' => null, 'setup_status' => 'pending'])->save();

    expect(app(RepositoryTemplateDrift::class)->mustWait($repository))->toBeFalse();

    $task = YakTask::factory()->create(['repo' => Repository::WORKSPACE_SLUG, 'thread_id' => restEmptyWorkspaceThread()->id]);
    $job = new class($task)
    {
        public bool $ran = false;

        public function __construct(public YakTask $task) {}
    };

    (new EnsureRepoReady)->handle($job, function ($job): void {
        $job->ran = true;
    });

    expect($job->ran)->toBeTrue()
        ->and(Repository::workspace()->setup_status)->toBe('pending');
});

it('skips the branch, push, pull request, preview, dataset and GitHub token steps', function () {
    Http::fake();
    config()->set('yak.channels.github.installation_id', 123);
    $sandbox = new FakeThreadSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $thread = restEmptyWorkspaceThread(['sandbox_state' => ThreadSandboxState::Destroyed, 'runner_state' => RunnerState::None]);

    app(ThreadGitHubCredentials::class)->install($thread);

    expect(collect($sandbox->calls)->where('operation', 'exec')->all())->toBe([]);
    Http::assertNothingSent();

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue();

    $steps = $thread->restoreSteps()->get()->mapWithKeys(fn ($step) => [$step->step->value => $step->status])->all();
    expect($steps[RestoreStepName::CheckoutBranch->value])->toBe(RestoreStepStatus::Skipped)
        ->and($steps[RestoreStepName::SetUpExtraRepositories->value])->toBe(RestoreStepStatus::Skipped);
    Http::assertNothingSent();
});
