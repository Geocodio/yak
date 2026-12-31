<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\TurnState;
use App\Events\ThreadSandboxSlotFreed;
use App\Http\Resources\Redesign\ThreadWaitingData;
use App\Http\Resources\ThreadNoticeData;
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
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\WaitingPlace;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/LifecycleStackHelpers.php';

beforeEach(function () {
    Process::fake();
    Queue::fake()->except(ResumeWaitingTurnJob::class);
});

function stackLifeAwake(?User $owner, array $attributes = []): Thread
{
    return Thread::factory()->create(['owner_user_id' => $owner?->id, 'sandbox_container' => 'c-' . Str::random(8), 'sandbox_state' => ThreadSandboxState::Running, 'runner_state' => RunnerState::Idle, 'last_activity_at' => now(), ...$attributes]);
}

function stackLifeWaiting(?User $owner, int $minutesAgo = 1, array $attributes = []): Thread
{
    return Thread::factory()->stopped()->create(['owner_user_id' => $owner?->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinutes($minutesAgo), 'last_activity_at' => now(), ...$attributes]);
}

/** Asks for a start the way Yak does; the job runs when the test lets it. */
function stackLifeAskForPart(Thread $parent, string $name): Thread
{
    $child = app(ChildSpawner::class)->spawn($parent, $name, "Brief of {$name}", ThreadKind::Implement, null);
    app(ChildSpawner::class)->requestStart($child);

    return $child;
}

/** Runs every start job that is queued now, each once, as the workers do. */
function stackLifeRunStarts(): void
{
    $jobs = Queue::pushed(StartChildThreadJob::class);
    Queue::fake();
    $jobs->each(fn (StartChildThreadJob $job) => $job->handle(app(ChildSpawner::class)));
}

function stackLifeTurns(Thread $child): int
{
    return TaskRun::query()->where('thread_id', $child->id)->count();
}

it('never wakes more sandboxes than the host has places, and stops one idle sandbox for one part', function () {
    config(['yak.threads.awake_cap' => 3, 'yak.threads.eviction_grace_minutes' => 10]);
    $parent = stackLifeParent();
    $idle = stackLifeAwake(null, ['sandbox_state' => ThreadSandboxState::Paused, 'last_activity_at' => now()->subMinutes(15)]);
    stackLifeAwake(null);

    $parts = collect(range(1, 3))->map(fn (int $number): Thread => stackLifeAskForPart($parent, "part-{$number}"));
    stackLifeRunStarts();

    expect(app(SandboxCapacity::class)->awakeCount())->toBe(3)
        ->and(SandboxEviction::query()->count())->toBe(1)
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($parts->filter(fn (Thread $part): bool => stackLifeTurns($part) === 1))->toHaveCount(1)
        ->and($parts->filter(fn (Thread $part): bool => $part->fresh()->queued_for_slot_at !== null))->toHaveCount(2);
});

it('counts a place as taken from the moment a start claims it, until the claim runs out', function (string $limit) {
    config(['yak.threads.awake_cap' => $limit === 'host' ? 2 : 8]);
    $parent = stackLifeParent(['child_awake_limit' => $limit === 'host' ? 0 : 1]);
    $first = Thread::factory()->child($parent)->create();
    $second = Thread::factory()->child($parent)->create();
    $lifecycle = app(ThreadSandbox::class);

    expect($lifecycle->takePlace($first))->toBeTrue()
        ->and($lifecycle->takePlace($second))->toBeFalse()
        ->and(app(SandboxCapacity::class)->awakeCount())->toBe(2);

    // The worker of the first one died: its claim runs out by itself.
    $this->travel(6)->minutes();
    expect($lifecycle->takePlace($second))->toBeTrue();
})->with(['host', 'parent']);

it('gives the place back when a start fails', function () {
    $parent = stackLifeParent();
    $child = stackLifeAskForPart($parent, 'first');
    $sandboxes = Mockery::mock(app(SandboxManager::class))->makePartial();
    $sandboxes->shouldReceive('copyFrom', 'create')->andThrow(new RuntimeException('No space left'));
    app()->instance(SandboxManager::class, $sandboxes);

    expect(fn () => app(ChildSpawner::class)->start($child))->toThrow(RuntimeException::class)
        ->and($child->fresh()->place_taken_at)->toBeNull();
});

