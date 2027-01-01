<?php

use App\Enums\StackThreadMessageKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Plans\JointTest;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\FinishedWithoutPullRequest;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackListing;
use App\Services\Stacks\StackReadyNotifier;
use App\Services\Stacks\SubThreadState;
use App\Services\Threads\Contracts\SessionFileSync;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../../Support/PlanFamilyHelpers.php';

/** A research sub-thread of a parent on a person's computer, so a report reaches it without a runner or a sandbox. */
function reviewsG1Child(array $attributes = []): Thread
{
    $child = Thread::factory()->child(Thread::factory()->ownedByDevice()->create())->create(['kind' => ThreadKind::Research, ...$attributes]);
    YakTask::factory()->create(['thread_id' => $child->id]);

    return $child;
}

function reviewsG1Run(Thread $child, array $attributes = []): TaskRun
{
    return TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $child->tasks()->sole()->id, 'turn_state' => TurnState::Completed, ...$attributes]);
}

it('reports the summary of a finished part, whole or as a sentence that says there is none', function (string $reply, string $report): void {
    $child = reviewsG1Child();

    app(ChildOutcomeRecorder::class)->recordFinished($child, reviewsG1Run($child, ['last_result_event' => ['result' => $reply]]));

    expect(StackThreadMessage::query()->sole())->kind->toBe(StackThreadMessageKind::Result)->text->toBe($report)
        ->and($child->fresh()->result_summary)->toBe($report);
})->with([
    'with a reply' => ['The cache is keyed by user.', 'The cache is keyed by user.'],
    'without one' => ['  ', 'The sub-thread finished without a written summary.'],
]);

it('tries a part again after an API error, and reports the failure once the tries are used up', function (int $tries, int $reports): void {
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->mock(StackActions::class)->shouldReceive('rerun')->times($tries === 0 ? 1 : 0)->andReturnTrue();
    $child = reviewsG1Child(['failure_retries' => $tries]);
    $run = reviewsG1Run($child, ['last_result_event' => ['is_error' => true, 'subtype' => 'success', 'result' => 'API Error: 400 invalid_request_error', 'api_error_status' => 400]]);

    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);

    expect(StackThreadMessage::query()->where('kind', StackThreadMessageKind::Failure)->count())->toBe($reports)
        ->and($child->fresh()->failure_retries)->toBe($tries === 0 ? 1 : $tries);
})->with([
    'first failure' => [0, 0],
    'tries used up' => [2, 1],
]);

it('removes the sandbox of a finished work part, and of no other', function (ThreadKind $kind, ThreadSandboxState $state): void {
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $child = reviewsG1Child(['kind' => $kind, 'sandbox_container' => 'yak-thread-part', 'sandbox_state' => ThreadSandboxState::Running]);

    app(ChildOutcomeRecorder::class)->removeSandboxAfterTurn($child, reviewsG1Run($child), $child->tasks()->sole());

    expect($child->fresh()->sandbox_state)->toBe($state);
})->with([
    'implement' => [ThreadKind::Implement, ThreadSandboxState::Destroyed],
    'research' => [ThreadKind::Research, ThreadSandboxState::Running],
]);

it('says that a working part waits for Claude only while a new try is planned', function (?string $retryAt, string $text): void {
    $child = reviewsG1Child(['current_step' => 'Reading the code']);
    reviewsG1Run($child, ['turn_state' => TurnState::Running, 'claude_wait' => ['retryAt' => $retryAt]]);

    $row = SubThreadState::for(collect([$child]), User::factory()->create())[$child->id];

    expect([$row['state'], $row['text']])->toBe(['working', $text]);
})->with([
    'planned' => ['2030-01-01T00:00:00+00:00', 'Waits for Claude'],
    'none' => [null, 'Reading the code'],
]);

it('says that a part needed no change only when its work ended well and left nothing', function (TaskStatus $status, ?string $pushed, ?string $reason): void {
    $child = Thread::factory()->child()->create(['opens_pull_request' => true]);
    YakTask::factory()->create(['thread_id' => $child->id, 'status' => $status]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'last_pushed_sha' => $pushed]);

    expect(FinishedWithoutPullRequest::reason($child))->toBe($reason);
})->with([
    'ended with nothing' => [TaskStatus::Success, null, 'needed no change'],
    'ended with a push' => [TaskStatus::Success, 'abc123', null],
    'failed with nothing' => [TaskStatus::Failed, null, null],
]);

it('counts a part as failed until its checks pass after the failure', function (): void {
    $child = reviewsG1Child(['result_summary' => 'Done.']);
    ThreadRepository::factory()->withPullRequest()->create(['thread_id' => $child->id, 'ci_status' => 'failing', 'ci_finished_at' => now()]);
    StackThreadMessage::factory()->create(['from_thread_id' => $child->id, 'kind' => StackThreadMessageKind::Failure]);

    expect(StackListing::state($child))->toBe('failed');

    $this->travel(1)->minutes();
    $child->primaryRepository()->sole()->update(['ci_status' => 'passing', 'ci_finished_at' => now()]);

    expect(StackListing::state($child))->toBe('done');
});

it('is ready without the pull request of a part that a person closed, once the other one is green', function (): void {
    Mail::fake();
    $root = Thread::factory()->create();
    $rows = collect(['closed' => null, 'open' => 'running'])->map(function (?string $ci, string $state) use ($root): ThreadRepository {
        $child = Thread::factory()->child($root)->create(['opens_pull_request' => true]);

        return ThreadRepository::factory()->withPullRequest(state: $state)->create(['thread_id' => $child->id, 'ci_status' => $ci]);
    });

    app(StackReadyNotifier::class)->check($root);
    expect($root->fresh()->all_ready_notified_at)->toBeNull();

    $rows['open']->update(['ci_status' => 'passing']);
    app(StackReadyNotifier::class)->check($root);

    expect($root->fresh()->all_ready_notified_at)->not->toBeNull();
});

it('sends a part that the test of all parts blames back to work', function (): void {
    ['parent' => $parent, 'plan' => $plan] = builtPlan(['api'], ['needs_joint_test' => true]);
    jointTestTurn($parent);
    $this->mock(StackActions::class)->shouldReceive('rerun')->once()->andReturnTrue();

    $answer = app(JointTest::class)->report($parent->refresh(), false, 'The page is empty.', ['api']);

    expect($answer)->toBe('Recorded. Sent back to Api. The test runs again when their pull requests are open.')
        ->and($plan->parts()->sole()->send_backs)->toBe(1);
});
