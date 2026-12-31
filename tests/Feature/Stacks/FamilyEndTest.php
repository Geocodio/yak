<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\CreatePullRequestJob;
use App\Models\ClaudeAccount;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Plans\JointTest;
use App\Services\Plans\ThreadPlans;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\StackMessenger;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadFamilyWork;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadShell;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';
require_once __DIR__ . '/../../Support/PlanHelpers.php';

/** @return array{sandbox: MockInterface} the collaborators of a turn: a runner that takes every command and a sandbox */
function stackLifeTurnFakes(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'stop', 'interrupt')->andReturnNull()->byDefault();
    $fakes['sandbox']->shouldReceive('destroy')->byDefault();

    return $fakes;
}

function stackLifeOpenPullRequest(Thread $child, int $number, string $ci = 'passing'): void
{
    $url = "https://github.com/acme/app/pull/{$number}";
    $child->tasks()->first()->update(['status' => TaskStatus::Success, 'pr_url' => $url, 'pr_number' => $number]);
    $child->primaryRepository->update(['pull_request_number' => $number, 'pull_request_url' => $url, 'pull_request_state' => 'open', 'ci_status' => $ci]);
}

/**
 * A started plan with the parts api and web. Api has an open pull request with green CI, web ended its turn.
 *
 * @return array{parent: Thread, api: Thread, web: Thread}
 */
function stackLifePlannedPair(array $extra = []): array
{
    $parent = planParent();
    stackLifeTurnFakes();
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/*/git/refs/heads/*' => Http::response('', 204),
        'api.github.com/repos/acme/*' => Http::response([]),
    ]);
    proposePlan($parent, [planPart('api'), planPart('web')], $extra);
    $parent->tasks()->first()->update(['status' => TaskStatus::Running]);
    $parent->tasks()->first()->update(['status' => TaskStatus::Success]);
    [$api, $web] = $parent->plan->parts()->get()->map(fn (ThreadPlanPart $part): Thread => $part->childThread)->all();
    // The start job of each part has run.
    Thread::query()->whereKey([$api->id, $web->id])->update(['start_requested_at' => null]);

    foreach ([$api, $web] as $child) {
        TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $child->tasks()->first()->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()]);
        $child->tasks()->first()->update(['status' => TaskStatus::Running]);
    }

    stackLifeOpenPullRequest($api, 1);

    return ['parent' => $parent, 'api' => $api->refresh(), 'web' => $web->refresh()];
}

function stackLifeMerge(int $number): void
{
    app(RecordPullRequestOutcome::class)->record("https://github.com/acme/app/pull/{$number}", merged: true);
}

/** @return ArrayObject<int, string> the bodies of the "ready" messages */
function stackLifeReadyMessages(): ArrayObject
{
    $bodies = new ArrayObject;
    app()->instance(ThreadPush::class, Mockery::mock(ThreadPush::class)->shouldReceive('send')->andReturnUsing(function (PushEvent $event, Thread $thread, array $people, string $body) use ($bodies): int {
        str_starts_with($body, 'All of it is ready') && $bodies[] = $body;

        return 1;
    })->getMock());

    return $bodies;
}

function stackLifeMainTurn(Thread $parent): TaskRun
{
    return TaskRun::factory()->create(['thread_id' => $parent->id, 'yak_task_id' => $parent->tasks()->first()->id, 'turn_state' => TurnState::Running]);
}

/** The state, the event, then the finisher that the event queued. */
function stackLifeEndMainTurn(TaskRun $run): void
{
    Thread::query()->whereKey($run->thread_id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now(), 'last_result_event' => resultEvent()])->save();
    event(new TurnCompleted($run));

    foreach ([FinishRunYakTurnJob::class, FinishFollowUpTurnJob::class] as $finisher) {
        Queue::pushed($finisher, fn ($job): bool => $job->taskRunId === $run->id)->each(fn () => runFinisher($run, $finisher));
    }
}