it('never reports a sub-thread that waits for a place as failed, and starts it once a place is free', function () {
    $parent = stackLifeParent(['child_awake_limit' => 1]);
    $running = Thread::factory()->child($parent)->create(['sandbox_container' => 'c-running', 'sandbox_state' => ThreadSandboxState::Running, 'last_activity_at' => now()]);
    $child = stackLifeAskForPart($parent, 'second');
    stackLifeRunStarts();
    expect($child->fresh()->queued_for_slot_at)->not->toBeNull()
        ->and($child->fresh()->start_requested_at)->toBeNull();

    $this->travel(2)->hours();
    $this->artisan('yak:thread-sandboxes');
    stackLifeRunStarts();
    expect(stackLifeTurns($child))->toBe(0)
        ->and(StackThreadMessage::query()->count())->toBe(0);

    // No event says that the place became free; the sweep of each minute finds it.
    $running->update(['sandbox_state' => ThreadSandboxState::Destroyed]);
    $this->artisan('yak:thread-sandboxes');
    stackLifeRunStarts();

    expect(stackLifeTurns($child))->toBe(1)
        ->and($child->fresh()->queued_for_slot_at)->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $child->id)->sole()->prompt)->toContain('Brief of second');
});

it('lets a part that waits for its repository not hold up the others', function () {
    Repository::factory()->create(['slug' => 'acme/api']);
    $this->mock(RepositoryTemplateDrift::class)->shouldReceive('mustWait')->andReturnUsing(fn (Repository $repository): bool => $repository->slug === 'acme/api');
    $parent = stackLifeParent();
    $api = Thread::factory()->child($parent)->create(['repo' => 'acme/api', 'queued_for_slot_at' => now()->subMinutes(2)]);
    $web = stackLifeAskForPart($parent, 'web');
    Queue::fake();
    $web->refresh()->forceFill(['start_requested_at' => null, 'queued_for_slot_at' => now()])->save();
    (new StartChildThreadJob($api->id))->handle(app(ChildSpawner::class));
    expect($api->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository);

    app(ChildAwakeLimit::class)->startNextQueued($parent);
    stackLifeRunStarts();

    expect(stackLifeTurns($web))->toBe(1)
        ->and(stackLifeTurns($api))->toBe(0);
});

it('counts the queued sub-threads of another person as waiting', function (array $parentAttributes, array $childAttributes, bool $hasSibling, bool $counts) {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 2]);
    [$mine, $theirs] = User::factory()->count(2)->create()->all();
    $parent = stackLifeAwake($mine);
    foreach (range(1, 4) as $number) {
        Thread::factory()->child($parent)->create(['sandbox_container' => "c-mine-{$number}", 'sandbox_state' => ThreadSandboxState::Running]);
    }
    $other = Thread::factory()->create(['owner_user_id' => $theirs->id, ...$parentAttributes]);
    Thread::factory()->child($other)->create(['queued_for_slot_at' => now()->subMinutes(20), ...$childAttributes]);
    $hasSibling && Thread::factory()->child($other)->create(['sandbox_container' => 'c-sibling', 'sandbox_state' => ThreadSandboxState::Running]);

    expect(app(SandboxCapacity::class)->anotherPersonWaits($mine->id))->toBe($counts)
        ->and(app(ChildAwakeLimit::class)->hasFreeSlot($parent))->toBe(! $counts);
})->with([
    'a queued part' => [[], [], false, true],
    'in a stopped stack' => [['stack_stopped_at' => '2026-01-01 00:00:00'], [], false, false],
    'waits for its repository' => [[], ['blocked_reason' => ThreadBlockReason::WaitingForRepository], false, false],
    'waits only for the limit of its own parent' => [['child_awake_limit' => 1], [], true, false],
    'closed' => [[], ['status' => 'closed'], false, false],
    'a research sub-thread' => [[], ['kind' => ThreadKind::Research], false, false],
]);

it('lets two people over their share not keep each other from a free place', function () {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 2]);
    foreach (User::factory()->count(2)->create() as $person) {
        foreach (range(1, 3) as $number) {
            stackLifeAwake($person);
        }
        stackLifeWaiting($person);
    }

    $this->artisan('yak:thread-sandboxes');

    expect(Thread::query()->where('blocked_reason', ThreadBlockReason::WaitingForSandbox)->count())->toBe(0);
});

