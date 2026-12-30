<?php

use App\Enums\RepositoryRole;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\ChildSandboxProvisioner;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->parent = Thread::factory()->create(['repo' => 'acme/widgets', 'branch' => 'yak/parent', 'sandbox_container' => 'yak-thread-parent', 'sandbox_state' => ThreadSandboxState::Running]);
});

function fanOutSandboxChild(Thread $parent, string $repo, array $attributes = []): Thread
{
    $child = Thread::factory()->child($parent)->create(['repo' => $repo, 'kind' => ThreadKind::Implement, 'branch' => 'yak/yak/parent/site', 'sandbox_container' => null, 'sandbox_state' => ThreadSandboxState::None, ...$attributes]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $repo, 'role' => RepositoryRole::Primary, 'sandbox_path' => '/workspace', 'branch' => $child->branch]);

    return $child;
}

/** @return array{YakTask, TaskRun} */
function finishedFanOutRun(Thread $child, TurnState $state, ?string $pullRequestUrl): array
{
    $task = YakTask::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo, 'pr_url' => $pullRequestUrl]);
    $run = TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'turn_state' => $state, 'last_result_event' => ['result' => 'Updated the copy.']]);

    return [$task, $run];
}

it('builds a sub-thread of another repository from its own template and checks out its branch', function () {
    $child = fanOutSandboxChild($this->parent, 'acme/website');

    app(ChildSandboxProvisioner::class)->provision($child);

    $calls = collect(app(SandboxManager::class)->calls);
    expect($calls->where('threadId', $this->parent->id)->all())->toBe([])
        ->and($calls->pluck('operation')->all())->toContain('create', 'start')
        ->and($calls->where('operation', 'copyFrom')->all())->toBe([])
        ->and($calls->where('operation', 'exec')->pluck('arguments.command')->contains(['git', 'checkout', '-B', 'yak/yak/parent/site']))->toBeTrue()
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('copies the sandbox of the parent for a sub-thread of the same repository', function () {
    $child = fanOutSandboxChild($this->parent, 'acme/widgets');

    app(ChildSandboxProvisioner::class)->provision($child);

    $copy = collect(app(SandboxManager::class)->calls)->where('operation', 'copyFrom')->sole();
    expect($copy['threadId'])->toBe($child->id)
        ->and($copy['arguments'])->toBe(['sourceThreadId' => $this->parent->id]);
});

it('reports the pull request of a sub-thread of another repository instead of a branch to merge', function () {
    $child = fanOutSandboxChild($this->parent, 'acme/website', ['sandbox_container' => 'yak-thread-child', 'sandbox_state' => ThreadSandboxState::Running]);
    [, $run] = finishedFanOutRun($child, TurnState::Completed, 'https://github.com/acme/website/pull/9');
    foreach ([" M a.php\n", "1\n", '', '', '', "abc123\n"] as $output) {
        app(SandboxManager::class)->queueExecResult(Process::result($output));
    }

    app(ChildOutcomeRecorder::class)->recordFinished($child, $run);

    $message = StackThreadMessage::query()->sole();
    expect($message->kind)->toBe(StackThreadMessageKind::Result)
        ->and($message->branch)->toBeNull()
        ->and($message->text)->toContain('Updated the copy.')
        ->toContain('https://github.com/acme/website/pull/9')
        ->toContain('Do not merge it into your branch');
});

it('never asks the main thread to merge the branch of a part that has its own pull request', function (TurnState $state) {
    $part = fanOutSandboxChild($this->parent, 'acme/widgets', ['opens_pull_request' => true, 'failure_retries' => 2, 'sandbox_container' => 'yak-thread-part', 'sandbox_state' => ThreadSandboxState::Running]);
    [, $run] = finishedFanOutRun($part, $state, 'https://github.com/acme/widgets/pull/4');
    foreach ([" M a.php\n", "1\n", '', '', '', "abc123\n"] as $output) {
        app(SandboxManager::class)->queueExecResult(Process::result($output));
    }

    $state === TurnState::Completed
        ? app(ChildOutcomeRecorder::class)->recordFinished($part, $run)
        : app(ChildOutcomeRecorder::class)->recordFailed($part, $run);

    expect(StackThreadMessage::query()->sole()->branch)->toBeNull();
})->with(['finished' => TurnState::Completed, 'failed' => TurnState::Failed]);

it('says nothing about a pull request for research in another repository', function () {
    $research = fanOutSandboxChild($this->parent, 'acme/website', ['kind' => ThreadKind::Research, 'branch' => null]);
    [, $run] = finishedFanOutRun($research, TurnState::Completed, null);

    app(ChildOutcomeRecorder::class)->recordFinished($research, $run);

    expect(StackThreadMessage::query()->sole()->text)->toBe('Updated the copy.');
});
