<?php

use App\Enums\JointTestState;
use App\Enums\TaskStatus;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Http\Resources\ThreadMessagesData;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\User;
use App\Services\Plans\JointTest;
use App\Services\Plans\ThreadPlans;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\StackActions;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadShell;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeSandboxManager as FakeShell;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';
require_once __DIR__ . '/../../Support/PlanHelpers.php';

/** The sandbox edge: git in each sub-thread answers with the commit the test gave it, and a push moves the remote there. */
class JointTestGit
{
    /** @var array<int, string> */
    public array $heads = [];

    /** @var array<int, string> */
    public array $remotes = [];

    /**
     * @param  list<string>  $command
     */
    public function answer(Thread $thread, array $command): ProcessResult
    {
        $line = implode(' ', $command);
        $head = $this->heads[$thread->id] ?? 'base';

        if (str_contains($line, 'push origin')) {
            $this->remotes[$thread->id] = $head;

            return Process::result();
        }

        return match (true) {
            str_contains($line, '--abbrev-ref HEAD') => Process::result((string) $thread->fresh()?->branch),
            str_contains($line, 'rev-parse HEAD') => Process::result($head),
            str_contains($line, 'ls-remote') => isset($this->remotes[$thread->id]) ? Process::result("{$this->remotes[$thread->id]}\trefs/heads/x") : Process::result(exitCode: 2),
            str_contains($line, '--is-ancestor HEAD') => Process::result(exitCode: $head === 'base' ? 0 : 1),
            default => Process::result(),
        };
    }
}

/**
 * A started plan for Priya with the parts Api and Site, whose pull requests are open and whose first turns ended, so
 * the joint test runs.
 *
 * @return array{parent: Thread, plan: ThreadPlan, api: Thread, site: Thread, priya: User, git: JointTestGit, told: ArrayObject<int, string>}
 */
function jointFamily(): array
{
    $parent = planParent();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'stop', 'interrupt', 'steer', 'queue', 'setModel', 'setEffort')->andReturnNull()->byDefault();
    $fakes['sandbox']->shouldReceive('destroy')->byDefault();
    app()->bind(ThreadShell::class, fn () => new FakeShell);
    $git = new JointTestGit;
    $sandboxes = Mockery::mock(SandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('exec')->andReturnUsing(fn (Thread $thread, array $command) => $git->answer($thread, $command));
    app()->instance(SandboxManager::class, $sandboxes);
    app()->instance(ThreadGitHubCredentials::class, Mockery::mock(ThreadGitHubCredentials::class)->shouldIgnoreMissing());
    $told = new ArrayObject;
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->andReturnUsing(function (PushEvent $event, Thread $thread, array $people, string $body) use ($told): int {
        $told[] = $event->name . ': ' . collect($people)->pluck('name')->implode(', ') . ': ' . $body;

        return 1;
    });
    app()->instance(ThreadPush::class, $push);

    $priya = User::factory()->create(['name' => 'Priya Shah']);
    proposePlan($parent, [planPart('api'), planPart('site', ['repo' => 'acme/website'])], ['needs_joint_test' => true, 'wait_for_approval' => true]);
    $parent->plan->update(['requested_by_user_id' => $priya->id]);
    $parent->plan->parts()->update(['requested_by_user_id' => $priya->id]);
    app(ThreadPlans::class)->start($parent->plan, $priya);

    foreach ($parent->plan->parts()->get() as $index => $part) {
        $child = $part->childThread;
        $child->forceFill(['branch' => "yak/plan/{$part->key}", 'claude_account_id' => $parent->claude_account_id, 'model' => 'sonnet'])->save();
        TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $child->tasks()->sole()->id, 'turn_state' => TurnState::Completed]);
        $git->heads[$child->id] = $git->remotes[$child->id] = "first-{$part->key}";
        $child->primaryRepository->update(['sandbox_path' => '/home/yak/workspace', 'branch' => "yak/plan/{$part->key}", 'last_pushed_sha' => "first-{$part->key}", 'pull_request_number' => $index + 1, 'pull_request_url' => "https://github.com/acme/app/pull/{$index}", 'pull_request_state' => 'open', 'ci_status' => 'passing']);
    }

    [$api, $site] = $parent->plan->parts()->get()->map(fn (ThreadPlanPart $part): Thread => $part->childThread)->all();

    return ['parent' => $parent, 'plan' => $parent->plan->refresh(), 'api' => $api->refresh(), 'site' => $site->refresh(), 'priya' => $priya, 'git' => $git, 'told' => $told];
}

