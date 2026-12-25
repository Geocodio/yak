<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\DecisionPick;
use App\Enums\DecisionState;
use App\Enums\JointTestState;
use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageKind;
use App\Events\ThreadEventBroadcast;
use App\Http\Resources\Redesign\ThreadChecklistData;
use App\Http\Resources\ThreadDecisionData;
use App\Jobs\OfferChoiceJob;
use App\Models\Artifact;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Plans\JointTest;
use App\Services\Plans\PlanChecklist;
use App\Services\Plans\ThreadPlans;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackText;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Decisions\DecisionText;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../../Support/PlanHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

function toolCall(Thread $thread, string $tool, array $input, string $callId = 'c1'): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall($callId, $tool, $input));
}

it('the runner sends a plan twice after a restart and nothing runs twice', function () {
    [$thread] = runningTurnFor();
    $parent = planParent();
    $thread->forceFill(['repo' => 'acme/app', 'branch' => 'yak/plan'])->save();
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Primary]);
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $line = ['type' => 'yak.tool_call', 'call_id' => '11111111-1111-4111-8111-111111111111', 'tool' => 'propose_plan', 'input' => ['headline' => 'Add the export', 'parts' => [planPart('api'), planPart('site')]]];

    pushRunnerLine($thread, 1, $line);
    pushRunnerLine($thread, 2, $line);
    pushRunnerLine($thread, 3, [...$line, 'call_id' => '22222222-2222-4222-8222-222222222222']);

    expect(Thread::query()->where('parent_thread_id', $thread->id)->count())->toBe(2)
        ->and(ThreadPlan::query()->where('thread_id', $thread->id)->count())->toBe(1);
});

it('the checklist keeps three items', function () {
    $thread = planParent();

    $result = toolCall($thread, 'set_checklist', ['items' => array_map(fn (int $number): array => ['text' => "Check {$number}", 'target' => 'files'], range(1, 5))]);

    expect($result->isError)->toBeFalse()
        ->and(ThreadPlan::query()->where('thread_id', $thread->id)->sole()->checklist)->toHaveCount(3)
        ->and(toolCall($thread, 'set_checklist', ['items' => [['text' => 'Nope', 'target' => 'nowhere']]])->isError)->toBeTrue();
});

it('a tick stores who did it', function () {
    $thread = planParent();
    toolCall($thread, 'set_checklist', ['items' => [['text' => 'Send an invite on the preview', 'target' => 'preview'], ['text' => 'Read the diff', 'target' => 'files']]]);
    [$priya, $sam] = [User::factory()->create(['name' => 'Priya Shah']), User::factory()->create(['name' => 'Sam Lee'])];

    app(PlanChecklist::class)->tick($thread, 1, true, $priya);
    app(PlanChecklist::class)->tick($thread, 1, true, $sam);

    $items = ThreadChecklistData::for($thread->refresh(), $sam);

    expect($items[0]['isDone'])->toBeTrue()
        ->and($items[0]['doneBy'])->toBe('Priya Shah')
        ->and($items[1]['isDone'])->toBeFalse()
        ->and($items[1]['doneBy'])->toBeNull();

    app(PlanChecklist::class)->tick($thread, 1, false, $sam);

    expect(ThreadChecklistData::for($thread->refresh(), $sam)[0]['isDone'])->toBeFalse();
});

it('a target without a page has no button', function () {
    $thread = planParent();
    toolCall($thread, 'set_checklist', ['items' => [
        ['text' => 'Open the pull request', 'target' => 'pull_request'],
        ['text' => 'Watch the video', 'target' => 'walkthrough'],
        ['text' => 'Answer the question', 'target' => 'question'],
    ]]);

    $items = ThreadChecklistData::for($thread->refresh(), User::factory()->create());

    expect(array_column($items, 'href'))->toBe([null, null, null]);

    ThreadRepository::query()->where('thread_id', $thread->id)->update(['pull_request_url' => 'https://github.com/acme/app/pull/3', 'pull_request_number' => 3]);
    $thread->forceFill(['open_questions' => [['text' => 'Which one?']]])->save();

    expect(array_column(ThreadChecklistData::for($thread->refresh(), User::factory()->create()), 'href'))->toBe(['https://github.com/acme/app/pull/3', null, '#question']);
});

