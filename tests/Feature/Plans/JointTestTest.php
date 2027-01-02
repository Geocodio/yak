<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\JointTestState;
use App\Enums\TaskStatus;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Events\TurnFailed;
use App\Http\Resources\ThreadMessagesData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Plans\JointTest;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackText;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/PlanFamilyHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * A built plan with a joint test that is due, whose turns start without a runner.
 *
 * @param  list<string>  $keys
 * @return array{parent: Thread, plan: ThreadPlan, priya: User, children: array<string, Thread>}
 */
function testablePlan(array $keys = ['api', 'site'], array $plan = [], bool $hasPullRequests = true): array
{
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn', 'stop', 'interrupt', 'steer', 'queue', 'setModel', 'setEffort')->andReturnNull()->byDefault();

    return builtPlan($keys, ['needs_joint_test' => true, ...$plan], $hasPullRequests);
}

function checkJointTest(ThreadPlan $plan): ThreadPlan
{
    app(JointTest::class)->checkStart($plan->refresh());

    return $plan->refresh();
}

/** @return ArrayObject<int, string> each push that asks a person, as "event: people: text" */
function recordJointTestPushes(): ArrayObject
{
    $told = new ArrayObject;
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->andReturnUsing(function (PushEvent $event, Thread $thread, array $people, string $body) use ($told): int {
        $told[] = $event->name . ': ' . collect($people)->pluck('name')->implode(', ') . ': ' . $body;

        return 1;
    });
    app()->instance(ThreadPush::class, $push);

    return $told;
}

/** Ends the running turn of the thread without any of the work that follows a turn. */
function stopTurnOf(Thread $thread, TurnState $state = TurnState::Completed): TaskRun
{
    $run = ThreadTurns::activeTurn($thread) ?? throw new RuntimeException('No turn runs.');
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run->forceFill(['turn_state' => $state, 'finished_at' => now()])->save();

    return $run;
}

function jointTestCount(Thread $parent): int
{
    return TaskRun::query()->where('thread_id', $parent->id)->where('prompt', 'like', '%report_joint_test%')->count();
}

/**
 * Sends the parts back without a real sandbox and keeps what each was told.
 *
 * @return ArrayObject<string, array{0: ?string, 1: ?string}>
 */
function fakeSendBack(bool $isTaken = true): ArrayObject
{
    $sentBack = new ArrayObject;
    $stack = Mockery::mock(StackActions::class);
    $stack->shouldReceive('rerun')->andReturnUsing(function (Thread $child, $actor, ?string $brief, ?string $errorText) use ($sentBack, $isTaken): bool {
        $sentBack[$child->name] = [$brief, $errorText];

        return $isTaken;
    });
    app()->instance(StackActions::class, $stack);

    return $sentBack;
}

it('starts once when the last pull request is saved, for the person who asked, with no words of theirs', function () {
    ['parent' => $parent, 'plan' => $plan, 'priya' => $priya, 'children' => $children] = testablePlan(hasPullRequests: false);
    $open = fn (Thread $child, int $number) => $child->primaryRepository()->first()->update(['pull_request_url' => "https://github.com/acme/app/pull/{$number}", 'pull_request_number' => $number]);

    $open($children['api'], 1);
    expect($plan->refresh()->joint_test_state)->toBeNull();

    // Saving the row is what starts it.
    $open($children['site'], 2);
    $run = TaskRun::query()->where('thread_id', $parent->id)->sole();
    $messages = ThreadTurnMessage::query()->where('task_run_id', $run->id)->orderBy('id')->get();

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and($plan->joint_test_tries)->toBe(1)
        ->and($run->driver_user_id)->toBe($priya->id)
        ->and($run->prompt)->toContain('report_joint_test')->toContain('https://github.com/acme/app/pull/2')->toContain('yak/plan/site')
        ->and(StackText::line((string) $messages->where('source', PendingSteeringMessage::STACK_SOURCE)->where('kind', TurnMessageKind::Steer)->sole()->text))->toBe('Test of all parts together')
        ->and(TurnRequester::stackLineOf($messages))->toBe('Test of all parts together')
        // The column holds 36 characters, also with the number of a plan years from now.
        ->and(strlen((string) $messages->first()->send_key) - strlen((string) $plan->id) + 10)->toBeLessThanOrEqual(36)
        ->and(ThreadMessagesData::for($parent->fresh()))->toBe([]);
});

