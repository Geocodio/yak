<?php

use App\Enums\JointTestState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\ThreadMessagesData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadPlan;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Plans\JointTest;
use App\Services\Plans\PlanChecklist;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\TurnRequester;
use Illuminate\Support\Collection;

require_once __DIR__ . '/../../Support/PlanHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * Priya asks for a plan in her own turn, which ends; nobody else has worked in the thread yet.
 *
 * @param  array<string, mixed>  $plan
 * @return array{0: Thread, 1: ThreadPlan, 2: User, 3: TaskRun}
 */
function planOfPriya(array $plan = ['wait_for_approval' => true, 'needs_joint_test' => true]): array
{
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    $parent = planParent();
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $run = personTurn($parent, $priya, 'Add the export');
    app(ThreadParticipants::class)->record($parent, $priya);
    proposePlan($parent, [planPart('api'), planPart('site', ['repo' => 'acme/website'])], $plan);
    $run->forceFill(['turn_state' => TurnState::Completed])->save();

    return [$parent, ThreadPlan::query()->sole(), $priya, $run];
}

function personTurn(Thread $thread, User $person, string $text): TaskRun
{
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->headTask()->id, 'turn_state' => TurnState::Running, 'driver_user_id' => $person->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => $text, 'author_user_id' => $person->id, 'author_name' => $person->name, 'source' => 'thread']);

    return $run;
}

/**
 * @return Collection<string, int|null> the person each part works for, by the name of the part
 */
function partRequesters(Thread $parent): Collection
{
    return Thread::query()->where('parent_thread_id', $parent->id)->get()
        ->mapWithKeys(fn (Thread $child): array => [$child->name => YakTask::query()->where('thread_id', $child->id)->value('started_by_user_id')])->sortKeys();
}

/**
 * @return list<string> each stored action as "name kind"
 */
function planActions(Thread $thread): array
{
    return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->orderBy('sequence')->get()
        ->map(fn (ThreadEvent $event): string => "{$event->payload['actor']['name']} {$event->payload['kind']}")->all();
}

function openPartPullRequests(Thread $parent): void
{
    foreach (Thread::query()->where('parent_thread_id', $parent->id)->get() as $index => $child) {
        ThreadRepository::query()->where('thread_id', $child->id)->first()->update(['pull_request_url' => "https://github.com/acme/app/pull/{$index}", 'pull_request_number' => $index + 1, 'pull_request_state' => 'open']);
    }
}

it('the parts work for the person who asked for the plan, also when somebody else presses Start', function () {
    [$parent, $plan, $priya] = planOfPriya();
    $sam = User::factory()->create(['name' => 'Sam Lee']);

    $this->actingAs($sam)->post(route('threads.plan.start', $parent))->assertSessionHasNoErrors();

    expect(partRequesters($parent)->all())->toBe(['api' => $priya->id, 'site' => $priya->id])
        ->and($plan->refresh()->started_by_user_id)->toBe($sam->id)
        ->and(planActions($parent))->toBe(['Sam Lee plan.started']);
});

it('a part that is tried again, and a part added later, keep the right person', function () {
    [$parent, $plan, $priya] = planOfPriya();
    $sam = User::factory()->create(['name' => 'Sam Lee']);
    $this->actingAs($sam)->post(route('threads.plan.start', $parent));
    $plan->parts()->where('key', 'site')->update(['child_thread_id' => null, 'start_error' => 'Yak could not start this part. Try again.']);
    Thread::query()->where('name', 'site')->update(['spawn_key' => null, 'name' => 'old site']);

    $this->actingAs($sam)->post(route('threads.plan.parts.retry', [$parent, 'site']));
    $run = personTurn($parent, $sam, 'Write the docs as well');
    proposePlan($parent, [planPart('docs')]);
    $run->forceFill(['turn_state' => TurnState::Completed])->save();

    expect(partRequesters($parent)->only(['api', 'docs', 'site'])->all())->toBe(['api' => $priya->id, 'docs' => $sam->id, 'site' => $priya->id])
        ->and($plan->refresh()->requested_by_user_id)->toBe($priya->id);
});

