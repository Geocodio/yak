<?php

use App\Enums\QueuePauseReason;
use App\Enums\StackThreadMessageKind;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\StartChildThreadJob;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackMessenger;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadShell;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
});

/**
 * A main thread with one sub-thread that has its own pull request branch and an ended first turn.
 *
 * @return array{task: YakTask, run: TaskRun, child: Thread, parent: Thread, asker: User}
 */
function stackLifeRetryFamily(string $ci = 'none'): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'stop', 'interrupt')->andReturnNull()->byDefault();
    $fakes['sandbox']->shouldReceive('destroy')->byDefault();
    app()->bind(ThreadShell::class, fn () => new FakeSandboxManager);
    $asker = User::factory()->create(['name' => 'Test Person']);
    [$task, $run, $child] = endedTurn(false, ['source' => 'stack', 'branch_name' => 'yak/plan/docs', 'started_by_user_id' => $asker->id], ['ci_system' => $ci], TaskRunKind::Initial, TurnState::Failed);
    $account = ClaudeAccount::factory()->create();
    $parent = Thread::factory()->create(['repo' => 'acme/app', 'claude_account_id' => $account->id]);
    YakTask::factory()->create(['thread_id' => $parent->id, 'started_by_user_id' => $asker->id]);
    $child->update(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'opens_pull_request' => true, 'branch' => 'yak/plan/docs', 'claude_account_id' => $account->id, 'name' => 'docs', 'brief' => 'Write the docs']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo, 'branch' => 'yak/plan/docs']);

    return ['task' => $task, 'run' => $run, 'child' => $child->refresh(), 'parent' => $parent, 'asker' => $asker];
}

function stackLifeLastRun(Thread $thread): TaskRun
{
    return TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
}

/** Ends a turn the way the runner does, sends its event and runs the finisher that the event queued. */
function stackLifeComplete(TaskRun $run): void
{
    Thread::query()->whereKey($run->thread_id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run->forceFill(['turn_state' => TurnState::Completed, 'last_result_event' => resultEvent('The docs are written')])->save();
    event(new TurnCompleted($run->refresh()));
    Queue::pushed(FinishRunYakTurnJob::class, fn (FinishRunYakTurnJob $job): bool => $job->taskRunId === $run->id)->each(fn () => runFinisher($run));
}

it('runs a failed sub-thread again by itself and goes on to its pull request, whichever job runs first', function (bool $finisherFirst) {
    ['task' => $task, 'run' => $run, 'child' => $child, 'asker' => $asker] = stackLifeRetryFamily();
    $steps = [fn () => runFinisher($run), fn () => app(ChildOutcomeRecorder::class)->recordFailed($child, $run)];

    foreach ($finisherFirst ? $steps : array_reverse($steps) as $step) {
        $step();
    }

    $second = stackLifeLastRun($child);
    // The new try works for the person who asked, and shows no message of theirs.
    $prompt = ThreadTurnMessage::query()->where('task_run_id', $second->id)->where('kind', TurnMessageKind::Prompt)->sole();
    expect($second->id)->not->toBe($run->id)
        ->and($prompt->author_user_id)->toBe($asker->id)
        ->and($prompt->source)->toBe('stack')
        ->and($prompt->text)->toBe('');

    stackLifeComplete($second);

    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->task->id === $task->id && $job->passed);
    expect($task->fresh()->status)->toBe(TaskStatus::Running);
})->with(['finisher first' => true, 'retry first' => false]);

it('waits for CI after the new try, whatever the finisher of the failed turn says late', function () {
    ['task' => $task, 'run' => $run, 'child' => $child] = stackLifeRetryFamily('github_actions');
    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);
    stackLifeComplete(stackLifeLastRun($child));

    runFinisher($run);
    (new FinishRunYakTurnJob($run->id))->failed(new RuntimeException('The worker stopped'));

    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
});

it('runs a waiting message after the new try, not instead of it', function () {
    ['task' => $task, 'run' => $run, 'child' => $child] = stackLifeRetryFamily();
    $other = User::factory()->create(['name' => 'Second Person']);
    $waiting = PendingSteeringMessage::queueFor($task, 'One more thing', 'thread', authorName: $other->name, authorUserId: $other->id);
    $child->forceFill(['queue_paused_reason' => QueuePauseReason::Failed, 'queue_paused_at' => now()])->save();

    app(ChildOutcomeRecorder::class)->recordFailed($child->refresh(), $run);

    $second = stackLifeLastRun($child);
    expect($second->prompt)->toContain('Run the work of this sub-thread again')->not->toContain('One more thing')
        ->and($waiting->fresh())->not->toBeNull()
        ->and(StackThreadMessage::query()->where('kind', StackThreadMessageKind::Failure)->exists())->toBeFalse();

    stackLifeComplete($second);

    expect(stackLifeLastRun($child)->prompt)->toContain('One more thing');
});

it('tells the main thread about the failure when the new try cannot start', function () {
    ['run' => $run, 'child' => $child, 'parent' => $parent] = stackLifeRetryFamily();
    Thread::query()->whereKey($child->id)->update(['lock_holder' => ThreadLockHolder::Sandbox]);

    app(ChildOutcomeRecorder::class)->recordFailed($child->refresh(), $run);

    expect(stackLifeLastRun($child)->id)->toBe($run->id)
        ->and(StackThreadMessage::query()->where('kind', StackThreadMessageKind::Failure)->where('to_thread_id', $parent->id)->count())->toBe(1);
});

it('keeps messages to a sub-thread that waits for a place in the queue until its brief ran', function () {
    ['task' => $task, 'child' => $child, 'parent' => $parent, 'asker' => $asker] = stackLifeRetryFamily();
    TaskRun::query()->where('thread_id', $child->id)->delete();
    $child->forceFill(['queued_for_slot_at' => now(), 'sandbox_state' => ThreadSandboxState::None, 'sandbox_container' => null])->save();

    app(StackMessenger::class)->deliver($child, 'Also add a changelog entry.', $parent, $asker);
    PendingSteeringMessage::queueFor($task, 'One more thing', 'thread', authorName: $asker->name, authorUserId: $asker->id);
    app(QueuedMessageRunner::class)->startNext($child);

    expect(TaskRun::query()->where('thread_id', $child->id)->exists())->toBeFalse()
        ->and(PendingSteeringMessage::query()->count())->toBe(2);
});

it('starts a sub-thread that never started with its new brief when a person runs it again', function () {
    ['child' => $child, 'asker' => $asker] = stackLifeRetryFamily();
    TaskRun::query()->where('thread_id', $child->id)->delete();
    (new StartChildThreadJob($child->id))->failed(new RuntimeException('Could not build the sandbox'));

    app(StackActions::class)->rerun($child->fresh(), $asker, 'Write the docs for the export', isPersonRequest: true);

    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job): bool => $job->childThreadId === $child->id);
    expect($child->fresh()->brief)->toBe('Write the docs for the export')
        ->and(PendingSteeringMessage::query()->count())->toBe(0)
        ->and(TaskRun::query()->where('thread_id', $child->id)->exists())->toBeFalse();
});