it('says the place in line, and lets Run next move a thread to the front without stopping another', function () {
    config(['yak.threads.awake_cap' => 1]);
    [$presser, $neighbour] = User::factory()->count(2)->create()->all();
    $busy = stackLifeAwake($neighbour);
    $first = stackLifeWaiting(User::factory()->create(), 10);
    $mine = stackLifeWaiting($presser, 1);
    app(ThreadParticipants::class)->record($mine, $neighbour);

    expect(ThreadWaitingData::for($mine, $presser))->toMatchArray(['place' => 2, 'total' => 2, 'canRunNext' => true, 'isNext' => false])
        ->and(ThreadWaitingData::for($busy, $presser))->toBeNull();

    $this->actingAs($presser)->post(route('threads.run-next', $mine))->assertRedirect();
    $stamp = $mine->fresh()->waiting_priority_at;
    $this->travel(5)->seconds();
    $this->post(route('threads.run-next', $mine))->assertRedirect()->assertSessionHasNoErrors();

    expect($stamp)->not->toBeNull()
        ->and($mine->fresh()->waiting_priority_at->equalTo($stamp))->toBeTrue()
        ->and(ThreadWaitingData::for($mine->fresh(), $presser))->toMatchArray(['place' => 1, 'canRunNext' => false, 'isNext' => true])
        ->and(ThreadWaitingData::for($first->fresh(), $neighbour)['place'])->toBe(2)
        ->and($busy->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(DB::table('thread_events')->where('thread_id', $mine->id)->where('type', 'action')->pluck('payload')->map(fn (string $payload): string => json_decode($payload, true)['kind'])->all())->toBe(['queue.run_next']);

    // A thread that stopped waiting shows its new state instead of an error page.
    $mine->update(['blocked_reason' => null, 'blocked_at' => null, 'waiting_priority_at' => null]);
    $this->post(route('threads.run-next', $mine))->assertRedirect()->assertSessionHasNoErrors();
    expect($mine->fresh()->waiting_priority_at)->toBeNull();
});

it('lets only a person who can drive the thread press Run next', function () {
    $mine = stackLifeWaiting(User::factory()->create(), 1, ['visibility' => 'private']);

    $this->actingAs(User::factory()->create())->post(route('threads.run-next', $mine))->assertNotFound();

    expect($mine->fresh()->waiting_priority_at)->toBeNull();
});

it('gives a free place to people before automations, then to who has the fewest, then to who waited longest', function (string $rule) {
    config(['yak.threads.awake_cap' => 3]);
    Event::fake([ThreadSandboxSlotFreed::class]);
    [$busy, $fresh] = User::factory()->count(2)->create()->all();

    if ($rule === 'automation') {
        stackLifeAwake(null);
        stackLifeAwake(null);
        $loser = stackLifeWaiting(null, 60, ['source' => ThreadSource::Automation]);
        $winner = stackLifeWaiting($fresh, 1);
    } elseif ($rule === 'fewest') {
        stackLifeAwake($busy);
        stackLifeAwake($busy);
        $loser = stackLifeWaiting($busy, 30);
        $winner = stackLifeWaiting($fresh, 1);
    } else {
        stackLifeAwake(null);
        stackLifeAwake(null);
        $loser = stackLifeWaiting($busy, 1);
        $winner = stackLifeWaiting($fresh, 30);
    }

    $this->artisan('yak:thread-sandboxes')->assertSuccessful();

    Event::assertDispatchedTimes(ThreadSandboxSlotFreed::class, 1);
    Event::assertDispatched(ThreadSandboxSlotFreed::class, fn (ThreadSandboxSlotFreed $event): bool => $event->thread->id === $winner->id);
    expect($loser->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox);
})->with(['automation', 'fewest', 'longest']);

it('keeps the place that becomes free for the thread that was moved to the front', function () {
    config(['yak.threads.awake_cap' => 2]);
    [$neighbour, $presser, $third] = User::factory()->count(3)->create()->all();
    $busy = stackLifeAwake($neighbour);
    stackLifeAwake($neighbour);
    $older = stackLifeWaiting($third, 30);
    $chosen = stackLifeWaiting($presser, 1);
    app(WaitingPlace::class)->runNext($chosen, $presser);
    $newcomer = Thread::factory()->stopped()->create(['owner_user_id' => $third->id]);
    $lifecycle = app(ThreadSandbox::class);

    // Between two sweeps somebody else asks first.
    $busy->update(['sandbox_state' => ThreadSandboxState::Stopped]);
    expect($lifecycle->ensureAwake($newcomer)->waitingForSlot)->toBeTrue()
        ->and($lifecycle->ensureAwake($older)->waitingForSlot)->toBeTrue();

    $this->artisan('yak:thread-sandboxes');
    expect($chosen->fresh()->blocked_reason)->toBeNull()
        ->and($chosen->fresh()->waiting_priority_at)->not->toBeNull()
        ->and($older->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox)
        ->and($lifecycle->ensureAwake($newcomer->fresh())->waitingForSlot)->toBeTrue()
        ->and($lifecycle->ensureAwake($chosen->fresh())->ready)->toBeTrue()
        ->and($chosen->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($chosen->fresh()->waiting_priority_at)->toBeNull()
        ->and($chosen->fresh()->blocked_at)->toBeNull()
        ->and($chosen->fresh()->place_taken_at)->toBeNull();
});

it('keeps the rank of a thread that got its place but could not wake', function () {
    $since = now()->subMinutes(30);
    $waiting = stackLifeWaiting(null, 30, ['waiting_priority_at' => now()->subMinutes(5)]);
    $this->artisan('yak:thread-sandboxes');
    expect($waiting->fresh()->blocked_reason)->toBeNull();

    app(SandboxManager::class)->memoryBytes = 1024 ** 3;

    expect(app(ThreadSandbox::class)->ensureAwake($waiting->fresh())->waitingForSlot)->toBeTrue()
        ->and($waiting->fresh()->blocked_at->equalTo($since))->toBeTrue()
        ->and($waiting->fresh()->waiting_priority_at)->not->toBeNull();
});

it('wakes the sandbox of a waiting turn outside of a transaction, so other workers see its place', function () {
    $levels = [];
    $outside = DB::transactionLevel();
    $thread = Thread::factory()->stopped()->create(['claude_account_id' => ClaudeAccount::factory()->create()->id]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'claude_account_id' => $thread->claude_account_id, 'turn_state' => TurnState::WaitingForSandbox]);
    $this->mock(ThreadSandbox::class)->shouldReceive('ensureAwake')->andReturnUsing(function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        return SandboxWake::waitingForSlot();
    });

    app(ThreadTurns::class)->resumeWaiting();

    expect($levels)->toBe([$outside])
        ->and($run->fresh()->turn_state)->toBe(TurnState::WaitingForSandbox);
});