it('does not start while it is not wanted or not ready', function (Closure $change) {
    $family = testablePlan();
    $change($family);

    expect(checkJointTest($family['plan'])->joint_test_state)->toBeNull()
        ->and(jointTestCount($family['parent']))->toBe(0);
})->with([
    'independent parts' => [fn (array $family) => $family['plan']->update(['needs_joint_test' => false])],
    'a plan that has not started' => [fn (array $family) => $family['plan']->update(['started_at' => null])],
    'a part without a pull request' => [fn (array $family) => $family['children']['api']->repositories()->update(['pull_request_url' => null, 'last_pushed_sha' => 'x'])],
    'every pull request merged' => [fn (array $family) => $family['children']['api']->repositories()->update(['pull_request_state' => 'merged']) && $family['children']['site']->repositories()->update(['pull_request_state' => 'closed', 'pull_request_url' => 'https://github.com/acme/app/pull/2'])],
    'a part at work' => [fn (array $family) => TaskRun::query()->where('thread_id', $family['children']['api']->id)->update(['turn_state' => TurnState::Running])],
    'a paused queue' => [fn (array $family) => $family['parent']->forceFill(['queue_paused_reason' => 'stopped'])->save()],
    'a part that waits to start' => [fn (array $family) => $family['plan']->parts()->where('key', 'api')->update(['child_thread_id' => null])],
]);

it('waits, with nothing in the queue, while a turn of a person runs or a request of one waits', function () {
    ['parent' => $parent, 'plan' => $plan] = testablePlan();
    $sam = User::factory()->create(['name' => 'Sam Lee']);
    app(ThreadTurns::class)->start($parent->tasks()->sole(), 'Explain the export', $sam, null);

    expect(checkJointTest($plan)->joint_test_state)->toBeNull()
        ->and(ThreadQueuedMessagesData::for($parent->refresh(), $sam))->toBe([]);

    stopTurnOf($parent);
    $request = PendingSteeringMessage::queueFor($parent->tasks()->sole(), 'What changed?', 'thread', authorName: $sam->name, authorUserId: $sam->id);

    expect(checkJointTest($plan)->joint_test_state)->toBeNull();

    $request->delete();

    expect(checkJointTest($plan)->joint_test_state)->toBe(JointTestState::Running);
});

it('runs a test turn that ended without a report once more, then asks the person', function (TurnState $end) {
    ['parent' => $parent, 'plan' => $plan] = testablePlan();
    $told = recordJointTestPushes();
    checkJointTest($plan);

    stopTurnOf($parent, $end);
    expect(checkJointTest($plan)->joint_test_state)->toBe(JointTestState::Running)
        ->and(jointTestCount($parent))->toBe(2);

    stopTurnOf($parent, $end);
    checkJointTest($plan);
    checkJointTest($plan);

    expect($plan->joint_test_state)->toBe(JointTestState::Failed)
        ->and($plan->joint_test_summary)->toBe('The test of all parts ended twice without a result.')
        ->and(jointTestCount($parent))->toBe(2)
        ->and($told->getArrayCopy())->toBe(['NeedsYou: Priya Shah: The test of all parts ended twice without a result.']);
})->with([TurnState::Completed, TurnState::Failed, TurnState::Interrupted, TurnState::StoppedByGuard]);

it('moves on when the failed turn is reported as an event, and when the minute sweep finds a lost one', function () {
    ['parent' => $parent, 'plan' => $plan] = testablePlan();
    checkJointTest($plan);

    event(new TurnFailed(stopTurnOf($parent, TurnState::Interrupted)));

    expect(jointTestCount($parent))->toBe(2);

    // A worker that died leaves the turn ended and nobody told.
    Thread::query()->whereKey($parent->id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    TaskRun::query()->where('thread_id', $parent->id)->update(['turn_state' => TurnState::Failed]);
    $this->artisan('yak:deliver-stack-results')->assertSuccessful();

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Failed);
});