it('keeps the family open while another part can still bring work', function (Closure $leave) {
    ['parent' => $parent, 'api' => $api, 'web' => $web] = stackLifePlannedPair();
    $leave($web);

    stackLifeMerge(1);

    expect($parent->fresh()->status)->toBe(ThreadStatus::Open)
        ->and($api->fresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($parent))->not->toBeNull();
    Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
})->with([
    'waits for CI' => [fn (Thread $web) => $web->tasks()->first()->update(['status' => TaskStatus::AwaitingCi])],
    'waits for a co-owner' => [fn (Thread $web) => $web->tasks()->first()->update(['status' => TaskStatus::AwaitingCoOwner])],
    'ended its turn and is not finished yet' => [fn (Thread $web) => null],
    'waits for a place' => [fn (Thread $web) => [TaskRun::query()->where('thread_id', $web->id)->delete(), YakTask::query()->where('thread_id', $web->id)->update(['status' => TaskStatus::Pending]), $web->forceFill(['queued_for_slot_at' => now()])->save()]],
    'waits for its start job' => [fn (Thread $web) => [TaskRun::query()->where('thread_id', $web->id)->delete(), YakTask::query()->where('thread_id', $web->id)->update(['status' => TaskStatus::Pending]), $web->forceFill(['start_requested_at' => now()])->save()]],
    'has a turn that waits for a sandbox' => [fn (Thread $web) => [$web->tasks()->first()->update(['status' => TaskStatus::Failed]), TaskRun::query()->where('thread_id', $web->id)->update(['turn_state' => TurnState::WaitingForSandbox])]],
    'could not start' => [fn (Thread $web) => [$web->forceFill(['status' => ThreadStatus::Closed, 'close_reason' => 'dropped'])->save(), ThreadPlanPart::query()->where('child_thread_id', $web->id)->update(['child_thread_id' => null, 'start_error' => 'Yak could not start this part. Try again.'])]],
]);

it('closes the family when the last pull request of the plan ends, also while its task waits for CI', function () {
    ['parent' => $parent, 'web' => $web] = stackLifePlannedPair();
    stackLifeOpenPullRequest($web, 2);
    $task = YakTask::factory()->create(['thread_id' => $web->id, 'status' => TaskStatus::AwaitingCi, 'pr_url' => 'https://github.com/acme/app/pull/2', 'pr_number' => 2]);

    stackLifeMerge(1);
    expect($parent->fresh()->status)->toBe(ThreadStatus::Open);

    stackLifeMerge(2);
    expect($task->fresh()->pr_merged_at)->not->toBeNull()
        ->and($parent->fresh()->status)->toBe(ThreadStatus::Closed)
        ->and($web->fresh()->status)->toBe(ThreadStatus::Closed);
});

it('does not hold the family open for a part that failed for good or was dropped', function (bool $isDropped) {
    ['parent' => $parent, 'web' => $web] = stackLifePlannedPair();
    $web->tasks()->first()->update(['status' => TaskStatus::Failed]);
    ThreadRepository::query()->where('thread_id', $web->id)->update(['last_pushed_sha' => $isDropped ? 'abc123' : null]);
    $isDropped && app(ThreadCloser::class)->close($web, 'dropped');

    stackLifeMerge(1);

    expect($parent->fresh()->status)->toBe(ThreadStatus::Closed);
})->with(['failed' => false, 'dropped with pushed commits' => true]);

it('says all of it is ready once, after the main thread has read the report', function () {
    $messages = stackLifeReadyMessages();
    ['parent' => $parent, 'web' => $web] = stackLifePlannedPair();
    stackLifeOpenPullRequest($web, 2, 'running');
    $run = stackLifeMainTurn($parent);

    $web->primaryRepository->fresh()->update(['ci_status' => 'passing']);
    expect($messages)->toHaveCount(0);

    stackLifeEndMainTurn($run);
    expect($messages)->toHaveCount(1);

    // Another turn of the main thread is no new work of the stack, so the message does not come again.
    $next = stackLifeMainTurn($parent);
    $web->primaryRepository->fresh()->update(['pull_request_state' => 'merged']);
    stackLifeEndMainTurn($next);
    expect($messages)->toHaveCount(1);
});