/** Ends the thread's turn the way the runner does: the state, the event, then the finisher that the event queued. */
function endTurnOf(Thread $thread, TurnState $state = TurnState::Completed): void
{
    $run = ThreadTurns::activeTurn($thread) ?? throw new RuntimeException('No turn runs.');
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run->forceFill(['turn_state' => $state, 'finished_at' => now(), 'last_result_event' => $state === TurnState::Completed ? resultEvent() : null])->save();
    event($state === TurnState::Completed ? new TurnCompleted($run) : new TurnFailed($run));

    foreach ([FinishRunYakTurnJob::class, FinishFollowUpTurnJob::class] as $finisher) {
        Queue::pushed($finisher, fn ($job): bool => $job->taskRunId === $run->id)->each(fn () => runFinisher($run, $finisher));
    }
}

function jointTestRuns(Thread $parent): int
{
    return TaskRun::query()->where('thread_id', $parent->id)->where('prompt', 'like', '%report_joint_test%')->count();
}

/** Ends the turns in which the main thread reads reports and answers people, until none runs or the test of all parts does. */
function letMainThreadCatchUp(Thread $parent): void
{
    while (($run = ThreadTurns::activeTurn($parent)) !== null && ! str_contains((string) $run->prompt, 'report_joint_test')) {
        endTurnOf($parent);
    }
}

function reportJointTest(Thread $parent, bool $passed, string $summary): string
{
    return app(JointTest::class)->report($parent->refresh(), $passed, $summary);
}

it('a part that was sent back and pushed again starts the test again', function () {
    ['parent' => $parent, 'plan' => $plan, 'api' => $api, 'git' => $git] = jointFamily();
    expect($plan->joint_test_state)->toBe(JointTestState::Running);

    reportJointTest($parent, false, 'The export of api sends nothing.');
    endTurnOf($parent);
    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Waiting)
        ->and(ThreadTurns::activeTurn($api))->not->toBeNull();

    $git->heads[$api->id] = 'second-api';
    endTurnOf($api);
    letMainThreadCatchUp($parent);

    expect($api->primaryRepository()->value('last_pushed_sha'))->toBe('second-api')
        ->and($plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and(jointTestRuns($parent))->toBe(2);
});

it('a test turn that ends without a report is tried twice, then the person is asked', function (TurnState $end) {
    ['parent' => $parent, 'plan' => $plan, 'told' => $told] = jointFamily();

    endTurnOf($parent, $end);
    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and(jointTestRuns($parent))->toBe(2);

    endTurnOf($parent, $end);
    app(JointTest::class)->checkStart($plan->refresh());

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Failed)
        ->and($plan->joint_test_summary)->toContain('twice without a result')
        ->and(jointTestRuns($parent))->toBe(2)
        ->and($told->getArrayCopy())->toContain('NeedsYou: Priya Shah: The test of all parts ended twice without a result.');
})->with([TurnState::Completed, TurnState::Failed, TurnState::Interrupted, TurnState::StoppedByGuard]);

it('a test that a lost worker left running is found by the minute sweep', function () {
    ['parent' => $parent, 'plan' => $plan] = jointFamily();
    Thread::query()->whereKey($parent->id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    TaskRun::query()->where('thread_id', $parent->id)->update(['turn_state' => TurnState::Failed]);

    $this->artisan('yak:deliver-stack-results')->assertSuccessful();

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and(jointTestRuns($parent))->toBe(2);
});

it('the test waits without a row in the queue until the main thread is free, after the requests of people', function () {
    ['parent' => $parent, 'plan' => $plan, 'api' => $api, 'git' => $git, 'priya' => $priya] = jointFamily();
    reportJointTest($parent, false, 'The export of api sends nothing.');
    PendingSteeringMessage::queueFor($parent->tasks()->first(), 'What changed?', 'thread', authorName: $priya->name, authorUserId: $priya->id);

    $git->heads[$api->id] = 'second-api';
    endTurnOf($api);
    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Waiting)
        ->and(PendingSteeringMessage::queuedRequestsFor($parent)->reorder()->pluck('text')->all())->toContain('What changed?')
        ->and(PendingSteeringMessage::query()->where('text', 'like', '%report_joint_test%')->whereNull('delivered_at')->count())->toBe(0);

    endTurnOf($parent);
    letMainThreadCatchUp($parent);

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and(PendingSteeringMessage::queuedRequestsFor($parent)->reorder()->exists())->toBeFalse();
});

