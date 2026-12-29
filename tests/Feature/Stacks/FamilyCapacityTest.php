<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\StartChildThreadJob;
use App\Jobs\Threads\ResumeWaitingTurnJob;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\SandboxEviction;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\WaitingPlace;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSessionFileSync;

beforeEach(function () {
    Process::fake();
    Sleep::fake();
    Queue::fake()->except(ResumeWaitingTurnJob::class);
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    config(['yak.threads.child_awake_limit' => 0, 'yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 2, 'yak.threads.eviction_grace_minutes' => 10]);
});

function busySandbox(User $owner, string $container, array $attributes = []): Thread
{
    return Thread::factory()->create(['owner_user_id' => $owner->id, 'sandbox_container' => $container, 'sandbox_state' => ThreadSandboxState::Running, 'last_activity_at' => now(), ...$attributes]);
}

function parentWithSandbox(User $owner, array $attributes = []): Thread
{
    $parent = busySandbox($owner, 'c-parent-' . $owner->id, ['title' => 'Export', 'branch' => 'yak/export-' . $owner->id, 'claude_account_id' => ClaudeAccount::factory()->create()->id, ...$attributes]);
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => $parent->repo]);

    return $parent;
}

/** Asks for a start the way Yak does; the job runs when the test lets it. */
function askForPart(Thread $parent, string $name): Thread
{
    $child = app(ChildSpawner::class)->spawn($parent, $name, "Brief of {$name}", ThreadKind::Implement, null);
    app(ChildSpawner::class)->requestStart($child);

    return $child;
}

/** Runs every start job that is queued now, each once, as the workers do. */
function runStartJobs(): void
{
    $jobs = Queue::pushed(StartChildThreadJob::class);
    Queue::fake();
    $jobs->each(fn (StartChildThreadJob $job) => $job->handle(app(ChildSpawner::class)));
}

function firstTurnsOf(Thread $child): int
{
    return TaskRun::query()->where('thread_id', $child->id)->count();
}

/** The turn of a part ends, and the finisher removes its sandbox as its last step. */
function finishPart(Thread $child): void
{
    $run = TaskRun::query()->where('thread_id', $child->id)->latest('id')->firstOrFail();
    Thread::query()->whereKey($child->id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now(), 'last_result_event' => ['result' => 'Done.']])->save();
    event(new TurnCompleted($run));
    runStartJobs();
    app(ChildOutcomeRecorder::class)->removeSandboxAfterTurn($child->fresh(), $run->fresh(), $child->tasks()->first());
}

it('a plan never wakes more sandboxes than the host has places, and evicts one idle sandbox for one part', function () {
    config(['yak.threads.awake_cap' => 4]);
    $parent = parentWithSandbox(User::factory()->create());
    $idle = busySandbox(User::factory()->create(), 'c-idle', ['sandbox_state' => ThreadSandboxState::Paused, 'last_activity_at' => now()->subMinutes(15)]);
    busySandbox(User::factory()->create(), 'c-busy-1');
    busySandbox(User::factory()->create(), 'c-busy-2');

    $parts = collect(range(1, 8))->map(fn (int $number): Thread => askForPart($parent, "part-{$number}"));
    runStartJobs();

    expect(app(SandboxCapacity::class)->awakeCount())->toBe(4)
        ->and(SandboxEviction::query()->count())->toBe(1)
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($parts->filter(fn (Thread $part): bool => firstTurnsOf($part) === 1))->toHaveCount(1)
        ->and($parts->filter(fn (Thread $part): bool => $part->fresh()->queued_for_slot_at !== null))->toHaveCount(7);
});

it('a place counts as taken from the moment a start claims it, before its sandbox runs', function () {
    config(['yak.threads.awake_cap' => 2]);
    $parent = parentWithSandbox(User::factory()->create());
    [$first, $second] = [askForPart($parent, 'first'), askForPart($parent, 'second')];
    $lifecycle = app(ThreadSandbox::class);

    expect($lifecycle->takePlace($first))->toBeTrue()
        ->and($lifecycle->takePlace($second))->toBeFalse()
        ->and(app(SandboxCapacity::class)->awakeCount())->toBe(2);

    // The worker of the first one died: its claim runs out by itself.
    $this->travel(6)->minutes();
    expect($lifecycle->takePlace($second))->toBeTrue();
});