it('lets a stop win that comes in while the sandbox wakes, and frees the account', function (string $wake) {
    $account = ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]);
    $thread = Thread::factory()->stopped()->create(['claude_account_id' => $account->id]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'claude_account_id' => $account->id, 'turn_state' => TurnState::WaitingForSandbox]);
    $sandbox = $this->mock(ThreadSandbox::class);
    $sandbox->shouldReceive('holdAwake', 'releaseHold', 'pauseIfIdle');
    $sandbox->shouldReceive('ensureAwake')->once()->andReturnUsing(function () use ($thread, $wake): SandboxWake {
        app(ThreadTurns::class)->stop($thread);

        return SandboxWake::{$wake}();
    });

    app(ThreadTurns::class)->resumeWaiting();

    expect($run->fresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($thread->fresh()->blocked_reason)->toBeNull()
        ->and(app(AccountConcurrency::class)->heldCount($account))->toBe(0);
})->with(['waitingForSlot', 'ready']);

it('frees the account slot each time a sandbox does not start', function () {
    $account = ClaudeAccount::factory()->create(['max_concurrent_turns' => 1]);
    $thread = Thread::factory()->stopped()->create(['claude_account_id' => $account->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'claude_account_id' => $account->id, 'turn_state' => TurnState::WaitingForAccount]);
    $sandbox = $this->mock(ThreadSandbox::class);
    $sandbox->shouldReceive('holdAwake', 'releaseHold', 'pauseIfIdle');
    $sandbox->shouldReceive('ensureAwake')->times(5)->andThrow(new RuntimeException('The sandbox is down.'));

    foreach (range(1, 5) as $pass) {
        app(ThreadTurns::class)->resumeWaiting();

        expect(app(AccountConcurrency::class)->heldCount($account))->toBe(0);
    }
});

it('copies a stopped parent as it is, and wakes it only when the copy fails', function () {
    $parent = stackLifeParent(['sandbox_state' => ThreadSandboxState::Stopped]);
    $copied = stackLifeAskForPart($parent, 'copied');

    app(ChildSpawner::class)->start($copied);

    expect(stackLifeTurns($copied))->toBe(1)
        ->and($parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);

    $partial = Mockery::mock(app(SandboxManager::class))->makePartial();
    $partial->shouldReceive('copyFrom')->andThrow(new RuntimeException('copy failed'));
    app()->instance(SandboxManager::class, $partial);
    app(ChildSpawner::class)->start(stackLifeAskForPart($parent, 'cloned'));

    expect($parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

it('lets the work after a turn wait for a place as long as it takes', function (string $finisher) {
    $payload = json_decode((fn (): string => $this->createPayload(new $finisher(1), 'yak-claude'))->call(new SyncQueue), true);

    // 0 overrules the three tries of the worker; only errors count.
    expect($payload['maxTries'])->toBe(0)
        ->and($payload['maxExceptions'])->toBe(3);
})->with([FinishRunYakTurnJob::class, FinishFollowUpTurnJob::class]);

it('adds and removes the column of a taken place, any number of times', function () {
    $migration = require database_path('migrations/2026_12_31_000014_add_place_taken_at_to_threads.php');

    $migration->up();
    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('threads', 'place_taken_at'))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumn('threads', 'place_taken_at'))->toBeTrue();
});

it('names the configured idle time in the waiting notice', function () {
    config(['yak.threads.eviction_grace_minutes' => 7]);

    $notice = ThreadNoticeData::for(stackLifeWaiting(null), null);

    expect($notice['body'])->toContain('after 7 idle minutes');
});
