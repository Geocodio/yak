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
use App\Events\TurnFailed;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\CreatePullRequestJob;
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
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadShell;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

/**
 * A main thread with one sub-thread that has its own pull request branch and an ended first turn.
 *
 * @param  array<string, mixed>  $repository
 * @return array{task: YakTask, run: TaskRun, child: Thread, parent: Thread, asker: User, shell: FakeSandboxManager, sandbox: MockInterface}
 */
function retryFamily(TurnState $state = TurnState::Failed, array $repository = ['ci_system' => 'none']): array
{
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'stop', 'interrupt')->andReturnNull()->byDefault();
    $fakes['sandbox']->shouldReceive('destroy')->byDefault();
    $shell = new FakeSandboxManager;
    app()->bind(ThreadShell::class, fn () => $shell);
    $asker = User::factory()->create(['name' => 'Priya Shah']);
    [$task, $run, $child] = endedTurn($state === TurnState::Failed ? false : [], ['source' => 'stack', 'branch_name' => 'yak/plan/docs', 'started_by_user_id' => $asker->id], $repository, TaskRunKind::Initial, $state);
    $account = ClaudeAccount::factory()->create();
    $parent = Thread::factory()->create(['repo' => 'acme/app', 'claude_account_id' => $account->id]);
    YakTask::factory()->create(['thread_id' => $parent->id, 'started_by_user_id' => $asker->id]);
    $child->update(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'opens_pull_request' => true, 'branch' => 'yak/plan/docs', 'claude_account_id' => $account->id, 'model' => 'sonnet', 'name' => 'docs', 'brief' => 'Write the docs']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo, 'role' => 'primary', 'branch' => 'yak/plan/docs']);

    return ['task' => $task, 'run' => $run, 'child' => $child->refresh(), 'parent' => $parent, 'asker' => $asker, 'shell' => $shell, 'sandbox' => $fakes['sandbox']];
}

function lastRunOfChild(Thread $thread): TaskRun
{
    return TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
}

/** Ends a turn the way the runner does: the thread is free again and the run carries its result. */
function endRunOf(TaskRun $run, TurnState $state, ?array $result = null): TaskRun
{
    Thread::query()->whereKey($run->thread_id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run->forceFill(['turn_state' => $state, 'last_result_event' => $result])->save();

    return $run->refresh();
}

/** The event of a turn's end, then the finisher it queued. */
function announceEnd(TaskRun $run): void
{
    event($run->turn_state === TurnState::Completed ? new TurnCompleted($run) : new TurnFailed($run));
    Queue::pushed(FinishRunYakTurnJob::class, fn (FinishRunYakTurnJob $job): bool => $job->taskRunId === $run->id)->each(fn (FinishRunYakTurnJob $job) => runFinisher($run));
}

function addWaitingMessage(YakTask $task, User $author): PendingSteeringMessage
{
    return PendingSteeringMessage::queueFor($task, 'One more thing', 'thread', authorName: $author->name, authorUserId: $author->id);
}

it('a sub-thread that failed and started again goes on to its pull request, whichever job runs first', function (bool $finisherFirst) {
    ['task' => $task, 'run' => $run, 'child' => $child] = retryFamily();
    $steps = [fn () => runFinisher($run), fn () => app(ChildOutcomeRecorder::class)->recordFailed($child, $run)];

    foreach ($finisherFirst ? $steps : array_reverse($steps) as $step) {
        $step();
    }

    $second = lastRunOfChild($child);
    expect($second->id)->not->toBe($run->id);

    endRunOf($second, TurnState::Completed, resultEvent('The docs are written'));
    announceEnd($second);

    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->task->is($task) && $job->passed);
    expect($task->fresh()->status)->toBe(TaskStatus::Running);
})->with(['finisher first' => true, 'retry first' => false]);

it('the retry waits for CI like a first run', function () {
    ['task' => $task, 'run' => $run, 'child' => $child] = retryFamily(repository: ['ci_system' => 'github_actions']);
    runFinisher($run);
    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);

    announceEnd(endRunOf(lastRunOfChild($child), TurnState::Completed, resultEvent('The docs are written')));

    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
});

it('the late finisher of the failed turn leaves the task of the next turn alone', function () {
    ['task' => $task, 'run' => $run, 'child' => $child] = retryFamily(repository: ['ci_system' => 'github_actions']);
    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);
    announceEnd(endRunOf(lastRunOfChild($child), TurnState::Completed, resultEvent('The docs are written')));

    runFinisher($run);
    (new FinishRunYakTurnJob($run->id))->failed(new RuntimeException('The worker stopped'));

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
});

