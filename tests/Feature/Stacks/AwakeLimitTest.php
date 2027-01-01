<?php

use App\Enums\EvictionReason;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Events\ThreadSandboxSlotFreed;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\StartChildThreadJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Stacks\ChildSandboxProvisioner;
use App\Services\Stacks\StackActions;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BusyRow;

beforeEach(function () {
    Queue::fake();
});

/** A main thread whose limit is one, with one awake sub-thread. */
function stackLifeFullRoot(array $attributes = []): Thread
{
    $root = Thread::factory()->create(['child_awake_limit' => 1, ...$attributes]);
    Thread::factory()->child($root)->create(['sandbox_state' => ThreadSandboxState::Running]);

    return $root;
}

function stackLifeQueued(Thread $root, int $minutes = 0): Thread
{
    return Thread::factory()->child($root)->create(['queued_for_slot_at' => now()->subMinutes($minutes)]);
}

/** @return list<int> */
function stackLifeAskedToStart(): array
{
    return Queue::pushed(StartChildThreadJob::class)->map(fn (StartChildThreadJob $job): int => $job->childThreadId)->values()->all();
}

it('counts the sub-threads that hold a sandbox or took a place, and never research ones', function () {
    $root = stackLifeFullRoot();
    Thread::factory()->child($root)->create(['sandbox_state' => ThreadSandboxState::Paused]);
    Thread::factory()->child($root)->create(['place_taken_at' => now()]);
    Thread::factory()->child($root)->create(['sandbox_state' => ThreadSandboxState::Stopped]);
    Thread::factory()->child($root)->create(['kind' => ThreadKind::Research, 'sandbox_state' => ThreadSandboxState::Running]);
    Thread::factory()->child($root)->closed()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $limit = app(ChildAwakeLimit::class);

    expect($limit->awakeCount($root))->toBe(3)
        ->and($limit->allows(Thread::factory()->child($root)->create()))->toBeFalse()
        ->and($limit->allows(Thread::factory()->child($root)->create(['kind' => ThreadKind::Research])))->toBeTrue();
});

it('asks for the oldest queued sub-thread first when a sandbox or a turn of a sub-thread ends', function (string $event) {
    $root = stackLifeFullRoot();
    $newest = stackLifeQueued($root, 1);
    $oldest = stackLifeQueued($root, 2);
    $finished = Thread::query()->where('parent_thread_id', $root->id)->where('sandbox_state', ThreadSandboxState::Running)->sole();
    $finished->update(['sandbox_state' => ThreadSandboxState::Destroyed]);

    event($event === ThreadSandboxSlotFreed::class ? new ThreadSandboxSlotFreed($finished) : new $event(TaskRun::factory()->create(['thread_id' => $finished->id])));

    expect(stackLifeAskedToStart())->toBe([$oldest->id, $newest->id]);
})->with([ThreadSandboxSlotFreed::class, TurnCompleted::class, TurnFailed::class]);

it('keeps the place of a failed turn that goes on by itself', function (string $flag) {
    $root = Thread::factory()->create();
    stackLifeQueued($root);
    $child = Thread::factory()->child($root)->create();

    event(new TurnFailed(TaskRun::factory()->create(['thread_id' => $child->id]), ...[$flag => true]));

    Queue::assertNotPushed(StartChildThreadJob::class);
})->with(['isContinued', 'isRemoval']);

it('saves the limit and queues the waiting sub-threads without building anything in the request', function () {
    config(['yak.threads.person_awake_cap' => 4, 'yak.threads.awake_cap' => 4]);
    $root = stackLifeFullRoot();
    $second = stackLifeQueued($root, 1);
    $first = stackLifeQueued($root, 2);
    $this->mock(ChildSandboxProvisioner::class)->shouldNotReceive('provision');

    app(StackActions::class)->setLimit($root, 3);

    expect($root->fresh()->child_awake_limit)->toBe(3)
        ->and(stackLifeAskedToStart())->toBe([$first->id, $second->id]);
    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job): bool => $job->afterCommit === true);
});

it('queues nothing when no place is free or the stack is stopped', function (int $limit, bool $isStopped) {
    $root = stackLifeFullRoot(['stack_stopped_at' => $isStopped ? now() : null]);
    stackLifeQueued($root);

    app(StackActions::class)->setLimit($root, $limit);

    Queue::assertNothingPushed();
})->with(['no free place' => [1, false], 'stopped' => [3, true]]);

it('sets the limit of the main thread from a sub-thread, within what the host has', function (int $asked, int $saved) {
    config(['yak.threads.person_awake_cap' => 4, 'yak.threads.awake_cap' => 4]);
    $root = Thread::factory()->create(['child_awake_limit' => 1]);
    $child = Thread::factory()->child($root)->create();

    app(StackActions::class)->setLimit($child, $asked);

    expect($root->fresh()->child_awake_limit)->toBe($saved)
        ->and($child->fresh()->child_awake_limit)->toBe(0);
})->with(['inside' => [2, 2], 'above' => [99, 4], 'below' => [-2, 0]]);