it('records a result only from the test turn, once', function () {
    ['parent' => $parent, 'plan' => $plan] = testablePlan();
    $report = fn (bool $passed, string $summary): string => app(JointTest::class)->report($parent->refresh(), $passed, $summary);

    expect($report(true, 'Looks fine.'))->toStartWith('Not recorded: only the turn in which Yak asks')
        ->and(app(JointTest::class)->report(Thread::factory()->create(), true, 'x'))->toBe('This thread has no joint test to report.');

    jointTestTurn($parent);
    $plan->forceFill(['joint_test_tries' => 1])->save();

    expect(planJointReport($parent, ['summary' => 'x'])->isError)->toBeTrue()
        ->and(planJointReport($parent, ['passed' => true, 'summary' => ' '])->isError)->toBeTrue()
        ->and(planJointReport($parent, ['passed' => false, 'summary' => 'x', 'must_change' => ['nope']])->content)->toBe('No part has the key nope. The keys are api, site. Report again.')
        ->and(planJointReport($parent, ['passed' => true, 'summary' => ' ' . str_repeat('s', 1200)])->content)->toBe('Recorded: the parts work together.')
        ->and($report(true, 'Again.'))->toBe('This test has its result already.')
        ->and($plan->refresh()->joint_test_state)->toBe(JointTestState::Passed)
        ->and($plan->joint_test_summary)->toBe(str_repeat('s', 1000))
        ->and($plan->joint_test_tries)->toBe(0);

    // A test that passed does not run again.
    stopTurnOf($parent);

    expect(checkJointTest($plan)->joint_test_state)->toBe(JointTestState::Passed)
        ->and(jointTestCount($parent))->toBe(0);
});

function planJointReport(Thread $thread, array $input): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread->refresh(), new YakToolCall((string) Str::uuid(), 'report_joint_test', $input));
}

it('sends the parts that the summary names back to work, inside two tries', function () {
    config(['yak.threads.failure_retries' => 2]);
    ['parent' => $parent, 'plan' => $plan] = testablePlan(['api', 'site', 'docs']);
    $plan->parts()->where('key', 'site')->update(['send_backs' => 2]);
    jointTestTurn($parent);
    $sentBack = fakeSendBack();
    $summary = 'The export button of api sends nothing, and Site shows an empty list. The docs-page is fine.';

    $result = planJointReport($parent, ['passed' => false, 'summary' => $summary]);
    $parts = $plan->parts()->get()->keyBy('key');

    expect($sentBack->getArrayCopy())->toBe(['api' => [null, "The test of all parts together failed:\n{$summary}"]])
        ->and($result->content)->toBe('Recorded. Sent back to Api. The test runs again when their pull requests are open. Site cannot be sent back: ask the person what to do.')
        ->and($plan->refresh()->joint_test_state)->toBe(JointTestState::Waiting)
        ->and($plan->joint_test_summary)->toBe($summary)
        ->and($parts->map->send_backs->all())->toBe(['api' => 1, 'site' => 2, 'docs' => 0])
        ->and($parts['api']->sent_back_sha)->toBe('first-api')
        ->and($parts['api']->sent_back_at)->not->toBeNull();
});

it('tests again once a part that was sent back has pushed something new', function () {
    ['parent' => $parent, 'plan' => $plan, 'children' => $children] = testablePlan();
    checkJointTest($plan);
    planJointReport($parent, ['passed' => false, 'summary' => 'Broken.', 'must_change' => ['api']]);
    stopTurnOf($parent);

    expect(checkJointTest($plan)->joint_test_state)->toBe(JointTestState::Waiting)
        ->and(ThreadTurns::activeTurn($children['api']))->not->toBeNull();

    stopTurnOf($children['api']);

    $children['api']->primaryRepository()->first()->update(['last_pushed_sha' => 'second-api']);

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and($plan->parts()->whereNotNull('sent_back_at')->exists())->toBeFalse()
        ->and(jointTestCount($parent))->toBe(2);
});

it('asks the new owner once the person who asked for the plan handed the thread on', function () {
    ['parent' => $parent, 'plan' => $plan, 'priya' => $priya] = testablePlan(plan: ['joint_test_state' => JointTestState::Running, 'joint_test_tries' => 2]);
    $parent->update(['owner_user_id' => User::factory()->create(['name' => 'Sam Lee'])->id, 'former_owner_ids' => [$priya->id]]);
    $told = recordJointTestPushes();

    checkJointTest($plan);

    expect($told->getArrayCopy())->toBe(['NeedsYou: Sam Lee: The test of all parts ended twice without a result.']);
});