it('says all of it is ready only after the joint test passed', function () {
    $messages = stackLifeReadyMessages();
    ['parent' => $parent, 'web' => $web] = stackLifePlannedPair(['needs_joint_test' => true]);
    stackLifeOpenPullRequest($web, 2);
    $test = TaskRun::query()->where('thread_id', $parent->id)->latest('id')->firstOrFail();

    app(JointTest::class)->report($parent, true, 'The parts work together.');
    expect($messages)->toHaveCount(0);

    stackLifeEndMainTurn($test);
    expect($messages)->toHaveCount(1);
});

it('says all of it is ready only once no walkthrough is due and no helper waits for a place', function (bool $hasHelper) {
    $messages = stackLifeReadyMessages();
    ['parent' => $parent, 'web' => $web] = stackLifePlannedPair();
    app(WalkthroughTurn::class)->request($web);
    stackLifeOpenPullRequest($web, 2);
    expect($messages)->toHaveCount(0);
    $helper = $hasHelper ? Thread::factory()->child($parent)->create(['queued_for_slot_at' => now()]) : null;

    Thread::query()->whereKey($web->id)->update(['walkthrough_interruptions' => WalkthroughTurn::MAX_INTERRUPTIONS]);
    app(WalkthroughTurn::class)->startAfterPullRequest($web);
    expect($messages)->toHaveCount($hasHelper ? 0 : 1);

    $helper && app(ThreadCloser::class)->close($helper, 'dropped');
    expect($messages)->toHaveCount(1);
})->with(['no helper' => false, 'a helper that waits' => true]);

it('says all of it is ready when the last unfinished part is dropped or left out', function (Closure $giveUp) {
    $messages = stackLifeReadyMessages();
    ['parent' => $parent, 'web' => $web] = stackLifePlannedPair();
    expect($messages)->toHaveCount(0);

    $giveUp($parent, $web);

    expect($messages)->toHaveCount(1);
})->with([
    'dropped' => [fn (Thread $parent, Thread $web) => app(ThreadCloser::class)->close($web, 'dropped')],
    'left out' => [function (Thread $parent, Thread $web): void {
        $web->forceFill(['status' => ThreadStatus::Closed])->save();
        ThreadPlanPart::query()->where('child_thread_id', $web->id)->update(['child_thread_id' => null, 'start_error' => 'Try again.']);
        app(ThreadPlans::class)->leaveOut($parent->plan, 'web', null);
    }],
]);

/**
 * A sub-thread with an ended first turn under a main thread.
 *
 * @return array{task: YakTask, run: TaskRun, child: Thread, parent: Thread, asker: User, sandbox: MockInterface}
 */
function stackLifeEndedChild(TurnState $state = TurnState::Completed, string $ci = 'none'): array
{
    Queue::fake();
    $sandbox = stackLifeTurnFakes()['sandbox'];
    app()->bind(ThreadShell::class, fn () => new FakeSandboxManager);
    $asker = User::factory()->create(['name' => 'Test Person']);
    [$task, $run, $child] = endedTurn($state === TurnState::Failed ? false : [], ['source' => 'stack', 'branch_name' => 'yak/plan/docs', 'started_by_user_id' => $asker->id], ['ci_system' => $ci], TaskRunKind::Initial, $state);
    $account = ClaudeAccount::factory()->create();
    $parent = Thread::factory()->create(['repo' => 'acme/app', 'claude_account_id' => $account->id]);
    YakTask::factory()->create(['thread_id' => $parent->id, 'started_by_user_id' => $asker->id]);
    $child->update(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'opens_pull_request' => true, 'branch' => 'yak/plan/docs', 'claude_account_id' => $account->id, 'name' => 'docs', 'brief' => 'Write the docs']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo, 'branch' => 'yak/plan/docs']);

    return ['task' => $task, 'run' => $run, 'child' => $child->refresh(), 'parent' => $parent, 'asker' => $asker, 'sandbox' => $sandbox];
}

