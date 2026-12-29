<?php

use App\Enums\ThreadVisibility;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Models\ThreadPlan;
use App\Models\User;
use App\Services\Plans\PlanChecklist;
use App\Services\Plans\ThreadPlans;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/PlanFamilyHelpers.php';

/**
 * A waiting plan that Priya asked for; nobody else has worked in the thread.
 *
 * @return array{0: Thread, 1: ThreadPlan, 2: User}
 */
function waitingPlanOfPriya(): array
{
    $parent = planParent();
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    app(ThreadParticipants::class)->record($parent, $priya);
    proposePlan($parent, [planPart('api'), planPart('site')], ['wait_for_approval' => true]);
    $plan = ThreadPlan::query()->sole();
    $plan->update(['requested_by_user_id' => $priya->id]);
    $plan->parts()->update(['requested_by_user_id' => $priya->id]);

    return [$parent, $plan, $priya];
}

it('starts once when two people press Start, for the person who asked for the plan', function () {
    [$parent, $plan, $priya] = waitingPlanOfPriya();
    [$sam, $jane] = [User::factory()->create(['name' => 'Sam Lee']), User::factory()->create()];

    $this->actingAs($sam)->post(route('threads.plan.start', $parent))->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($jane)->post(route('threads.plan.start', $parent))->assertRedirect()->assertSessionHasNoErrors();

    expect($plan->refresh()->started_by_user_id)->toBe($sam->id)
        ->and($plan->requested_by_user_id)->toBe($priya->id)
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->count())->toBe(2)
        ->and(array_map(fn (Thread $child): int => $child->headTask()->started_by_user_id, partThreads($parent)))->toBe(['api' => $priya->id, 'site' => $priya->id])
        ->and(threadActions($parent))->toBe(['Sam Lee plan.started']);
});

it('changes and leaves out parts before the start, and answers with a sentence once a part has started', function () {
    [$parent, $plan] = waitingPlanOfPriya();
    $person = User::factory()->create();

    $this->actingAs($person)->patch(route('threads.plan.parts.update', [$parent, 'api']), ['model' => 'opus', 'effort' => 'high'])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($person)->delete(route('threads.plan.parts.destroy', [$parent, 'site']))->assertRedirect();
    $this->actingAs($person)->patch(route('threads.plan.parts.update', [$parent, 'api']), ['model' => 'nonsense'])->assertSessionHasErrors('model');

    expect($plan->parts()->where('key', 'api')->sole()->only(['model', 'effort']))->toBe(['model' => 'opus', 'effort' => 'high'])
        ->and($plan->parts()->where('key', 'site')->value('left_out_at'))->not->toBeNull();

    $this->actingAs($person)->post(route('threads.plan.start', $parent));

    $this->actingAs($person)->patch(route('threads.plan.parts.update', [$parent, 'api']), ['model' => 'haiku'])->assertRedirect()->assertSessionHas('error', 'This part has started already.');
    $this->actingAs($person)->delete(route('threads.plan.parts.destroy', [$parent, 'api']))->assertRedirect()->assertSessionHas('error', 'This part has started already.');
});

it('says so when a thread has no plan', function () {
    $parent = planParent();

    $this->actingAs(User::factory()->create())->post(route('threads.plan.start', $parent))->assertRedirect()->assertSessionHas('error', 'This thread has no plan.');
});

it('records the first act of a second person on a plan or a checklist, and nothing for a person alone', function (Closure $act, string $kind) {
    [$parent, , $priya] = waitingPlanOfPriya();
    app(PlanChecklist::class)->set($parent, ['items' => [['text' => 'Read the diff', 'target' => 'files'], ['text' => 'Open the preview', 'target' => 'preview']]]);

    $this->actingAs($priya)->patch(route('threads.checklist.update', [$parent, 2]), ['done' => true])->assertRedirect();

    expect(ThreadPlan::query()->sole()->checklist[1]['doneByUserId'])->toBe($priya->id)
        ->and(threadActions($parent))->toBe([])
        ->and($parent->refresh()->shared_work_started_at)->toBeNull();

    $act($this->actingAs(User::factory()->create(['name' => 'Sam Lee'])), $parent);

    expect(threadActions($parent))->toBe(["Sam Lee {$kind}"])
        ->and($parent->refresh()->shared_work_started_at)->not->toBeNull();
})->with([
    'start' => [fn ($test, Thread $thread) => $test->post(route('threads.plan.start', $thread)), 'plan.started'],
    'change a part' => [fn ($test, Thread $thread) => $test->patch(route('threads.plan.parts.update', [$thread, 'api']), ['model' => 'opus']), 'plan.part_changed'],
    'leave a part out' => [fn ($test, Thread $thread) => $test->delete(route('threads.plan.parts.destroy', [$thread, 'api'])), 'plan.part_left_out'],
    'tick' => [fn ($test, Thread $thread) => $test->patch(route('threads.checklist.update', [$thread, 1]), ['done' => true]), 'checklist.ticked'],
]);

it('keeps the right person on a part that is tried again and on a part added later, and names nobody for a plan that starts by itself', function () {
    $parent = planParent();
    [$priya, $sam] = [User::factory()->create(['name' => 'Priya Shah']), User::factory()->create(['name' => 'Sam Lee'])];
    app(ThreadParticipants::class)->record($parent, $priya);
    app(ThreadParticipants::class)->record($parent, $sam);
    $plans = app(ThreadPlans::class);
    $plans->propose($parent, null, ['parts' => [planPart('api')]], $priya);
    $plan = ThreadPlan::query()->sole();

    expect($plan->started_by_user_id)->toBeNull()->and(threadActions($parent))->toBe([]);

    $plan->parts()->update(['child_thread_id' => null, 'start_error' => 'Yak could not start this part. Try again.']);
    Thread::query()->where('name', 'api')->update(['spawn_key' => null, 'name' => 'old api']);
    $this->actingAs($sam)->post(route('threads.plan.parts.retry', [$parent, 'api']))->assertRedirect();
    $plans->propose($parent, null, ['parts' => [planPart('docs')]], $sam);

    expect(partThreads($parent)['api']->headTask()->started_by_user_id)->toBe($priya->id)
        ->and(partThreads($parent)['docs']->headTask()->started_by_user_id)->toBe($sam->id)
        ->and($plan->refresh()->requested_by_user_id)->toBe($priya->id);
});

it('answers every plan route of a hidden thread like a missing one', function () {
    $parent = planParent(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id]);
    $note = ThreadNote::factory()->create(['thread_id' => $parent->id]);
    $this->actingAs(User::factory()->create());

    foreach ([
        ['post', route('threads.plan.start', $parent)],
        ['patch', route('threads.plan.parts.update', [$parent, 'api'])],
        ['delete', route('threads.plan.parts.destroy', [$parent, 'api'])],
        ['post', route('threads.plan.parts.retry', [$parent, 'api'])],
        ['patch', route('threads.checklist.update', [$parent, 1])],
        ['post', route('threads.notes.send-now', [$parent, $note->id])],
    ] as [$method, $url]) {
        $this->{$method}($url, ['done' => true, 'send_key' => (string) Str::uuid()])->assertNotFound();
    }
});