it('a button opens the panel of the sub-thread that did the work, and the list ends with the last open pull request', function () {
    [$parent] = plannedFamily();
    [$api, $site] = Thread::query()->where('parent_thread_id', $parent->id)->orderBy('id')->get()->all();
    $api->forceFill(['sandbox_state' => ThreadSandboxState::Destroyed])->save();
    toolCall($parent, 'set_checklist', ['items' => [
        ['text' => 'Read the page', 'target' => 'files', 'repo' => 'acme/website'],
        ['text' => 'Open the preview', 'target' => 'preview'],
        ['text' => 'Read the API', 'target' => 'files'],
    ]]);
    $viewer = User::factory()->create();
    $items = ThreadChecklistData::for($parent->refresh(), $viewer);

    expect(array_column($items, 'threadId'))->toBe([$site->public_id, $site->public_id, $api->public_id])
        ->and(array_column($items, 'href'))->toBe(['#files', '#preview', '#files']);

    ThreadRepository::query()->where('thread_id', $api->id)->update(['pull_request_state' => 'merged']);
    expect(ThreadChecklistData::for($parent->refresh(), $viewer))->toHaveCount(3);

    ThreadRepository::query()->where('thread_id', $site->id)->update(['pull_request_state' => 'closed']);
    expect(ThreadChecklistData::for($parent->refresh(), $viewer))->toBe([]);
});

it('the list stays while a part still works on its pull request after the others are merged', function () {
    [$parent] = plannedFamily(isOpen: false);
    [$api, $site] = Thread::query()->where('parent_thread_id', $parent->id)->orderBy('id')->get()->all();
    toolCall($parent, 'set_checklist', ['items' => [['text' => 'Read the page', 'target' => 'files']]]);
    $viewer = User::factory()->create();
    ThreadRepository::query()->where('thread_id', $api->id)->update(['pull_request_url' => 'https://github.com/acme/app/pull/1', 'pull_request_number' => 1, 'pull_request_state' => 'merged']);

    expect(ThreadChecklistData::for($parent->refresh(), $viewer))->toHaveCount(1);

    $site->tasks()->update(['status' => TaskStatus::Success]);
    expect(ThreadChecklistData::for($parent->refresh(), $viewer))->toBe([]);
});

/**
 * A started plan with two parts whose pull requests are open when `$isOpen` is true.
 *
 * @return array{0: Thread, 1: ThreadPlan}
 */
function plannedFamily(bool $isOpen = true, bool $needsJointTest = true): array
{
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('site', ['repo' => 'acme/website'])], ['needs_joint_test' => $needsJointTest]);

    if ($isOpen) {
        foreach (Thread::query()->where('parent_thread_id', $parent->id)->get() as $index => $child) {
            ThreadRepository::query()->where('thread_id', $child->id)->update(['pull_request_url' => "https://github.com/acme/app/pull/{$index}", 'pull_request_number' => $index + 1, 'pull_request_state' => 'open']);
        }
    }

    return [$parent, ThreadPlan::query()->sole()];
}

it('the joint test starts once when all pull requests are open, for the person who asked', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    $parent = planParent();
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    proposePlan($parent, [planPart('api'), planPart('site')], ['needs_joint_test' => true, 'wait_for_approval' => true]);
    $plan = ThreadPlan::query()->sole();
    $plan->update(['requested_by_user_id' => $priya->id]);
    app(ThreadPlans::class)->start($plan, $priya);

    foreach (Thread::query()->where('parent_thread_id', $parent->id)->get() as $index => $child) {
        expect($plan->refresh()->joint_test_state)->toBeNull();
        // The saved row of the last pull request starts the test; the first one does not.
        ThreadRepository::query()->where('thread_id', $child->id)->first()->update(['pull_request_url' => "https://github.com/acme/app/pull/{$index}", 'pull_request_number' => $index + 1]);
    }

    app(JointTest::class)->checkStart($plan->refresh());
    $run = TaskRun::query()->where('thread_id', $parent->id)->sole();

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and($run->driver_user_id)->toBe($priya->id)
        ->and($run->prompt)->toContain('report_joint_test')
        ->and(StackText::line((string) ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('source', PendingSteeringMessage::STACK_SOURCE)->where('kind', TurnMessageKind::Steer)->sole()->text))->toBe('Test of all parts together');
});

it('a sent-back part that pushes again starts the joint test again', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    [$parent, $plan] = plannedFamily();
    $plan->forceFill(['joint_test_state' => JointTestState::Waiting])->save();

    ThreadRepository::query()->where('thread_id', Thread::query()->where('name', 'api')->value('id'))->first()->update(['last_pushed_sha' => 'abc123']);

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and(TaskRun::query()->where('thread_id', $parent->id)->sole()->prompt)->toContain('report_joint_test');
});

it('independent parts skip the joint test', function () {
    $turns = Mockery::mock(ThreadTurns::class);
    $turns->shouldReceive('start')->never();
    app()->instance(ThreadTurns::class, $turns);
    [, $plan] = plannedFamily(needsJointTest: false);

    app(JointTest::class)->checkStart($plan);

    expect($plan->refresh()->joint_test_state)->toBeNull();
});

