<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Plans\JointTest;
use App\Services\Plans\ThreadPlans;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadFamilyWork;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';
require_once __DIR__ . '/../../Support/PlanHelpers.php';

/**
 * A started plan with the parts api and web. Api has an open pull request with green CI and is done.
 *
 * @return array{parent: Thread, api: Thread, web: Thread}
 */
function plannedPair(array $extra = []): array
{
    $parent = planParent();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'stop', 'interrupt')->andReturnNull()->byDefault();
    $fakes['sandbox']->shouldReceive('destroy')->byDefault();
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + ['api.github.com/*/git/refs/heads/*' => Http::response('', 204), '*' => Http::response([], 200)]);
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

    openPullRequestOf($api, 1);

    return ['parent' => $parent, 'api' => $api->refresh(), 'web' => $web->refresh()];
}

function openPullRequestOf(Thread $child, int $number, string $ci = 'passing'): void
{
    $url = "https://github.com/acme/app/pull/{$number}";
    $child->tasks()->first()->update(['status' => TaskStatus::Success, 'pr_url' => $url, 'pr_number' => $number]);
    $child->primaryRepository->update(['pull_request_number' => $number, 'pull_request_url' => $url, 'pull_request_state' => 'open', 'ci_status' => $ci]);
}

function mergePullRequest(int $number): void
{
    app(RecordPullRequestOutcome::class)->record("https://github.com/acme/app/pull/{$number}", merged: true);
}

/** @return array<string, Closure(Thread, Thread): mixed> what the part web can still bring while api is merged */
function workThatIsLeft(): array
{
    return [
        'waits for CI' => [fn (Thread $web) => $web->tasks()->first()->update(['status' => TaskStatus::AwaitingCi])],
        'waits for a co-owner' => [fn (Thread $web) => $web->tasks()->first()->update(['status' => TaskStatus::AwaitingCoOwner])],
        'ended its turn and is not finished yet' => [fn (Thread $web) => null],
        'waits for a place' => [fn (Thread $web) => [TaskRun::query()->where('thread_id', $web->id)->delete(), YakTask::query()->where('thread_id', $web->id)->update(['status' => TaskStatus::Pending]), $web->forceFill(['queued_for_slot_at' => now()])->save()]],
        'waits for its start job' => [fn (Thread $web) => [TaskRun::query()->where('thread_id', $web->id)->delete(), YakTask::query()->where('thread_id', $web->id)->update(['status' => TaskStatus::Pending]), $web->forceFill(['start_requested_at' => now()])->save()]],
        'has a turn that waits for a sandbox' => [fn (Thread $web) => [$web->tasks()->first()->update(['status' => TaskStatus::Failed]), TaskRun::query()->where('thread_id', $web->id)->update(['turn_state' => TurnState::WaitingForSandbox])]],
        'could not start' => [fn (Thread $web) => [$web->forceFill(['status' => ThreadStatus::Closed, 'close_reason' => 'dropped'])->save(), ThreadPlanPart::query()->where('child_thread_id', $web->id)->update(['child_thread_id' => null, 'start_error' => 'Yak could not start this part. Try again.'])]],
    ];
}

it('a merged part does not close the family while another part can still bring work', function (Closure $leave) {
    ['parent' => $parent, 'api' => $api, 'web' => $web] = plannedPair();
    $leave($web);

    mergePullRequest(1);

    expect($parent->fresh()->status)->toBe(ThreadStatus::Open)
        ->and($api->fresh()->status)->toBe(ThreadStatus::Open)
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen($parent))->not->toBeNull();
    Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
})->with(workThatIsLeft(...));

it('the family closes when the last pull request of the plan ends', function () {
    ['parent' => $parent, 'web' => $web] = plannedPair();
    openPullRequestOf($web, 2);

    mergePullRequest(1);
    expect($parent->fresh()->status)->toBe(ThreadStatus::Open);

    mergePullRequest(2);
    expect($parent->fresh()->status)->toBe(ThreadStatus::Closed)
        ->and($web->fresh()->status)->toBe(ThreadStatus::Closed);
});

it('a part that failed for good or was dropped does not hold the family open', function (bool $isDropped) {
    ['parent' => $parent, 'web' => $web] = plannedPair();
    $web->tasks()->first()->update(['status' => TaskStatus::Failed]);
    ThreadRepository::query()->where('thread_id', $web->id)->update(['last_pushed_sha' => $isDropped ? 'abc123' : null]);
    $isDropped && app(ThreadCloser::class)->close($web, 'dropped');

    mergePullRequest(1);

    expect($parent->fresh()->status)->toBe(ThreadStatus::Closed);
})->with(['failed' => false, 'dropped with pushed commits' => true]);