it('a part that was sent back and pushed nothing new asks the person', function () {
    ['parent' => $parent, 'plan' => $plan, 'api' => $api, 'git' => $git, 'told' => $told] = jointFamily();
    reportJointTest($parent, false, 'The export of api sends nothing.');
    endTurnOf($parent);
    endTurnOf($api);
    letMainThreadCatchUp($parent);
    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Waiting);

    $this->travel(3)->minutes();
    $this->artisan('yak:deliver-stack-results')->assertSuccessful();

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Failed)
        ->and($plan->joint_test_summary)->toContain('Api pushed nothing new')
        ->and(collect($told)->filter(fn (string $line): bool => str_starts_with($line, 'NeedsYou: Priya Shah: The test of all parts')))->toHaveCount(1);

    // Whoever makes the part push after all, the test goes on.
    $api->primaryRepository->fresh()->update(['last_pushed_sha' => 'second-api']);

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running);
});

it('a part that was sent back and whose commits wait for the owner did push something', function () {
    ['parent' => $parent, 'plan' => $plan, 'api' => $api, 'git' => $git] = jointFamily();
    reportJointTest($parent, false, 'The export of api sends nothing.');
    $parent->update(['visibility' => 'private', 'owner_user_id' => $parent->created_by_user_id]);
    endTurnOf($parent);
    $git->heads[$api->id] = 'second-api';
    endTurnOf($api);
    letMainThreadCatchUp($parent);
    expect($api->fresh()->unpushed_commits_error)->toBe(ThreadPublishGuard::HELD_MESSAGE);

    $this->travel(3)->minutes();
    $this->artisan('yak:deliver-stack-results')->assertSuccessful();

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Waiting);
});

it('run again on a part after the last try tests again once it pushed', function () {
    ['parent' => $parent, 'plan' => $plan, 'api' => $api, 'priya' => $priya, 'git' => $git] = jointFamily();
    $plan->parts()->update(['send_backs' => 2]);
    $answer = reportJointTest($parent, false, 'The export of api sends nothing.');
    endTurnOf($parent);
    expect($answer)->toContain('Api cannot be sent back')
        ->and($plan->refresh()->joint_test_state)->toBe(JointTestState::Failed)
        ->and(jointTestRuns($parent))->toBe(1);

    app(StackActions::class)->rerun($api->fresh(), $priya, isPersonRequest: true);
    $git->heads[$api->id] = 'second-api';
    endTurnOf($api);
    letMainThreadCatchUp($parent);

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and($plan->parts()->where('key', 'api')->value('send_backs'))->toBe(0)
        ->and(jointTestRuns($parent))->toBe(2);
});

it('a part that works on something else is not counted as sent back', function () {
    ['parent' => $parent, 'plan' => $plan, 'api' => $api] = jointFamily();
    app(ThreadTurns::class)->start($api->headTask(), 'Rename the column', null, null);

    $answer = reportJointTest($parent, false, 'The export of api sends nothing.');

    expect($answer)->toContain('Api cannot be sent back')
        ->and($plan->parts()->where('key', 'api')->value('send_backs'))->toBe(0)
        ->and($plan->refresh()->joint_test_state)->toBe(JointTestState::Failed);
});