function stackLifeEndTurn(TaskRun $run, TurnState $state = TurnState::Completed): TaskRun
{
    Thread::query()->whereKey($run->thread_id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run->forceFill(['turn_state' => $state, 'last_result_event' => $state === TurnState::Completed ? resultEvent('Done now') : null])->save();

    return $run->refresh();
}

function stackLifeNewestRun(Thread $thread): TaskRun
{
    return TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
}

it('opens the pull request after a later message finished the work, in a private family only once the owner confirmed', function (string $case) {
    ['task' => $task, 'run' => $run, 'child' => $child, 'parent' => $parent, 'asker' => $asker] = stackLifeEndedChild(TurnState::Failed);
    if ($case === 'failed for good') {
        $child->forceFill(['failure_retries' => 2])->save();
        runFinisher($run);
        app(ChildOutcomeRecorder::class)->recordFailed($child, $run);
        expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    } else {
        $parent->update(['visibility' => 'private', 'owner_user_id' => $asker->id, 'publish_acknowledged_at' => $case === 'private and confirmed' ? now() : null]);
        $task->update(['status' => TaskStatus::Success]);
        stackLifeEndTurn($run);
    }

    app(StackMessenger::class)->deliver($child->refresh(), 'Use the other template.', $child->rootThread(), $asker);
    $second = stackLifeEndTurn(stackLifeNewestRun($child));
    expect($second->id)->not->toBe($run->id);
    $this->mock(EnsurePushedBranch::class, function ($mock) {
        $mock->shouldReceive('pushPrimaryIfBehind')->andReturnTrue();
        $mock->shouldReceive('primaryHasCommitsAhead')->andReturnTrue();
    });
    runFinisher($second, FinishFollowUpTurnJob::class);

    Queue::assertPushed(CreatePullRequestJob::class, $case === 'private, not confirmed' ? 0 : 1);
})->with(['failed for good', 'private and confirmed', 'private, not confirmed']);

it('keeps the result of a sub-thread through its recording, however the recording ends', function (TurnState $end) {
    ['task' => $task, 'child' => $child, 'sandbox' => $sandbox] = stackLifeEndedChild();
    $task->update(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/docs/pull/7', 'pr_number' => 7]);
    $child->primaryRepository->update(['pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/docs/pull/7', 'pull_request_state' => 'open']);
    $child->forceFill(['walkthrough_requested_at' => now(), 'result_summary' => 'Wrote the docs'])->save();
    app(WalkthroughTurn::class)->startAfterPullRequest($child);
    $recording = stackLifeNewestRun($child);
    expect(app(WalkthroughTurn::class)->isRecording($recording))->toBeTrue();

    stackLifeEndTurn($recording, $end);
    event($end === TurnState::Completed ? new TurnCompleted($recording->refresh()) : new TurnFailed($recording->refresh()));

    expect(stackLifeNewestRun($child)->id)->toBe($recording->id)
        ->and($child->fresh()->failure_retries)->toBe(0)
        ->and($child->fresh()->result_summary)->toBe('Wrote the docs')
        ->and(StackThreadMessage::query()->exists())->toBeFalse();

    app(ChildOutcomeRecorder::class)->removeSandboxAfterTurn($child->fresh(), $recording->fresh(), $task->fresh());
    $sandbox->shouldHaveReceived('destroy')->once();
})->with([TurnState::Completed, TurnState::Failed]);

it('finishes a first turn that goes on on another Claude account like a first turn', function (bool $isPressed) {
    ['task' => $task, 'run' => $run, 'child' => $child, 'asker' => $asker] = stackLifeEndedChild(TurnState::Failed);
    $task->update(['branch_name' => null]);
    $child->update(['opens_pull_request' => false]);
    $run->update(['assistant_turns' => 3]);

    $second = app(ThreadRecovery::class)->retryFailedRequest($child->refresh(), $run->refresh(), $isPressed ? $asker : null);
    stackLifeEndTurn($second);
    event(new TurnCompleted($second->refresh()));
    runFinisher($second);

    expect($second->kind)->toBe(TaskRunKind::Initial)
        ->and($task->fresh()->status)->toBe(TaskStatus::Success);
})->with(['by itself' => false, 'by a person who switched the account' => true]);

it('is done with a sub-thread without a pull request of its own at the end of its turn, also in a repository with CI', function () {
    ['task' => $task, 'run' => $run, 'child' => $child] = stackLifeEndedChild(ci: 'github_actions');
    $task->update(['branch_name' => null]);
    $child->update(['opens_pull_request' => false]);

    runFinisher($run);

    expect($task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($child->primaryRepository->fresh()->ci_status)->toBeNull();
});