it('answers busy and keeps the limit when the lock wait for the main thread runs out', function () {
    $root = Thread::factory()->create(['child_awake_limit' => 1]);
    BusyRow::on(Thread::class, $root);

    expect(fn () => app(StackActions::class)->setLimit($root, 3))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(503));
    expect($root->fresh()->child_awake_limit)->toBe(1);
});

it('lets the people of a private thread change the limit on the web and answers 404 to anyone else', function () {
    [$owner, $viewer, $stranger] = User::factory()->count(3)->create()->all();
    $root = Thread::factory()->private($owner)->create();
    app(ThreadSharing::class)->apply($root, $owner, ThreadShareMode::People, [$viewer->id]);

    $this->actingAs($viewer)->patch(route('threads.stack.limit', $root), ['limit' => 2])->assertRedirect();
    $this->actingAs($stranger)->patch(route('threads.stack.limit', $root), ['limit' => 1])->assertNotFound();

    expect($root->fresh()->child_awake_limit)->toBe(2);
});

it('changes the limit from the app within the sandboxes of the host, and answers 404 to a stranger', function () {
    config(['yak.threads.awake_cap' => 4]);
    $owner = User::factory()->create();
    $root = Thread::factory()->private($owner)->create(['child_awake_limit' => 1]);
    $url = route('app.threads.stack.limit', $root->public_id);

    $this->patchJson($url, ['limit' => 3], phoneHeadersFor(User::factory()->create()))->assertNotFound();
    expect($root->fresh()->child_awake_limit)->toBe(1);

    $headers = phoneHeadersFor($owner);
    $this->patchJson($url, ['limit' => 5], $headers)->assertUnprocessable()->assertJsonPath('details.errors.limit.0', 'Choose between 0 (as many as fit) and 4.');
    $this->patchJson($url, ['limit' => 4], $headers)->assertOk()->assertJsonPath('status', 'updated')->assertJsonPath('limit.current', 4);
});

it('means as many as fit by default', function () {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 2]);
    $parent = Thread::factory()->create(['owner_user_id' => User::factory()->create()->id, 'sandbox_container' => 'c-parent', 'sandbox_state' => ThreadSandboxState::Running]);
    foreach (range(1, 4) as $number) {
        Thread::factory()->child($parent)->create(['sandbox_container' => "c-{$number}", 'sandbox_state' => ThreadSandboxState::Running]);
    }

    // Nobody else waits, so one person uses more than their share.
    expect((int) config('yak.threads.child_awake_limit'))->toBe(0)
        ->and($parent->fresh()->child_awake_limit)->toBe(0)
        ->and(app(SandboxCapacity::class)->needsEviction($parent))->toBeNull()
        ->and(app(ChildAwakeLimit::class)->hasFreeSlot($parent))->toBeTrue()
        ->and(app(ChildAwakeLimit::class)->maximum($parent))->toBe(8);
});

it('gives the next free place to another person who waits, and stops no running sandbox', function () {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 2]);
    [$owner, $other] = User::factory()->count(2)->create()->all();
    $parent = Thread::factory()->create(['owner_user_id' => $owner->id, 'sandbox_container' => 'c-parent', 'sandbox_state' => ThreadSandboxState::Running]);
    $child = Thread::factory()->child($parent)->create(['sandbox_container' => 'c-1', 'sandbox_state' => ThreadSandboxState::Running]);
    Thread::factory()->create(['owner_user_id' => $other->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);

    expect(app(SandboxCapacity::class)->needsEviction($parent))->toBe(EvictionReason::PersonShare)
        ->and(app(SandboxCapacity::class)->canWake($parent))->toBeFalse()
        ->and(app(ChildAwakeLimit::class)->maximum($parent))->toBe(2)
        ->and(app(ChildAwakeLimit::class)->maximum(Thread::factory()->create(['owner_user_id' => null])))->toBe(8)
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('moves open threads with the old default limit to as many as fit, any number of times', function () {
    $oldDefault = Thread::factory()->create(['child_awake_limit' => 3]);
    $chosen = Thread::factory()->create(['child_awake_limit' => 2]);
    $closed = Thread::factory()->closed()->create(['child_awake_limit' => 3]);
    $migration = require database_path('migrations/2026_12_31_000008_child_awake_limit_means_as_many_as_fit.php');

    $migration->up();
    $migration->up();

    expect($oldDefault->fresh()->child_awake_limit)->toBe(0)
        ->and($chosen->fresh()->child_awake_limit)->toBe(2)
        ->and($closed->fresh()->child_awake_limit)->toBe(3);
});