it('asks the person when a part that was sent back pushes nothing new for two minutes, and goes on if it pushes later', function () {
    ['parent' => $parent, 'plan' => $plan, 'children' => $children] = testablePlan();
    jointTestTurn($parent);
    fakeSendBack();
    $told = recordJointTestPushes();
    planJointReport($parent, ['passed' => false, 'summary' => 'api sends nothing.']);
    stopTurnOf($parent);
    TaskRun::query()->where('thread_id', $children['api']->id)->update(['finished_at' => now()->subSeconds(119)]);

    expect(checkJointTest($plan)->joint_test_state)->toBe(JointTestState::Waiting);

    TaskRun::query()->where('thread_id', $children['api']->id)->update(['finished_at' => now()->subMinutes(2)]);
    // Commits that wait for the owner to publish them count as pushed.
    $children['api']->forceFill(['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE])->save();

    expect(checkJointTest($plan)->joint_test_state)->toBe(JointTestState::Waiting);

    $children['api']->forceFill(['unpushed_commits_error' => null])->save();
    $this->artisan('yak:deliver-stack-results')->assertSuccessful();
    checkJointTest($plan);

    expect($plan->joint_test_state)->toBe(JointTestState::Failed)
        ->and($plan->joint_test_summary)->toBe('The test of all parts cannot run again: Api pushed nothing new.')
        ->and($told->getArrayCopy())->toBe(['NeedsYou: Priya Shah: The test of all parts cannot run again: Api pushed nothing new.']);

    $children['api']->primaryRepository()->first()->update(['last_pushed_sha' => 'second-api']);

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running);
});

it('fails without a send-back when no part can take the work, and tests again after the named part pushed', function (Closure $block, int $sendBacks) {
    $family = testablePlan();
    ['parent' => $parent, 'plan' => $plan, 'children' => $children] = $family;
    jointTestTurn($parent);
    $block($family);

    $result = planJointReport($parent, ['passed' => false, 'summary' => 'api sends nothing.']);

    expect($result->content)->toBe('Api cannot be sent back (tried twice already, at work, or closed). Tell the person what failed and ask what to do.')
        ->and($plan->refresh()->joint_test_state)->toBe(JointTestState::Failed)
        ->and($plan->parts()->where('key', 'api')->value('send_backs'))->toBe($sendBacks);

    stopTurnOf($parent);
    TaskRun::query()->where('thread_id', $children['api']->id)->update(['turn_state' => TurnState::Completed]);

    expect(checkJointTest($plan)->joint_test_state)->toBe(JointTestState::Failed);

    $children['api']->primaryRepository()->first()->update(['last_pushed_sha' => 'second-api']);

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running);
})->with([
    'tried twice' => [fn (array $family) => $family['plan']->parts()->where('key', 'api')->update(['send_backs' => 2]), 2],
    'at work on something else' => [fn (array $family) => app(ThreadTurns::class)->start($family['children']['api']->headTask(), 'Rename the column', null, null), 0],
    'the send-back is refused' => [fn () => fakeSendBack(isTaken: false), 0],
]);

it('records a failure that names no part without sending anybody back', function () {
    ['parent' => $parent, 'plan' => $plan] = testablePlan();
    jointTestTurn($parent);

    expect(planJointReport($parent, ['passed' => false, 'summary' => 'The rapid sites are slow.'])->content)
        ->toBe('Recorded as failed, and no part goes back to work. Tell the person what failed, or report again with the keys of the parts that must change in must_change.')
        ->and($plan->refresh()->joint_test_state)->toBe(JointTestState::Failed);
});

it('gives a part that a person runs again its tries back and tests after its push', function () {
    ['parent' => $parent, 'plan' => $plan, 'priya' => $priya, 'children' => $children] = testablePlan();
    $plan->parts()->where('key', 'api')->update(['send_backs' => 2]);
    jointTestTurn($parent);
    planJointReport($parent, ['passed' => false, 'summary' => 'api sends nothing.']);
    stopTurnOf($parent);
    $api = $children['api'];
    $api->forceFill(['model' => 'sonnet'])->save();
    TaskRun::query()->where('thread_id', $api->id)->update(['turn_state' => TurnState::Failed]);

    app(StackActions::class)->rerun($api->fresh(), $priya, isPersonRequest: true);

    expect($plan->parts()->where('key', 'api')->value('send_backs'))->toBe(0);

    stopTurnOf($api);
    $api->primaryRepository()->first()->update(['last_pushed_sha' => 'second-api']);

    expect(checkJointTest($plan)->joint_test_state)->toBe(JointTestState::Running);
});