it('a plan that starts by itself names nobody as the one who pressed Start', function () {
    [$parent, $plan, $priya] = planOfPriya(['needs_joint_test' => true]);
    app(ThreadParticipants::class)->record($parent, User::factory()->create(['name' => 'Sam Lee']));

    expect($plan->started_by_user_id)->toBeNull()
        ->and(planActions($parent))->toBe([])
        ->and(partRequesters($parent)->all())->toBe(['api' => $priya->id, 'site' => $priya->id]);
});

it('the first act of a second person on a plan or a checklist leaves their name, and a person alone leaves none', function (Closure $act, string $kind) {
    [$parent, , $priya] = planOfPriya();
    app(PlanChecklist::class)->set($parent, ['items' => [['text' => 'Read the diff', 'target' => 'files'], ['text' => 'Open the preview', 'target' => 'preview']]]);

    $this->actingAs($priya)->patch(route('threads.checklist.update', [$parent, 2]), ['done' => true]);
    expect(planActions($parent))->toBe([])->and($parent->refresh()->shared_work_started_at)->toBeNull();

    $act($this->actingAs(User::factory()->create(['name' => 'Sam Lee'])), $parent);

    expect(planActions($parent))->toBe(["Sam Lee {$kind}"])
        ->and($parent->refresh()->shared_work_started_at)->not->toBeNull();
})->with([
    'start' => [fn ($test, Thread $thread) => $test->post(route('threads.plan.start', $thread)), 'plan.started'],
    'change a part' => [fn ($test, Thread $thread) => $test->patch(route('threads.plan.parts.update', [$thread, 'api']), ['model' => 'opus']), 'plan.part_changed'],
    'leave a part out' => [fn ($test, Thread $thread) => $test->delete(route('threads.plan.parts.destroy', [$thread, 'api'])), 'plan.part_left_out'],
    'tick' => [fn ($test, Thread $thread) => $test->patch(route('threads.checklist.update', [$thread, 1]), ['done' => true]), 'checklist.ticked'],
]);

it('the test of all parts runs for the person who asked for the plan, and its text is never their message', function (bool $isBusy) {
    [$parent, $plan, $priya] = planOfPriya();
    $sam = User::factory()->create(['name' => 'Sam Lee']);
    $this->actingAs($sam)->post(route('threads.plan.start', $parent));
    $running = $isBusy ? personTurn($parent, $sam, 'Explain the export') : null;

    openPartPullRequests($parent);
    app(JointTest::class)->checkStart($plan->refresh());

    if ($running !== null) {
        // Nothing waits in the queue that a person could edit or remove.
        expect($plan->refresh()->joint_test_state)->toBeNull()
            ->and(ThreadQueuedMessagesData::for($parent->refresh(), $sam))->toBe([]);

        $running->forceFill(['turn_state' => TurnState::Completed])->save();
        app(JointTest::class)->checkStart($plan->refresh());
    }

    $test = TaskRun::query()->where('thread_id', $parent->id)->latest('id')->first();
    expect($plan->refresh()->joint_test_state)->toBe(JointTestState::Running)
        ->and($test->prompt)->toContain('report_joint_test')
        ->and($test->driver_user_id)->toBe($priya->id)
        // The column holds 36 characters, also with the number of a plan years from now.
        ->and(strlen((string) ThreadTurnMessage::query()->where('task_run_id', $test->id)->value('send_key')) - strlen((string) $plan->id) + 10)->toBeLessThanOrEqual(36)
        ->and(TurnRequester::stackLineOf(ThreadTurnMessage::query()->where('task_run_id', $test->id)->orderBy('id')->get()))->toBe('Test of all parts together')
        ->and(array_column(ThreadMessagesData::for($parent->refresh()), 'text'))->toBe($isBusy ? ['Add the export', 'Explain the export'] : ['Add the export']);
})->with(['the thread is free' => false, 'a turn of somebody else runs' => true]);