it('two starts at once respect the limit of the parent', function () {
    $parent = parentWithSandbox(User::factory()->create(), ['child_awake_limit' => 1]);
    [$first, $second] = [askForPart($parent, 'first'), askForPart($parent, 'second')];

    expect(app(ThreadSandbox::class)->takePlace($first))->toBeTrue()
        ->and(app(ThreadSandbox::class)->takePlace($second))->toBeFalse();
});

it('a start that fails gives its place back', function () {
    config(['yak.threads.awake_cap' => 2]);
    $parent = parentWithSandbox(User::factory()->create());
    $child = askForPart($parent, 'first');
    $sandboxes = Mockery::mock(app(SandboxManager::class))->makePartial();
    $sandboxes->shouldReceive('copyFrom', 'create')->andThrow(new RuntimeException('No space left'));
    app()->instance(SandboxManager::class, $sandboxes);

    expect(fn () => app(ChildSpawner::class)->start($child))->toThrow(RuntimeException::class)
        ->and($child->fresh()->place_taken_at)->toBeNull();
});

it('a sub-thread that waits for a place is never reported as failed and starts when a place is free', function () {
    $parent = parentWithSandbox(User::factory()->create(), ['child_awake_limit' => 1]);
    [$first, $second] = [askForPart($parent, 'first'), askForPart($parent, 'second')];
    runStartJobs();
    expect(firstTurnsOf($first))->toBe(1)->and($second->fresh()->queued_for_slot_at)->not->toBeNull();

    // Two hours of sweeps while the first one works: no job stays behind and nothing is told.
    foreach (range(1, 120) as $minute) {
        $this->travel(1)->minutes();
        Thread::query()->whereKey([$parent->id, $first->id])->update(['last_activity_at' => now()]);
        $this->artisan('yak:thread-sandboxes');
        runStartJobs();
    }

    expect(firstTurnsOf($second))->toBe(0)
        ->and($second->fresh()->start_requested_at)->toBeNull()
        ->and(StackThreadMessage::query()->count())->toBe(0);

    finishPart($first);
    runStartJobs();

    expect($first->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and(firstTurnsOf($second))->toBe(1)
        ->and($second->fresh()->queued_for_slot_at)->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $second->id)->sole()->prompt)->toContain('Brief of second');
});

it('the minute sweep starts a queued sub-thread when a place became free without an event', function () {
    $parent = parentWithSandbox(User::factory()->create());
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Implement, 'queued_for_slot_at' => now()->subHour()]);

    $this->artisan('yak:thread-sandboxes');

    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job): bool => $job->childThreadId === $child->id);
});

it('a part that waits for its repository does not hold up the others', function () {
    $parent = parentWithSandbox(User::factory()->create());
    Repository::factory()->create(['slug' => 'acme/api']);
    $drift = Mockery::mock(RepositoryTemplateDrift::class);
    $drift->shouldReceive('mustWait')->andReturnUsing(fn (Repository $repository): bool => $repository->slug === 'acme/api');
    app()->instance(RepositoryTemplateDrift::class, $drift);
    [$api, $web] = [askForPart($parent, 'api'), askForPart($parent, 'web')];
    $api->update(['repo' => 'acme/api']);
    $web->refresh()->forceFill(['start_requested_at' => null, 'queued_for_slot_at' => now()])->save();
    (new StartChildThreadJob($api->id))->handle(app(ChildSpawner::class));
    Queue::fake();

    expect($api->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository);

    app(ChildAwakeLimit::class)->startNextQueued($parent);
    runStartJobs();

    expect(firstTurnsOf($web))->toBe(1)->and(firstTurnsOf($api))->toBe(0);
});

it('the queued sub-threads of another person count as waiting', function (array $attributes, bool $counts) {
    [$sam, $priya] = [User::factory()->create(), User::factory()->create()];
    $mine = parentWithSandbox($sam);
    foreach (range(1, 4) as $number) {
        Thread::factory()->child($mine)->create(['sandbox_container' => "c-{$number}", 'sandbox_state' => ThreadSandboxState::Running]);
    }
    $theirs = parentWithSandbox($priya, $attributes['parent'] ?? []);
    Thread::factory()->child($theirs)->create(['kind' => ThreadKind::Implement, 'queued_for_slot_at' => now()->subMinutes(20), ...$attributes['child'] ?? []]);
    if ($attributes['hasSibling'] ?? false) {
        Thread::factory()->child($theirs)->create(['kind' => ThreadKind::Implement, 'sandbox_container' => 'c-sibling', 'sandbox_state' => ThreadSandboxState::Running]);
    }

    expect(app(ChildAwakeLimit::class)->hasFreeSlot($mine))->toBe(! $counts);
})->with([
    'a queued part' => [[], true],
    'in a stopped stack' => [['parent' => ['stack_stopped_at' => now()]], false],
    'waits for its repository' => [['child' => ['blocked_reason' => ThreadBlockReason::WaitingForRepository]], false],
    'waits only for the limit of its own parent' => [['parent' => ['child_awake_limit' => 1], 'hasSibling' => true], false],
    'closed' => [['child' => ['status' => 'closed']], false],
]);

