<?php

use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Enums\TurnState;
use App\Events\ThreadSandboxSlotFreed;
use App\Exceptions\StackRuleViolation;
use App\Http\Resources\StackData;
use App\Jobs\StartChildThreadJob;
use App\Jobs\StopStackJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\User;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackRules;
use App\Services\Stacks\StopStack;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadSharing;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BusyRow;

/**
 * A main thread with a turn that runs, and three sub-threads: one that builds, one that researches in the sandbox of the
 * main thread and one that waits for a place.
 *
 * @return array{root: Thread, builder: Thread, scout: Thread, queued: Thread}
 */
function stackLifeRunningStack(array $attributes = []): array
{
    $root = Thread::factory()->create(['sandbox_container' => 'yak-thread-root', 'sandbox_state' => ThreadSandboxState::Running, ...$attributes]);
    $builder = Thread::factory()->child($root)->create(['sandbox_container' => 'yak-thread-builder', 'sandbox_state' => ThreadSandboxState::Running]);
    $scout = Thread::factory()->child($root)->create(['kind' => ThreadKind::Research, 'sandbox_container' => 'yak-thread-root', 'sandbox_state' => ThreadSandboxState::Running]);
    $queued = Thread::factory()->child($root)->create(['queued_for_slot_at' => now()]);
    foreach ([$root, $builder, $scout] as $thread) {
        TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'finished_at' => null]);
    }

    return ['root' => $root, 'builder' => $builder, 'scout' => $scout, 'queued' => $queued];
}

function stackLifeRunningTurns(): int
{
    return TaskRun::query()->where('turn_state', TurnState::Running)->count();
}

it('stamps the stack in the request and leaves the turns to a job that runs after the commit', function () {
    Queue::fake();
    ['root' => $root, 'builder' => $builder] = stackLifeRunningStack();

    app(StackActions::class)->stop($builder);

    expect($root->fresh()->stack_stopped_at)->not->toBeNull()
        ->and(stackLifeRunningTurns())->toBe(3);
    Queue::assertPushed(StopStackJob::class, 1);
    Queue::assertPushed(StopStackJob::class, fn (StopStackJob $job): bool => $job->rootThreadId === $root->id && $job->afterCommit === true);
});