it('a part that a person dropped does not hold the test back', function () {
    $parent = planParent();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    proposePlan($parent, [planPart('api'), planPart('site'), planPart('docs')], ['needs_joint_test' => true]);
    [$api, $site, $docs] = $parent->plan->parts()->get()->map(fn (ThreadPlanPart $part): Thread => $part->childThread)->all();

    foreach ([$api, $site] as $index => $child) {
        $child->primaryRepository->update(['pull_request_number' => $index + 1, 'pull_request_url' => "https://github.com/acme/app/pull/{$index}", 'pull_request_state' => 'open']);
    }

    expect($parent->plan->refresh()->joint_test_state)->toBeNull();
    $docs->forceFill(['status' => 'closed', 'close_reason' => 'dropped'])->save();
    app(JointTest::class)->checkStart($parent->plan);

    expect($parent->plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and(TaskRun::query()->where('thread_id', $parent->id)->sole()->prompt)->not->toContain('Docs');
});

it('names the person who asked and shows no words of theirs', function () {
    ['parent' => $parent, 'priya' => $priya] = jointFamily();
    $run = TaskRun::query()->where('thread_id', $parent->id)->sole();

    expect($run->driver_user_id)->toBe($priya->id)
        ->and(collect(ThreadMessagesData::for($parent->fresh()))->pluck('text')->implode(' '))->not->toContain('Test');
});

it('the migration of the joint test tries runs twice, and back', function () {
    $migration = require database_path('migrations/2026_12_31_000013_add_joint_test_tries_to_thread_plans.php');
    $migration->up();
    expect(Schema::hasColumn('thread_plans', 'joint_test_tries'))->toBeTrue();

    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('thread_plans', 'joint_test_tries'))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumn('thread_plans', 'joint_test_tries'))->toBeTrue();
});

it('a joint test that ended is due again when the plan gets a new part', function (JointTestState $ended) {
    ['parent' => $parent, 'plan' => $plan, 'api' => $api, 'git' => $git] = jointFamily();
    app(JointTest::class)->report($parent, $ended === JointTestState::Passed, $ended === JointTestState::Passed ? 'The export works.' : 'Something is wrong.');
    endTurnOf($parent);
    $plan->parts()->where('key', 'api')->sole()->mustPushAgain();
    $runs = jointTestRuns($parent);
    expect($plan->refresh()->joint_test_state)->toBe($ended);

    // The same parts again are no reason to test again.
    expect(proposePlan($parent, [planPart('api'), planPart('site', ['repo' => 'acme/website'])])->isError)->toBeFalse();
    expect($plan->refresh()->joint_test_state)->toBe($ended);

    expect(proposePlan($parent, [planPart('docs')])->isError)->toBeFalse();
    expect($plan->refresh())->joint_test_state->toBeNull()->joint_test_summary->toBeNull();
    $this->artisan('yak:deliver-stack-results')->assertSuccessful();
    expect(jointTestRuns($parent))->toBe($runs);

    $docs = $plan->parts()->where('key', 'docs')->sole()->childThread;
    TaskRun::factory()->create(['thread_id' => $docs->id, 'yak_task_id' => $docs->tasks()->sole()->id, 'turn_state' => TurnState::Completed]);
    $docs->primaryRepository->update(['last_pushed_sha' => 'first-docs', 'pull_request_number' => 9, 'pull_request_url' => 'https://github.com/acme/app/pull/9', 'pull_request_state' => 'open']);
    $this->artisan('yak:deliver-stack-results')->assertSuccessful();

    expect(jointTestRuns($parent))->toBe($runs + 1)->and($plan->refresh()->joint_test_state)->toBe(JointTestState::Running);
})->with(['passed' => JointTestState::Passed, 'failed' => JointTestState::Failed]);

it('a part that the test turn itself adds is tested as well', function () {
    ['parent' => $parent, 'plan' => $plan] = jointFamily();

    expect(proposePlan($parent, [planPart('docs')])->isError)->toBeFalse();
    $answer = app(JointTest::class)->report($parent, true, 'The other two work together.');

    expect($answer)->toContain('runs again')->and($plan->refresh()->joint_test_state)->toBeNull();
});

it('a part that the test turn adds and that needed no change does not bring the test back', function () {
    ['parent' => $parent, 'plan' => $plan] = jointFamily();
    expect(proposePlan($parent, [planPart('docs')])->isError)->toBeFalse();
    $plan->parts()->where('key', 'docs')->sole()->childThread->tasks()->update(['status' => TaskStatus::Success]);

    expect(app(JointTest::class)->report($parent, true, 'All of it works together.'))->toBe('Recorded: the parts work together.')
        ->and($plan->refresh()->joint_test_state)->toBe(JointTestState::Passed);
});