it('two people over their share do not keep each other from a free place', function () {
    [$sam, $priya] = [User::factory()->create(), User::factory()->create()];
    foreach ([$sam, $priya] as $person) {
        foreach (range(1, 3) as $number) {
            busySandbox($person, "c-{$person->id}-{$number}");
        }
        Thread::factory()->stopped()->create(['owner_user_id' => $person->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    }

    $this->artisan('yak:thread-sandboxes');

    expect(Thread::query()->where('blocked_reason', ThreadBlockReason::WaitingForSandbox)->count())->toBe(0);
});

it('run next keeps the place that becomes free for that thread', function () {
    config(['yak.threads.awake_cap' => 2, 'yak.threads.person_awake_cap' => 2]);
    [$sam, $priya, $jane] = User::factory()->count(3)->create()->all();
    $busy = busySandbox($sam, 'c-1');
    busySandbox($sam, 'c-2');
    $older = Thread::factory()->stopped()->create(['owner_user_id' => $jane->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinutes(30), 'last_activity_at' => now()]);
    $chosen = Thread::factory()->stopped()->create(['owner_user_id' => $priya->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinute(), 'last_activity_at' => now()]);
    app(WaitingPlace::class)->runNext($chosen, $priya);
    $newcomer = Thread::factory()->stopped()->create(['owner_user_id' => $jane->id]);
    $lifecycle = app(ThreadSandbox::class);

    // Between two sweeps: somebody else asks first.
    $busy->update(['sandbox_state' => ThreadSandboxState::Stopped]);
    expect($lifecycle->ensureAwake($newcomer)->waitingForSlot)->toBeTrue()
        ->and($lifecycle->ensureAwake($older)->waitingForSlot)->toBeTrue();

    // The sweep gives it the place, and the place is held until its own turn wakes it.
    $this->artisan('yak:thread-sandboxes');
    expect($chosen->fresh()->blocked_reason)->toBeNull()
        ->and($chosen->fresh()->waiting_priority_at)->not->toBeNull()
        ->and($older->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox)
        ->and($lifecycle->ensureAwake($newcomer->fresh())->waitingForSlot)->toBeTrue()
        ->and($lifecycle->ensureAwake($chosen->fresh())->ready)->toBeTrue();

    $chosen->refresh();
    expect($chosen->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($chosen->waiting_priority_at)->toBeNull()
        ->and($chosen->blocked_at)->toBeNull()
        ->and($chosen->place_taken_at)->toBeNull();
});

it('a thread that got its place but could not wake keeps its rank in the line', function () {
    config(['yak.threads.awake_cap' => 2]);
    $since = now()->subMinutes(30)->startOfSecond();
    $waiting = Thread::factory()->stopped()->create(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => $since, 'waiting_priority_at' => now()->subMinutes(5), 'last_activity_at' => now()]);
    $this->artisan('yak:thread-sandboxes');
    expect($waiting->fresh()->blocked_reason)->toBeNull();

    app(SandboxManager::class)->memoryBytes = 1024 ** 3;
    expect(app(ThreadSandbox::class)->ensureAwake($waiting->fresh())->waitingForSlot)->toBeTrue()
        ->and($waiting->fresh()->blocked_at->equalTo($since))->toBeTrue()
        ->and($waiting->fresh()->waiting_priority_at)->not->toBeNull();
});

it('a waiting turn wakes its sandbox outside of a transaction, so other workers see its place', function () {
    $levels = [];
    $outside = DB::transactionLevel();
    $thread = Thread::factory()->stopped()->create(['claude_account_id' => ClaudeAccount::factory()->create()->id]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'claude_account_id' => $thread->claude_account_id, 'turn_state' => TurnState::WaitingForSandbox]);
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('ensureAwake')->andReturnUsing(function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        return SandboxWake::waitingForSlot();
    });
    app()->instance(ThreadSandbox::class, $sandbox);

    app(ThreadTurns::class)->resumeWaiting();

    expect($levels)->toBe([$outside])->and($run->fresh()->turn_state)->toBe(TurnState::WaitingForSandbox);
});