it('a failed joint test sends the part back inside the two-try limit', function () {
    [$parent, $plan] = plannedFamily();
    jointTestTurn($parent);
    $api = Thread::query()->where('name', 'api')->sole();
    $site = Thread::query()->where('name', 'site')->sole();
    ThreadPlanPart::query()->where('child_thread_id', $site->id)->update(['send_backs' => 2]);
    $sentBack = [];
    $stack = Mockery::mock(StackActions::class);
    $stack->shouldReceive('rerun')->andReturnUsing(function (Thread $child, $actor, ?string $brief, ?string $errorText) use (&$sentBack): bool {
        $sentBack[$child->name] = [$brief, $errorText];

        return true;
    });
    app()->instance(StackActions::class, $stack);

    $result = toolCall($parent, 'report_joint_test', ['passed' => false, 'summary' => 'The export button of api sends nothing, and site shows an empty list.']);

    expect($sentBack)->toBe(['api' => [null, "The test of all parts together failed:\nThe export button of api sends nothing, and site shows an empty list."]])
        ->and($result->content)->toContain('Sent back to Api')->toContain('Site cannot be sent back')
        ->and($plan->refresh()->joint_test_state)->toBe(JointTestState::Waiting)
        ->and(ThreadPlanPart::query()->where('child_thread_id', $api->id)->value('send_backs'))->toBe(1);
});

it('a passed joint test is recorded and a repeat report changes nothing', function () {
    [$parent, $plan] = plannedFamily();
    jointTestTurn($parent);

    toolCall($parent, 'report_joint_test', ['passed' => true, 'summary' => 'Both parts work together.']);
    toolCall($parent, 'report_joint_test', ['passed' => true, 'summary' => 'Both parts work together.'], 'c2');

    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Passed)
        ->and($plan->joint_test_summary)->toBe('Both parts work together.')
        ->and(toolCall($parent, 'report_joint_test', ['summary' => 'x'])->isError)->toBeTrue();
});

function sharedPage(Thread $thread, string $name): Artifact
{
    return Artifact::factory()->shared()->create(['yak_task_id' => $thread->headTask()->id, 'filename' => $name]);
}

it('offer_choice opens the variants view for one person', function () {
    $thread = planParent();
    sharedPage($thread, 'board-grouped.html');
    sharedPage($thread, 'board-columns.html');
    sharedPage($thread, 'other.html');
    $input = ['question' => 'Which board do you want?', 'first' => ['title' => 'Grouped', 'path' => 'board-grouped.html'], 'second' => ['title' => 'Columns', 'path' => 'board-columns.html']];

    $result = toolCall($thread, 'offer_choice', $input);
    $repeat = toolCall($thread, 'offer_choice', $input, 'c2');
    $decision = ThreadDecision::query()->sole();

    expect($result->isError)->toBeFalse()->and($repeat->isError)->toBeFalse()
        ->and($decision->kind)->toBe('choice')
        ->and($decision->state)->toBe(DecisionState::Variants)
        ->and($decision->reason)->toBe('Which board do you want?')
        ->and($thread->refresh()->queue_paused_reason)->toBeNull()
        ->and(ThreadDecisionData::for($thread, $decision))->toMatchArray(['kind' => 'choice', 'titles' => ['a' => 'Grouped', 'b' => 'Columns'], 'variants' => ['a' => 'board-grouped.html', 'b' => 'board-columns.html']])
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'decision')->exists())->toBeTrue()
        ->and(toolCall($thread, 'offer_choice', [...$input, 'second' => ['title' => 'Other', 'path' => 'other.html']], 'c3')->content)->toContain('A choice is open already');
});

it('offer_choice reaches the open pages at once', function () {
    $thread = planParent();
    sharedPage($thread, 'a.html');
    sharedPage($thread, 'b.html');
    Event::fake([ThreadEventBroadcast::class]);

    toolCall($thread, 'offer_choice', ['question' => 'Which?', 'first' => ['title' => 'A', 'path' => 'a.html'], 'second' => ['title' => 'B', 'path' => 'b.html']]);

    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->type === 'decision');
});

/**
 * A running turn that has just written the given pages and calls offer_choice on them in the same message.
 *
 * @param  array<string, string|null>  $pages  file name to content; null when the file is not in the sandbox
 */
