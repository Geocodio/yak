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
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\FakeSessionFileSync;

require_once __DIR__ . '/../../Support/PlanHelpers.php';

beforeEach(function () {
    fakeSettingsBaselineGitHub();
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->parent = planParent(['sandbox_container' => 'yak-thread-parent', 'sandbox_state' => ThreadSandboxState::Running]);
    $this->parent->headTask()->update(['source' => 'dashboard']);
    $this->connection = Connection::factory()->personal()->create(['slug' => 'reports', 'auth' => ConnectionAuth::Token]);

    foreach (['jane' => 'Jane Cooper', 'priya' => 'Priya Shah', 'sam' => 'Sam Lee'] as $key => $name) {
        $this->{$key} = User::factory()->create(['name' => $name, 'github_login' => null]);
        ConnectionCredential::factory()->create(['connection_id' => $this->connection->id, 'user_id' => $this->{$key}->id, 'secret' => ['token' => "{$key}-token"]]);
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
    $child = Thread::query()->where('parent_thread_id', $test->parent->id)->where('name', $name)->sole();
    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    return $child->refresh();
}

/** The person whose account a call to a connection with personal accounts uses, or the refusal when there is none. */
function accountUsedBy(object $test, Thread $thread): int|string
{
    $result = app(ConnectionToolRouter::class)->handle($thread, new YakToolCall((string) Str::uuid(), 'connection_call', ['connection' => 'reports', 'tool' => 'read_report', 'arguments' => []]));

    return $result->isPending ? Queue::pushed(CallConnectionJob::class)->last()->userId : (string) $result->content;
}

/** @return list<string> */
function namesWhoAsked(Thread $thread): array
{
    return app(ThreadRequesters::class)->everyoneWhoAskedIn($thread)->pluck('name')->sort()->values()->all();
}

test("a brief that Priya edited runs with Priya's accounts, not with those of the person who asked for the plan", function () {
    $plan = proposedBy($this, $this->jane, [planPart('api'), planPart('site')]);

    $this->actingAs($this->priya)->patch(route('threads.plan.parts.update', [$this->parent, 'api']), ['brief' => 'Read the sales report and fix the totals.'])->assertSessionHasNoErrors();
    $this->actingAs($this->jane)->post(route('threads.plan.start', $this->parent))->assertSessionHasNoErrors();
    $api = startedPart($this, 'api');
    $site = startedPart($this, 'site');

    expect(accountUsedBy($this, $api))->toBe($this->priya->id)
        ->and(accountUsedBy($this, $site))->toBe($this->jane->id)
        ->and($api->runs()->sole()->driver_user_id)->toBe($this->priya->id)
        ->and($plan->parts()->pluck('requested_by_user_id', 'key')->all())->toBe(['api' => $this->priya->id, 'site' => $this->jane->id])
        ->and(DescriptionSections::header($api->headTask()))->toContain('Requested by **Priya Shah** and **Jane Cooper**.')
        ->and(DescriptionSections::header($site->headTask()))->toContain('Requested by **Jane Cooper**.')
        ->and(namesWhoAsked($api))->toBe(['Jane Cooper', 'Priya Shah']);
});

test('Start by another person keeps the requester', function () {
    $plan = proposedBy($this, $this->jane, [planPart('api')]);

    $this->actingAs($this->sam)->patch(route('threads.plan.parts.update', [$this->parent, 'api']), ['model' => 'opus', 'brief' => ' Do the api work. ']);
    $this->actingAs($this->sam)->post(route('threads.plan.start', $this->parent));

    expect(accountUsedBy($this, startedPart($this, 'api')))->toBe($this->jane->id)
        ->and($plan->refresh()->started_by_user_id)->toBe($this->sam->id)
        ->and($plan->parts()->sole()->requested_by_user_id)->toBe($this->jane->id);
});

test("a plan that another person's turn rewrote belongs to that person for the parts that changed", function () {
    proposedBy($this, $this->jane, [planPart('api'), planPart('site')]);
    $plan = proposedBy($this, $this->sam, [planPart('api', ['model' => 'opus', 'merge_after' => ['docs']]), planPart('site', ['brief' => 'Write it again.']), planPart('docs')]);

    expect($plan->parts()->pluck('requested_by_user_id', 'key')->all())->toEqualCanonicalizing(['api' => $this->jane->id, 'site' => $this->sam->id, 'docs' => $this->sam->id]);

    $this->actingAs($this->jane)->post(route('threads.plan.start', $this->parent));

    expect(accountUsedBy($this, startedPart($this, 'api')))->toBe($this->jane->id)
        ->and(accountUsedBy($this, $site = startedPart($this, 'site')))->toBe($this->sam->id)
        ->and(DescriptionSections::header($site->headTask()))->toContain('Requested by **Sam Lee** and **Jane Cooper**.');
});

test('a part belongs to the person who changed only the files that go along', function () {
    proposedBy($this, $this->jane, [planPart('api', ['files' => ['mockup.html']]), planPart('site', ['files' => ['mockup.html']])]);
    $plan = proposedBy($this, $this->sam, [planPart('api', ['files' => ['mockup.html']]), planPart('site', ['files' => ['other.html']])]);

    expect($plan->parts()->pluck('requested_by_user_id', 'key')->all())->toMatchArray(['api' => $this->jane->id, 'site' => $this->sam->id]);
});

test('a part that a turn without a person wrote uses no personal account, whoever presses Start', function () {
    $this->parent->update(['owner_user_id' => $this->jane->id]);
    proposedBy($this, $this->jane, [planPart('api'), planPart('site')]);
    $plan = proposedBy($this, null, [planPart('api', ['brief' => 'Something else.']), planPart('site')]);

    $this->actingAs($this->sam)->post(route('threads.plan.start', $this->parent));

    expect($plan->parts()->where('key', 'api')->sole()->requested_by_user_id)->toBeNull()
        ->and(accountUsedBy($this, startedPart($this, 'api')))->toContain('needs a person who signed in')
        ->and(Thread::query()->where('name', 'api')->sole()->runs()->sole()->driver_user_id)->toBeNull()
        ->and(accountUsedBy($this, startedPart($this, 'site')))->toBe($this->jane->id);
});

test('run again works for the person who wrote the brief, and everybody who asked stays a requester', function () {
    $plan = proposedBy($this, $this->jane, [planPart('api')], []);
    $child = startedPart($this, 'api');
    $endTurn = function () use ($child): void {
        Thread::query()->whereKey($child->id)->update(['lock_holder' => 'none', 'lock_turn_id' => null]);
        TaskRun::query()->where('thread_id', $child->id)->update(['turn_state' => TurnState::Failed]);
    };
    $endTurn();

    $this->actingAs($this->sam)->post(route('threads.rerun', $child), ['brief' => $child->brief])->assertSessionHasNoErrors();
    expect(accountUsedBy($this, $child->refresh()))->toBe($this->jane->id)
        ->and(namesWhoAsked($child))->toBe(['Jane Cooper', 'Sam Lee']);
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

test('a person without write access stays a requester when somebody else runs the sub-thread again before its first turn', function () {
    proposedBy($this, $this->jane, [planPart('api')], []);
    $child = Thread::query()->where('parent_thread_id', $this->parent->id)->sole();
    TaskRun::query()->where('thread_id', $this->parent->id)->delete();

    $this->actingAs($this->sam)->post(route('threads.rerun', $child), ['brief' => 'Rewrite the totals.'])->assertSessionHasNoErrors();

    expect($child->runs()->exists())->toBeFalse()
        ->and(namesWhoAsked($child))->toBe(['Jane Cooper', 'Sam Lee'])
        ->and($child->headTask()->started_by_user_id)->toBe($this->jane->id);

    $child = startedPart($this, 'api');

    expect($child->runs()->sole())->driver_user_id->toBe($this->sam->id)->prompt->toContain('Rewrite the totals.')->toContain('The person who asked for this work is Sam Lee.')
        ->and(accountUsedBy($this, $child))->toBe($this->sam->id)
        ->and(namesWhoAsked($child))->toBe(['Jane Cooper', 'Sam Lee']);
});

test('the migration of the requesters runs twice, and back, and a plan that exists gives its person to its parts', function () {
    $migration = require database_path('migrations/2026_12_31_000018_add_requesters_to_plan_parts_and_threads.php');

    $migration->down();
    expect(Schema::hasColumn('thread_plan_parts', 'requested_by_user_id'))->toBeFalse()->and(Schema::hasColumn('threads', 'asked_by_user_ids'))->toBeFalse();
    $part = ThreadPlanPart::factory()->for(ThreadPlan::factory()->state(['requested_by_user_id' => $this->jane->id]), 'plan')->create();

    $migration->up();
    $migration->up();
    expect($part->refresh()->requested_by_user_id)->toBe($this->jane->id)->and(Schema::hasColumns('threads', ['brief_by_user_id', 'asked_by_user_ids']))->toBeTrue();
});