it('the migration of the taken place runs twice, and back', function () {
    $migration = require database_path('migrations/2026_12_31_000014_add_place_taken_at_to_threads.php');
    $migration->up();
    expect(Schema::hasColumn('threads', 'place_taken_at'))->toBeTrue();

    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('threads', 'place_taken_at'))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumn('threads', 'place_taken_at'))->toBeTrue();
});

it('a stop that comes in while the sandbox wakes wins', function (SandboxWake $wake) {
    $thread = Thread::factory()->stopped()->create(['claude_account_id' => ClaudeAccount::factory()->create()->id]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'claude_account_id' => $thread->claude_account_id, 'turn_state' => TurnState::WaitingForSandbox]);
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('ensureAwake')->once()->andReturnUsing(function () use ($thread, $wake): SandboxWake {
        app(ThreadTurns::class)->stop($thread);

        return $wake;
    });
    app()->instance(ThreadSandbox::class, $sandbox);

    app(ThreadTurns::class)->resumeWaiting();

    expect($run->fresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($thread->fresh()->blocked_reason)->toBeNull();
})->with(['it has to wait' => fn () => SandboxWake::waitingForSlot(), 'it is awake' => fn () => SandboxWake::ready()]);

it('a stopped parent is copied as it is, and wakes only when the copy fails', function () {
    $parent = parentWithSandbox(User::factory()->create(), ['sandbox_state' => ThreadSandboxState::Stopped]);
    [$copied, $cloned] = [askForPart($parent, 'copied'), askForPart($parent, 'cloned')];

    app(ChildSpawner::class)->start($copied);
    expect(firstTurnsOf($copied))->toBe(1)->and($parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);

    $manager = app(SandboxManager::class);
    $partial = Mockery::mock($manager)->makePartial();
    $partial->shouldReceive('copyFrom')->andThrow(new RuntimeException('copy failed'));
    app()->instance(SandboxManager::class, $partial);
    app(ChildSpawner::class)->start($cloned);

    expect($parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('the work after a turn waits for a place as long as it takes', function () {
    foreach ([FinishRunYakTurnJob::class, FinishFollowUpTurnJob::class] as $finisher) {
        $payload = json_decode((fn (): string => $this->createPayload(new $finisher(1), 'yak-claude'))->call(new SyncQueue), true);

        // 0 overrules the three tries of the worker; only errors count.
        expect($payload['maxTries'])->toBe(0)->and($payload['maxExceptions'])->toBe(3);
    }
});

it('a turn that does not start gives its account slot back', function (Closure $duringTheWake, int $passes) {
    $account = ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]);
    $thread = Thread::factory()->stopped()->create(['claude_account_id' => $account->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'claude_account_id' => $account->id, 'turn_state' => TurnState::WaitingForAccount]);
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('holdAwake', 'releaseHold', 'pauseIfIdle');
    $sandbox->shouldReceive('ensureAwake')->times($passes)->andReturnUsing(fn (): SandboxWake => $duringTheWake($thread));
    app()->instance(ThreadSandbox::class, $sandbox);

    foreach (range(1, $passes) as $pass) {
        app(ThreadTurns::class)->resumeWaiting();

        expect(app(AccountConcurrency::class)->heldCount($account))->toBe(0);
    }
})->with([
    'a stop during the wake' => [function (Thread $thread): SandboxWake {
        app(ThreadTurns::class)->stop($thread);

        return SandboxWake::ready();
    }, 1],
    'a sandbox that never starts' => [fn (Thread $thread): SandboxWake => throw new RuntimeException('The sandbox is down.'), 5],
]);

it('a main thread without an owner has no personal share, so its limit can use every place of the host', function () {
    Thread::factory()->create(['owner_user_id' => User::factory()->create()->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox]);

    expect(app(ChildAwakeLimit::class)->maximum(Thread::factory()->create(['owner_user_id' => null])))->toBe((int) config('yak.threads.awake_cap'));
});