it('a later message that finishes failed work opens the pull request', function () {
    ['task' => $task, 'run' => $run, 'child' => $child, 'asker' => $asker] = retryFamily();
    $child->forceFill(['failure_retries' => 2])->save();
    runFinisher($run);
    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);
    expect($task->fresh()->status)->toBe(TaskStatus::Failed);

    app(StackMessenger::class)->deliver($child->refresh(), 'Use the other template.', $child->rootThread(), $asker);
    $second = endRunOf(lastRunOfChild($child), TurnState::Completed, resultEvent('Done now'));
    expect($second->id)->not->toBe($run->id);
    $this->mock(EnsurePushedBranch::class, function ($mock) {
        $mock->shouldReceive('pushPrimaryIfBehind')->andReturnTrue();
        $mock->shouldReceive('primaryHasCommitsAhead')->andReturnTrue();
    });
    runFinisher($second, FinishFollowUpTurnJob::class);

    Queue::assertPushed(CreatePullRequestJob::class, fn (CreatePullRequestJob $job): bool => $job->task->is($task));
});

it('a later message in a private family opens the pull request only after the owner confirmed on the main thread', function (bool $isConfirmed) {
    ['task' => $task, 'run' => $run, 'child' => $child, 'parent' => $parent, 'asker' => $asker] = retryFamily();
    $parent->update(['visibility' => 'private', 'owner_user_id' => $asker->id, 'publish_acknowledged_at' => $isConfirmed ? now() : null]);
    $task->update(['status' => TaskStatus::Success]);
    endRunOf($run, TurnState::Completed, resultEvent('Wrote the docs'));

    app(StackMessenger::class)->deliver($child->refresh(), 'Use the other template.', $child->rootThread(), $asker);
    $second = endRunOf(lastRunOfChild($child), TurnState::Completed, resultEvent('Done now'));
    expect($second->id)->not->toBe($run->id);
    $this->mock(EnsurePushedBranch::class, function ($mock) {
        $mock->shouldReceive('pushPrimaryIfBehind')->andReturnTrue();
        $mock->shouldReceive('primaryHasCommitsAhead')->andReturnTrue();
    });
    runFinisher($second, FinishFollowUpTurnJob::class);

    Queue::assertPushed(CreatePullRequestJob::class, $isConfirmed ? 1 : 0);
})->with(['confirmed' => true, 'not confirmed' => false]);

it('a message that waits does not stop the retry and runs after it', function () {
    ['task' => $task, 'run' => $run, 'child' => $child] = retryFamily();
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $waiting = addWaitingMessage($task, $jane);
    $child->forceFill(['queue_paused_reason' => QueuePauseReason::Failed, 'queue_paused_at' => now()])->save();

    app(ChildOutcomeRecorder::class)->recordFailed($child->refresh(), $run);

    $second = lastRunOfChild($child);
    expect($second->id)->not->toBe($run->id)
        ->and($second->prompt)->toContain('Run the work of this sub-thread again')->not->toContain('One more thing')
        ->and($waiting->fresh())->not->toBeNull()
        ->and(StackThreadMessage::query()->where('kind', StackThreadMessageKind::Failure)->exists())->toBeFalse();

    announceEnd(endRunOf($second, TurnState::Completed, resultEvent('The docs are written')));

    expect(lastRunOfChild($child)->prompt)->toContain('One more thing');
});

it('a retry that could not start is told as a failure', function () {
    ['run' => $run, 'child' => $child, 'parent' => $parent] = retryFamily();
    Thread::query()->whereKey($child->id)->update(['lock_holder' => ThreadLockHolder::Sandbox]);

    app(ChildOutcomeRecorder::class)->recordFailed($child->refresh(), $run);

    expect(lastRunOfChild($child)->id)->toBe($run->id)
        ->and(StackThreadMessage::query()->where('kind', StackThreadMessageKind::Failure)->where('to_thread_id', $parent->id)->count())->toBe(1);
});

it('an automatic retry works for the person who asked and shows no message of theirs', function () {
    ['run' => $run, 'child' => $child, 'asker' => $asker] = retryFamily();

    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);

    $prompt = ThreadTurnMessage::query()->where('task_run_id', lastRunOfChild($child)->id)->where('kind', TurnMessageKind::Prompt)->sole();
    expect($prompt->author_user_id)->toBe($asker->id)
        ->and($prompt->source)->toBe('stack')
        ->and($prompt->text)->toBe('');
});

