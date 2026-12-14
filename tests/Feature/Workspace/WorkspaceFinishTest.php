<?php

use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\ProcessCIResultJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeSandboxManager as FakeThreadSandboxManager;
use App\Services\Threads\ThreadChangeTotals;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadDiffCapture;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

/** @return array{0: YakTask, 1: TaskRun, 2: Thread} */
function endedWorkspaceTurn(?FakeSandboxManager $shell = null): array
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

it('closing works with files in the workspace: the turn ends without a branch, a push or a pull request', function () {
    Queue::fake();
    $shell = new FakeSandboxManager;
    [$task, $run] = endedWorkspaceTurn($shell);

    runFinisher($run, FinishRunYakTurnJob::class);

    expect($task->refresh()->status)->toBe(TaskStatus::Success)
        ->and($task->branch_name)->toBeNull()
        ->and(collect($shell->commands)->filter(fn ($command) => str_contains(json_encode($command), 'git push'))->all())->toBe([]);
    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('a repository joined later is published with its own branch while the workspace stays out', function () {
    Queue::fake();
    $shell = new FakeSandboxManager;
    $shell->setCommitCount(0);
    [$task, $run, $thread] = endedWorkspaceTurn($shell);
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

it('the workspace row never counts as a repository that gets a pull request', function () {
    $thread = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG]);
    $row = ThreadRepository::factory()->for($thread)->create(['repo' => Repository::WORKSPACE_SLUG, 'role' => 'primary', 'sandbox_path' => '/workspace', 'branch' => 'yak/thread-1']);

    expect($row->isWorkspace())->toBeTrue()
        ->and($row->isChangesRepo())->toBeFalse();

    $sandbox = new FakeThreadSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);

    expect(app(EnsurePushedBranch::class)->pushPrimaryIfBehind($thread))->toBeFalse();
});

it('the change totals ignore the workspace', function () {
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

it('a follow-up in the workspace ends without a branch, a push or a failure', function () {
    Queue::fake();
    $shell = new FakeSandboxManager;
    [$task, $run] = endedWorkspaceTurn($shell);
    $run->forceFill(['kind' => TaskRunKind::FollowUp])->save();

    runFinisher($run, FinishFollowUpTurnJob::class);

    expect($task->refresh()->status)->toBe(TaskStatus::Success)
        ->and(collect($shell->commands)->filter(fn ($command) => str_contains(json_encode($command), 'git push'))->all())->toBe([]);
    Queue::assertNotPushed(ProcessCIResultJob::class);
});