it('a merged pull request whose task still waits for CI closes the thread', function () {
    ['parent' => $parent, 'web' => $web] = plannedPair();
    openPullRequestOf($web, 2);
    $task = YakTask::factory()->create(['thread_id' => $web->id, 'status' => TaskStatus::AwaitingCi, 'pr_url' => 'https://github.com/acme/app/pull/2', 'pr_number' => 2]);

    mergePullRequest(1);
    mergePullRequest(2);

    expect($task->fresh()->pr_merged_at)->not->toBeNull()
        ->and($parent->fresh()->status)->toBe(ThreadStatus::Closed);
});

/** @return ArrayObject<int, string> the bodies of the "ready" messages */
function readyMessages(): ArrayObject
{
    $bodies = new ArrayObject;
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->andReturnUsing(function (PushEvent $event, Thread $thread, array $people, string $body) use ($bodies): int {
        str_starts_with($body, 'All of it is ready') && $bodies[] = $body;

        return 1;
    });
    app()->instance(ThreadPush::class, $push);

    return $bodies;
}

function mainThreadTurn(Thread $parent): TaskRun
{
    return TaskRun::factory()->create(['thread_id' => $parent->id, 'yak_task_id' => $parent->tasks()->first()->id, 'turn_state' => TurnState::Running]);
}

/** The state, the event, then the finisher that the event queued. */
function endMainThreadTurn(TaskRun $run): void
{
    Thread::query()->whereKey($run->thread_id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now(), 'last_result_event' => resultEvent()])->save();
    event(new TurnCompleted($run));

    foreach ([FinishRunYakTurnJob::class, FinishFollowUpTurnJob::class] as $finisher) {
        Queue::pushed($finisher, fn ($job): bool => $job->taskRunId === $run->id)->each(fn () => runFinisher($run, $finisher));
    }
}

it('all of it is ready when CI turns green while the main thread reads the report', function () {
    $messages = readyMessages();
    ['parent' => $parent, 'web' => $web] = plannedPair();
    openPullRequestOf($web, 2, 'running');
    $run = mainThreadTurn($parent);

    $web->primaryRepository->fresh()->update(['ci_status' => 'passing']);
    expect($messages)->toHaveCount(0);

    endMainThreadTurn($run);
    expect($messages)->toHaveCount(1);

    // Another turn of the main thread is no new work of the stack, so the message does not come again.
    $next = mainThreadTurn($parent);
    $web->primaryRepository->fresh()->update(['pull_request_state' => 'merged']);
    endMainThreadTurn($next);
    expect($messages)->toHaveCount(1);
});

it('all of it is ready after the joint test passed', function () {
    $messages = readyMessages();
    ['parent' => $parent, 'web' => $web] = plannedPair(['needs_joint_test' => true]);
    openPullRequestOf($web, 2);
    $test = TaskRun::query()->where('thread_id', $parent->id)->latest('id')->firstOrFail();

    app(JointTest::class)->report($parent, true, 'The parts work together.');
    expect($messages)->toHaveCount(0);

    endMainThreadTurn($test);
    expect($messages)->toHaveCount(1);
});

it('all of it is ready once the last walkthrough is done, and not while one is due', function () {
    $messages = readyMessages();
    ['web' => $web] = plannedPair();
    app(WalkthroughTurn::class)->request($web);
    openPullRequestOf($web, 2);
    expect($messages)->toHaveCount(0);

    Thread::query()->whereKey($web->id)->update(['walkthrough_interruptions' => WalkthroughTurn::MAX_INTERRUPTIONS]);
    app(WalkthroughTurn::class)->startAfterPullRequest($web);

    expect($messages)->toHaveCount(1);
});

it('all of it is ready when the last unfinished part is dropped or left out', function (Closure $giveUp) {
    $messages = readyMessages();
    ['parent' => $parent, 'web' => $web] = plannedPair();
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

it('nothing is ready while a helper waits for a place', function () {
    $messages = readyMessages();
    ['parent' => $parent, 'web' => $web] = plannedPair();
    Thread::factory()->child($parent)->create(['queued_for_slot_at' => now()]);
    openPullRequestOf($web, 2);

    expect($messages)->toHaveCount(0);
});

it('a sub-thread without a pull request of its own is done at the end of its turn, also in a repository with CI', function () {
    ['task' => $task, 'run' => $run, 'child' => $child, 'parent' => $parent] = (function (): array {
        $parent = planParent();
        $fakes = fakeTurnCollaborators();
        $fakes['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
        $fakes['sandbox']->shouldReceive('destroy')->byDefault();
        [$task, $run, $child] = endedTurn([], ['source' => YakTask::SOURCE_STACK, 'branch_name' => null], ['ci_system' => 'github_actions']);
        $child->forceFill(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => 'implement', 'branch' => 'yak/plan/helper'])->save();
        ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo, 'role' => RepositoryRole::Primary]);

        return compact('task', 'run', 'child', 'parent');
    })();

    runFinisher($run);

    expect($task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($child->primaryRepository->fresh()->ci_status)->toBeNull();
});