it('run again on a sub-thread that never started starts it with its whole brief', function () {
    ['child' => $child, 'asker' => $asker] = retryFamily();
    TaskRun::query()->where('thread_id', $child->id)->delete();
    (new StartChildThreadJob($child->id))->failed(new RuntimeException('Could not build the sandbox'));

    app(StackActions::class)->rerun($child->fresh(), $asker, 'Write the docs for the export', isPersonRequest: true);

    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job): bool => $job->childThreadId === $child->id);
    expect($child->fresh()->brief)->toBe('Write the docs for the export')
        ->and(PendingSteeringMessage::query()->count())->toBe(0)
        ->and(TaskRun::query()->where('thread_id', $child->id)->exists())->toBeFalse();
});

it('a message to a sub-thread that waits for a place stays in the queue until its brief ran', function () {
    ['task' => $task, 'child' => $child, 'parent' => $parent, 'asker' => $asker] = retryFamily();
    TaskRun::query()->where('thread_id', $child->id)->delete();
    $child->forceFill(['queued_for_slot_at' => now(), 'sandbox_state' => ThreadSandboxState::None, 'sandbox_container' => null])->save();

    app(StackMessenger::class)->deliver($child, 'Also add a changelog entry.', $parent, $asker);
    addWaitingMessage($task, $asker);
    app(QueuedMessageRunner::class)->startNext($child);

    expect(TaskRun::query()->where('thread_id', $child->id)->exists())->toBeFalse()
        ->and(PendingSteeringMessage::query()->count())->toBe(2);
});

it('a failed recording does not run the work again', function () {
    ['task' => $task, 'child' => $child] = retryFamily(TurnState::Completed);
    $recording = startRecording($task, $child);

    endRunOf($recording, TurnState::Failed);
    event(new TurnFailed($recording->refresh()));

    expect(lastRunOfChild($child)->id)->toBe($recording->id)
        ->and($child->fresh()->failure_retries)->toBe(0)
        ->and(StackThreadMessage::query()->exists())->toBeFalse();
});

it('a finished recording keeps the result of the sub-thread and frees its sandbox', function () {
    ['task' => $task, 'child' => $child, 'sandbox' => $sandbox] = retryFamily(TurnState::Completed);
    $recording = startRecording($task, $child);

    endRunOf($recording, TurnState::Completed, resultEvent('Recorded the walkthrough.'));
    event(new TurnCompleted($recording->refresh()));

    expect($child->fresh()->result_summary)->toBe('Wrote the docs')
        ->and(StackThreadMessage::query()->exists())->toBeFalse();

    app(ChildOutcomeRecorder::class)->removeSandboxAfterTurn($child->fresh(), $recording->fresh(), $task->fresh());
    $sandbox->shouldHaveReceived('destroy')->once();
});

function startRecording(YakTask $task, Thread $child): TaskRun
{
    $task->update(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/docs/pull/7', 'pr_number' => 7]);
    $child->primaryRepository->update(['pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/docs/pull/7', 'pull_request_state' => 'open']);
    $child->forceFill(['walkthrough_requested_at' => now(), 'result_summary' => 'Wrote the docs'])->save();
    app(WalkthroughTurn::class)->startAfterPullRequest($child);
    $recording = lastRunOfChild($child);
    expect(app(WalkthroughTurn::class)->isRecording($recording))->toBeTrue();

    return $recording;
}

it('a first turn that goes on on another Claude account finishes like a first turn', function (bool $isPressed) {
    ['task' => $task, 'run' => $run, 'child' => $child, 'asker' => $asker] = retryFamily();
    $task->update(['branch_name' => null]);
    $child->update(['opens_pull_request' => false]);
    $run->update(['assistant_turns' => 3]);

    $second = app(ThreadRecovery::class)->retryFailedRequest($child->refresh(), $run->refresh(), $isPressed ? $asker : null);
    endRunOf($second, TurnState::Completed, resultEvent('The docs are written'));
    announceEnd($second);

    expect($second->kind)->toBe(TaskRunKind::Initial)
        ->and($task->fresh()->status)->not->toBe(TaskStatus::Failed);
})->with(['by itself' => false, 'by a person who switched the account' => true]);