it('stops every turn and drops waiting sub-threads, once however often it runs', function () {
    Queue::fake();
    ['root' => $root, 'builder' => $builder, 'scout' => $scout, 'queued' => $queued] = stackLifeRunningStack();
    $cards = fn (): array => DB::table('thread_events')->where('thread_id', $root->id)->where('type', 'child')->pluck('payload')
        ->map(fn (string $payload): string => json_decode($payload, true)['childThreadId'])->countBy()->all();

    expect(app(StopStack::class)->stop($builder))->toBe(4);

    $streams = app(BrokerStreams::class);
    expect(TaskRun::query()->pluck('turn_state')->unique()->values()->all())->toBe([TurnState::Interrupted])
        ->and($queued->fresh()->queued_for_slot_at)->toBeNull()
        ->and(array_column($streams->commands("threads:{$scout->id}"), 'type'))->toContain('kill')
        ->and(in_array('kill', array_column($streams->commands("threads:{$root->id}"), 'type'), true))->toBeFalse()
        ->and(in_array('kill', array_column($streams->commands("threads:{$builder->id}"), 'type'), true))->toBeFalse()
        ->and($scout->fresh()->isOpen())->toBeTrue()
        ->and($root->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(array_keys($cards()))->toEqualCanonicalizing([$builder->public_id, $scout->public_id, $queued->public_id])
        ->and(fn () => app(StackRules::class)->assertMaySpawn($root->fresh()))->toThrow(StackRuleViolation::class);

    $before = $cards();
    expect(app(StopStack::class)->stop($root))->toBe(0)
        ->and($cards())->toBe($before);
});

it('stops the agents that still run in a thread of the stack', function () {
    config(['yak.threads.subagents' => true]);
    $root = Thread::factory()->create(['runner_state' => 'idle']);
    $agent = ThreadAgent::factory()->create(['thread_id' => $root->id]);

    expect(app(StopStack::class)->stop($root))->toBe(1)
        ->and($agent->fresh()->stop_requested_at)->not->toBeNull();
});

it('never starts a waiting sub-thread after a stop', function () {
    $root = Thread::factory()->create();
    $queued = Thread::factory()->child($root)->create(['queued_for_slot_at' => now()]);
    app(StackActions::class)->stop($root);

    (new StartChildThreadJob($queued->id))->handle(app(ChildSpawner::class));
    event(new ThreadSandboxSlotFreed($root));

    expect($queued->fresh()->runs()->exists())->toBeFalse()
        ->and($queued->fresh()->sandbox_container)->toBeNull();
});

it('lets a person stop again while a turn still runs, also after the job failed', function () {
    Queue::fake();
    $owner = User::factory()->create();
    ['root' => $root, 'builder' => $builder] = stackLifeRunningStack(['owner_user_id' => $owner->id]);
    app(StackActions::class)->stop($root);
    $stamp = $root->fresh()->stack_stopped_at;

    Log::spy();
    (new StopStackJob($root->id))->failed(new RuntimeException('redis down'));
    Log::shouldHaveReceived('error')->once()->with('A stack could not be stopped', ['root' => $root->id, 'error' => RuntimeException::class]);
    expect(StackData::for($builder, $owner)['canStop'])->toBeTrue();

    $this->travel(1)->minutes();
    app(StackActions::class)->stop($root);
    Queue::assertPushed(StopStackJob::class, 2);
    expect($root->fresh()->stack_stopped_at->equalTo($stamp))->toBeTrue();

    (new StopStackJob($root->id))->handle(app(StopStack::class));
    expect(stackLifeRunningTurns())->toBe(0)
        ->and(StackData::for($builder->fresh(), $owner)['canStop'])->toBeFalse();

    app(StackActions::class)->stop($root);
    Queue::assertPushed(StopStackJob::class, 2);
});

it('leaves no stamp when the job cannot be queued', function () {
    $root = Thread::factory()->create();
    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));
    app()->instance(Dispatcher::class, $dispatcher);

    expect(fn () => app(StackActions::class)->stop($root))->toThrow(RuntimeException::class);
    expect($root->fresh()->stack_stopped_at)->toBeNull();
});

it('answers busy and stamps nothing when the lock wait for the main thread runs out', function () {
    Queue::fake();
    $root = Thread::factory()->create();
    BusyRow::on(Thread::class, $root);

    expect(fn () => app(StackActions::class)->stop($root))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(503));
    expect($root->fresh()->stack_stopped_at)->toBeNull();
    Queue::assertNothingPushed();
});

it('stops the whole stack from the page of a sub-thread, for the people of a private thread only', function () {
    Queue::fake();
    [$owner, $viewer] = User::factory()->count(2)->create()->all();
    $root = Thread::factory()->private($owner)->create();
    app(ThreadSharing::class)->apply($root, $owner, ThreadShareMode::People, [$viewer->id]);
    $child = Thread::factory()->child($root)->create();

    $this->actingAs(User::factory()->create())->post(route('threads.stack.stop', $child))->assertNotFound();
    expect($root->fresh()->stack_stopped_at)->toBeNull();

    $this->actingAs($viewer)->post(route('threads.stack.stop', $child))->assertRedirect();
    expect($root->fresh()->stack_stopped_at)->not->toBeNull();
    Queue::assertPushed(StopStackJob::class, 1);
});

it('stops the stack from the app, and answers 404 to a stranger', function () {
    Queue::fake();
    $owner = User::factory()->create();
    $root = Thread::factory()->private($owner)->create();
    $url = route('app.threads.stack.stop', $root->public_id);

    $this->postJson($url, [], phoneHeadersFor(User::factory()->create()))->assertNotFound();
    expect($root->fresh()->stack_stopped_at)->toBeNull();

    $this->postJson($url, [], phoneHeadersFor($owner))->assertOk()->assertExactJson(['status' => 'stopping']);
    expect($root->fresh()->stack_stopped_at)->not->toBeNull();
});
