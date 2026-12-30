<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\ConnectionAuth;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Jobs\Connections\CallConnectionJob;
use App\Jobs\StartChildThreadJob;
use App\Models\Connection;
use App\Models\ConnectionCredential;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Connections\ConnectionToolRouter;
use App\Services\PullRequestDescription\DescriptionSections;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\StackActions;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\ThreadRequesters;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../Support/PlanHelpers.php';

beforeEach(function () {
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => []])]);
    $this->parent = planParent(['sandbox_container' => 'yak-thread-parent', 'sandbox_state' => ThreadSandboxState::Running]);
    $this->parent->headTask()->update(['source' => 'dashboard']);

    foreach (['jane' => 'Jane Cooper', 'priya' => 'Priya Shah', 'sam' => 'Sam Lee'] as $key => $name) {
        $this->{$key} = User::factory()->create(['name' => $name, 'github_login' => null]);
    }
});

/** A turn on the main thread, written by the person or by nobody, in which Claude proposes the parts. */
function proposedBy(object $test, ?User $person, array $parts, array $extra = ['wait_for_approval' => true]): ThreadPlan
{
    $run = TaskRun::factory()->create(['thread_id' => $test->parent->id, 'yak_task_id' => $test->parent->headTask()->id, 'turn_state' => TurnState::Running, 'driver_user_id' => $person?->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Please do it', 'author_user_id' => $person?->id, 'author_name' => $person?->name, 'source' => $person === null ? null : 'thread']);
    expect(proposePlan($test->parent, $parts, $extra)->isError)->toBeFalse();
    $run->forceFill(['turn_state' => TurnState::Completed])->save();

    return ThreadPlan::query()->sole();
}

/** Starts the first turn of the part, as the queue does. */
function startedPart(object $test, string $name): Thread
{
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $child = Thread::query()->where('parent_thread_id', $test->parent->id)->where('name', $name)->sole();
    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    return $child->refresh();
}

/** The person whose account a call to a connection with personal accounts uses, or the refusal when there is none. */
function accountUsedBy(object $test, Thread $thread): int|string
{
    if (Connection::query()->where('slug', 'reports')->doesntExist()) {
        $connection = Connection::factory()->personal()->create(['slug' => 'reports', 'auth' => ConnectionAuth::Token]);

        foreach ([$test->jane, $test->priya, $test->sam] as $person) {
            ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => $person->id, 'secret' => ['token' => "{$person->id}-token"]]);
        }
    }

    $result = app(ConnectionToolRouter::class)->handle($thread, new YakToolCall((string) Str::uuid(), 'connection_call', ['connection' => 'reports', 'tool' => 'read_report', 'arguments' => []]));

    return $result->isPending ? Queue::pushed(CallConnectionJob::class)->last()->userId : (string) $result->content;
}

/** @return list<string> */
function namesWhoAsked(Thread $thread): array
{
    return app(ThreadRequesters::class)->everyoneWhoAskedIn($thread)->pluck('name')->sort()->values()->all();
}

/** @return array<string, ?int> */
function requestersOf(ThreadPlan $plan): array
{
    return $plan->parts()->pluck('requested_by_user_id', 'key')->sortKeys()->all();
}

it('runs a brief that another person edited with their accounts, and leaves the other part alone', function () {
    $plan = proposedBy($this, $this->jane, [planPart('api'), planPart('site')]);

    $this->actingAs($this->priya)->patch(route('threads.plan.parts.update', [$this->parent, 'api']), ['brief' => 'Read the sales report and fix the totals.'])->assertSessionHasNoErrors();
    $this->actingAs($this->jane)->post(route('threads.plan.start', $this->parent))->assertSessionHasNoErrors();
    $api = startedPart($this, 'api');

    expect(accountUsedBy($this, $api))->toBe($this->priya->id)
        ->and($api->runs()->sole()->driver_user_id)->toBe($this->priya->id)
        ->and(requestersOf($plan))->toBe(['api' => $this->priya->id, 'site' => $this->jane->id])
        ->and(DescriptionSections::header($api->headTask()))->toContain('Requested by **Priya Shah** and **Jane Cooper**.')
        ->and(namesWhoAsked($api))->toBe(['Jane Cooper', 'Priya Shah']);
});

it('keeps the person of a part when another changes only its model, its order or the same brief', function () {
    proposedBy($this, $this->jane, [planPart('api'), planPart('site')]);
    $this->actingAs($this->sam)->patch(route('threads.plan.parts.update', [$this->parent, 'api']), ['model' => 'opus', 'brief' => ' Do the api work. ']);
    $plan = proposedBy($this, $this->sam, [planPart('api', ['model' => 'haiku', 'merge_after' => ['docs'], 'why' => 'Docs first.']), planPart('site', ['brief' => 'Write it again.']), planPart('docs')]);

    expect(requestersOf($plan))->toBe(['api' => $this->jane->id, 'docs' => $this->sam->id, 'site' => $this->sam->id])
        ->and($plan->parts()->where('key', 'site')->sole()->asked_by_user_ids)->toBe([$this->jane->id, $this->sam->id]);
});