it('does not wait for a part that was dropped or needed no change', function (Closure $end) {
    ['parent' => $parent, 'plan' => $plan, 'children' => $children] = testablePlan(['api', 'site', 'docs']);
    $children['docs']->repositories()->update(['pull_request_url' => null, 'pull_request_number' => null, 'pull_request_state' => null, 'last_pushed_sha' => null]);

    expect(checkJointTest($plan)->joint_test_state)->toBeNull();

    $end($children['docs']);

    expect(checkJointTest($plan)->joint_test_state)->toBe(JointTestState::Running)
        ->and(TaskRun::query()->where('thread_id', $parent->id)->sole()->prompt)->not->toContain('yak/plan/docs');
})->with([
    'dropped' => [fn (Thread $docs) => $docs->forceFill(['status' => 'closed', 'close_reason' => 'dropped'])->save()],
    'no change' => [fn (Thread $docs) => $docs->tasks()->update(['status' => TaskStatus::Success])],
]);

it('is due again when an ended plan gets a new part, but not for the same parts', function (JointTestState $ended) {
    ['parent' => $parent, 'plan' => $plan] = testablePlan(plan: ['joint_test_state' => $ended, 'joint_test_summary' => 'Done.']);
    $plan->parts()->where('key', 'api')->sole()->mustPushAgain();
    $same = array_map(fn (string $key): array => planPart($key), ['api', 'site']);

    proposePlan($parent, $same);
    expect($plan->refresh()->joint_test_state)->toBe($ended);

    proposePlan($parent, [...$same, planPart('docs')]);

    expect($plan->refresh()->joint_test_state)->toBeNull()
        ->and($plan->joint_test_summary)->toBeNull()
        ->and($plan->parts()->whereNotNull('sent_back_at')->exists())->toBeFalse()
        // The new part has no pull request yet.
        ->and(checkJointTest($plan)->joint_test_state)->toBeNull();

    $docs = partThreads($parent)['docs'];
    TaskRun::factory()->create(['thread_id' => $docs->id, 'yak_task_id' => $docs->tasks()->sole()->id, 'turn_state' => TurnState::Completed]);
    $docs->primaryRepository()->first()->update(['last_pushed_sha' => 'first-docs', 'pull_request_number' => 9, 'pull_request_url' => 'https://github.com/acme/app/pull/9', 'pull_request_state' => 'open']);
    $this->artisan('yak:deliver-stack-results')->assertSuccessful();

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and(jointTestCount($parent))->toBe(1);
})->with(['passed' => JointTestState::Passed, 'failed' => JointTestState::Failed]);

it('tests a part that the test turn itself added, unless it needed no change', function (bool $needsNoChange) {
    ['parent' => $parent, 'plan' => $plan] = testablePlan();
    checkJointTest($plan);
    proposePlan($parent, [planPart('docs')]);

    if ($needsNoChange) {
        partThreads($parent)['docs']->tasks()->update(['status' => TaskStatus::Success]);
    }

    $answer = planJointReport($parent, ['passed' => true, 'summary' => 'They work together.'])->content;

    expect($answer)->toBe($needsNoChange ? 'Recorded: the parts work together.' : 'Recorded for the parts that were ready. The plan has new parts since, so the test of all parts runs again when they have their pull requests.')
        ->and($plan->refresh()->joint_test_state)->toBe($needsNoChange ? JointTestState::Passed : null);
})->with(['needs a change' => false, 'needed no change' => true]);

it('says that the summary can end up in public only when a part works in a public repository', function (bool $isPublic) {
    ['parent' => $parent, 'plan' => $plan, 'children' => $children] = testablePlan();

    if ($isPublic) {
        Thread::query()->whereKey($children['site']->id)->update(['has_public_repo_limits' => true]);
    }

    checkJointTest($plan);

    expect(str_contains(TaskRun::query()->where('thread_id', $parent->id)->sole()->prompt, 'The work of `site` is in a public repository, so the summary can end up in public. Leave out everything private'))->toBe($isPublic);
})->with(['public part' => true, 'private parts' => false]);

it('adds and removes the column of the joint test tries, also when it runs twice', function () {
    $migration = require database_path('migrations/2026_12_31_000013_add_joint_test_tries_to_thread_plans.php');

    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('thread_plans', 'joint_test_tries'))->toBeFalse();

    $migration->up();
    $migration->up();
    expect(Schema::hasColumn('thread_plans', 'joint_test_tries'))->toBeTrue();
});
