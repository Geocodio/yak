<?php

use App\Enums\ThreadVisibility;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\User;
use App\Services\Plans\PlanChecklist;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/PlanHelpers.php';

it('two people press Start at the same moment: one wins and the other sees the new state', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('site')], ['wait_for_approval' => true]);
    [$first, $second] = [User::factory()->create(), User::factory()->create()];

    $this->actingAs($first)->post(route('threads.plan.start', $parent))->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($second)->post(route('threads.plan.start', $parent))->assertRedirect()->assertSessionHasNoErrors();

    expect(ThreadPlan::query()->sole()->started_by_user_id)->toBe($first->id)
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->count())->toBe(2);
});

it('a change to a part that started meanwhile answers with a sentence, not an error page', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api')]);

    $this->actingAs(User::factory()->create())->patch(route('threads.plan.parts.update', [$parent, 'api']), ['model' => 'opus'])->assertRedirect()->assertSessionHas('error', 'This part has started already.');
    $this->actingAs(User::factory()->create())->delete(route('threads.plan.parts.destroy', [$parent, 'api']))->assertRedirect()->assertSessionHas('error', 'This part has started already.');
});

it('a person changes a part before the start and leaves one out', function () {
    $parent = planParent();
    proposePlan($parent, [planPart('api'), planPart('site')], ['wait_for_approval' => true]);
    $person = User::factory()->create();

    $this->actingAs($person)->patch(route('threads.plan.parts.update', [$parent, 'api']), ['model' => 'opus', 'effort' => 'high'])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($person)->delete(route('threads.plan.parts.destroy', [$parent, 'site']))->assertRedirect();
    $this->actingAs($person)->patch(route('threads.plan.parts.update', [$parent, 'api']), ['model' => 'nonsense'])->assertSessionHasErrors('model');

    $plan = ThreadPlan::query()->sole();

    expect($plan->parts()->where('key', 'api')->first()->only(['model', 'effort']))->toBe(['model' => 'opus', 'effort' => 'high'])
        ->and($plan->parts()->where('key', 'site')->value('left_out_at'))->not->toBeNull();
});

it('a tick on the checklist records who did it', function () {
    $parent = planParent();
    app(PlanChecklist::class)->set($parent, ['items' => [['text' => 'Read the diff', 'target' => 'files']]]);
    $person = User::factory()->create(['name' => 'Jane Cooper']);

    $this->actingAs($person)->patch(route('threads.checklist.update', [$parent, 1]), ['done' => true])->assertRedirect();

    expect(ThreadPlan::query()->sole()->checklist[0]['doneByUserId'])->toBe($person->id);
});

it('a hidden thread answers every plan route like a missing one', function () {
    $owner = User::factory()->create();
    $parent = planParent(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    $stranger = User::factory()->create();

    foreach ([
        ['post', route('threads.plan.start', $parent)],
        ['patch', route('threads.plan.parts.update', [$parent, 'api'])],
        ['delete', route('threads.plan.parts.destroy', [$parent, 'api'])],
        ['post', route('threads.plan.parts.retry', [$parent, 'api'])],
        ['patch', route('threads.checklist.update', [$parent, 1])],
        ['post', route('threads.notes.send-now', [$parent, 5])],
    ] as [$method, $url]) {
        $this->actingAs($stranger)->{$method}($url, ['done' => true, 'send_key' => (string) Str::uuid()])->assertStatus(404);
    }
});