function offerFreshPages(array $pages, string $folder = ''): Thread
{
    planParent();
    Storage::fake('artifacts');
    [$thread] = runningTurnFor();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test'])->save();
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Primary]);
    YakTask::factory()->create(['thread_id' => $thread->id]);
    $sandboxes = app(SandboxManager::class);

    foreach ($pages as $content) {
        $sandboxes->queueExecResult($content === null ? Process::result(exitCode: 1) : Process::result(strlen($content) . "\n/tmp/yak-pull.test"));
        $content === null || $sandboxes->queueExecResult(Process::result(base64_encode($content)));
        $content === null || $sandboxes->queueExecResult(Process::result());
    }

    [$first, $second] = array_keys($pages);
    pushRunnerLine($thread, 1, ['type' => 'yak.tool_call', 'call_id' => '11111111-1111-4111-8111-111111111111', 'tool' => 'offer_choice', 'input' => ['question' => 'Which?', 'first' => ['title' => 'Grouped', 'path' => $folder . $first], 'second' => ['title' => 'Columns', 'path' => $folder . $second]]]);
    Queue::assertPushed(OfferChoiceJob::class, function (OfferChoiceJob $job): bool {
        app()->call([$job, 'handle']);

        return true;
    });

    return $thread;
}

/** @return list<array<string, mixed>> */
function toolAnswers(Thread $thread): array
{
    return array_values(array_filter(app(BrokerStreams::class)->commands("threads:{$thread->id}"), fn (array $command): bool => $command['type'] === 'tool_result'));
}

it('offer_choice offers pages that Claude has only just written, by name or by path', function (string $folder) {
    $thread = offerFreshPages(['a.html' => '<h1>Grouped</h1>', 'b.html' => '<h1>Columns</h1>'], $folder);

    expect(ThreadDecision::query()->sole()->choice_options)->toMatchArray(['a' => ['title' => 'Grouped', 'path' => 'a.html'], 'b' => ['title' => 'Columns', 'path' => 'b.html']])
        ->and(Artifact::query()->shared()->pluck('filename')->sort()->values()->all())->toBe(['a.html', 'b.html'])
        ->and(toolAnswers($thread))->toHaveCount(1)
        ->and(toolAnswers($thread)[0]['is_error'])->toBeFalse();
})->with(['', '.yak-artifacts/shared/', '/workspace/.yak-artifacts/shared/']);

it('offer_choice names the page that is not in the sandbox either', function () {
    $thread = offerFreshPages(['a.html' => '<h1>Grouped</h1>', 'b.html' => null]);

    expect(ThreadDecision::query()->count())->toBe(0)
        ->and(toolAnswers($thread))->toHaveCount(1)
        ->and(toolAnswers($thread)[0]['is_error'])->toBeTrue()
        ->and(toolAnswers($thread)[0]['content'])->toContain('Not found in .yak-artifacts/shared/: b.html.');
});

it('the pick is sent as that person\'s message', function () {
    $thread = planParent();
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    sharedPage($thread, 'a.html');
    sharedPage($thread, 'b.html');
    toolCall($thread, 'offer_choice', ['question' => 'Which?', 'first' => ['title' => 'Grouped', 'path' => 'a.html'], 'second' => ['title' => 'Columns', 'path' => 'b.html']]);
    $decision = ThreadDecision::query()->sole();
    $runner = Mockery::mock(QueuedMessageRunner::class);
    $runner->shouldReceive('startNext')->once();
    app()->instance(QueuedMessageRunner::class, $runner);

    $settled = app(ThreadDecisions::class)->pick($thread, $decision, $priya, DecisionPick::B, null);
    $message = PendingSteeringMessage::query()->where('author_user_id', $priya->id)->latest('id')->first();

    expect($settled->state)->toBe(DecisionState::Settled)
        ->and($settled->pick)->toBe(DecisionPick::B)
        ->and($message?->text)->toBe('Use Columns.')
        ->and($message?->decision)->toMatchArray(['role' => 'pick', 'pick' => 'b', 'kind' => 'choice', 'variantB' => 'b.html'])
        ->and(DecisionText::forClaude($message->decision))->toContain('picked Columns (b.html)');
});

it('the joint test says that its summary can end up in public only when a part works in a public repo', function (bool $isPublic) {
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    $parent = planParent();
    Repository::factory()->public()->create(['slug' => 'acme/open', 'is_active' => true]);
    proposePlan($parent, [planPart('api'), planPart('cli', ['repo' => $isPublic ? 'acme/open' : 'acme/website'])], ['needs_joint_test' => true]);

    foreach (Thread::query()->where('parent_thread_id', $parent->id)->get() as $index => $child) {
        ThreadRepository::query()->where('thread_id', $child->id)->first()->update(['pull_request_url' => "https://github.com/acme/app/pull/{$index}", 'pull_request_number' => $index + 1]);
    }

    app(JointTest::class)->checkStart(ThreadPlan::query()->sole());
    $prompt = TaskRun::query()->where('thread_id', $parent->id)->sole()->prompt;

    expect(str_contains($prompt, 'The work of `cli` is in a public repository, so the summary can end up in public. Leave out everything private'))->toBe($isPublic);
})->with(['public part' => true, 'private parts' => false]);