it('keeps the author of a part from an earlier release on the sub-thread', function () {
    $plan = proposedBy($this, $this->jane, [planPart('api'), planPart('site')]);
    $plan->parts()->update(['asked_by_user_ids' => null]);

    $this->actingAs($this->priya)->post(route('threads.plan.start', $this->parent))->assertSessionHasNoErrors();

    expect(startedPart($this, 'api')->asked_by_user_ids)->toBe([$this->jane->id]);
});

it('moves a part to the person who changed only the files that go along', function () {
    proposedBy($this, $this->jane, [planPart('api', ['files' => ['mockup.html']]), planPart('site', ['files' => ['mockup.html']])]);
    $plan = proposedBy($this, $this->sam, [planPart('api', ['files' => ['mockup.html']]), planPart('site', ['files' => ['other.html']])]);

    expect(requestersOf($plan))->toBe(['api' => $this->jane->id, 'site' => $this->sam->id]);
});

it('gives a part that a turn without a person wrote no personal account, whoever presses Start', function () {
    $this->parent->update(['owner_user_id' => $this->jane->id]);
    proposedBy($this, $this->jane, [planPart('api'), planPart('site')]);
    $plan = proposedBy($this, null, [planPart('api', ['brief' => 'Something else.']), planPart('site')]);

    $this->actingAs($this->sam)->post(route('threads.plan.start', $this->parent));
    $api = startedPart($this, 'api');

    expect(requestersOf($plan))->toBe(['api' => null, 'site' => $this->jane->id])
        ->and(accountUsedBy($this, $api))->toContain('needs a person who signed in')
        ->and($api->runs()->sole()->driver_user_id)->toBeNull();
});

it('runs a part again for the person who wrote the brief, and everybody who asked stays a requester', function () {
    $plan = proposedBy($this, $this->jane, [planPart('api')], []);
    $child = startedPart($this, 'api');
    $endTurn = function () use ($child): void {
        Thread::query()->whereKey($child->id)->update(['lock_holder' => 'none', 'lock_turn_id' => null]);
        TaskRun::query()->where('thread_id', $child->id)->update(['turn_state' => TurnState::Failed]);
    };
    $endTurn();

    $this->actingAs($this->sam)->post(route('threads.rerun', $child), ['brief' => $child->brief])->assertSessionHasNoErrors();
    expect($child->refresh()->headTask()->started_by_user_id)->toBe($this->jane->id)
        ->and($plan->parts()->sole()->requested_by_user_id)->toBe($this->jane->id)
        ->and(namesWhoAsked($child))->toBe(['Jane Cooper', 'Sam Lee'])
        ->and(accountUsedBy($this, $child))->toBe($this->jane->id);
    $endTurn();

    $this->actingAs($this->priya)->post(route('threads.rerun', $child), ['brief' => 'Read the sales report.'])->assertSessionHasNoErrors();
    expect(accountUsedBy($this, $child->refresh()))->toBe($this->priya->id)
        ->and($child->headTask()->started_by_user_id)->toBe($this->jane->id)
        ->and($plan->parts()->sole())->requested_by_user_id->toBe($this->priya->id)->brief->toBe('Read the sales report.')
        ->and(namesWhoAsked($child))->toBe(['Jane Cooper', 'Priya Shah', 'Sam Lee']);
    $endTurn();

    // Yak's own retry works for the person whose request failed.
    app(StackActions::class)->rerun($child, null, errorText: 'The build broke.');
    expect(accountUsedBy($this, $child->refresh()))->toBe($this->priya->id);
});

it('keeps the first person as a requester when another runs the sub-thread again before its first turn', function () {
    proposedBy($this, $this->jane, [planPart('api')], []);
    $child = Thread::query()->where('parent_thread_id', $this->parent->id)->sole();
    TaskRun::query()->where('thread_id', $this->parent->id)->delete();

    $this->actingAs($this->sam)->post(route('threads.rerun', $child), ['brief' => 'Rewrite the totals.'])->assertSessionHasNoErrors();

    expect($child->runs()->exists())->toBeFalse()
        ->and(namesWhoAsked($child))->toBe(['Jane Cooper', 'Sam Lee'])
        ->and($child->headTask()->started_by_user_id)->toBe($this->jane->id);

    $child = startedPart($this, 'api');

    expect($child->runs()->sole())->driver_user_id->toBe($this->sam->id)->prompt->toContain('Rewrite the totals.')->toContain('The person who asked for this work is Sam Lee.')
        ->and(namesWhoAsked($child))->toBe(['Jane Cooper', 'Sam Lee']);
});

it('adds and removes the columns of the requesters, and gives the person of a plan to its parts', function () {
    $migration = require database_path('migrations/2026_12_31_000018_add_requesters_to_plan_parts_and_threads.php');

    $migration->down();
    expect(Schema::hasColumn('thread_plan_parts', 'requested_by_user_id'))->toBeFalse()->and(Schema::hasColumn('threads', 'asked_by_user_ids'))->toBeFalse();
    $part = ThreadPlanPart::factory()->for(ThreadPlan::factory()->state(['requested_by_user_id' => $this->jane->id]), 'plan')->create();

    $migration->up();
    $migration->up();
    expect($part->refresh()->requested_by_user_id)->toBe($this->jane->id)->and(Schema::hasColumns('threads', ['brief_by_user_id', 'asked_by_user_ids']))->toBeTrue();
});
