<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Exceptions\SandboxCommandFailed;
use App\Jobs\Sandboxes\MoveWaitingThreadJob;
use App\Jobs\Threads\ResumeWaitingTurnJob;
use App\Models\ClaudeAccount;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\WaitingPlace;
use App\Services\Threads\WaitingThreadMove;
use App\Services\Threads\WipPreserver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\LocalGitSandboxManager;

const MOVE_GB = 1024 ** 3;

beforeEach(function (): void {
    Queue::fake()->except(ResumeWaitingTurnJob::class);
    Sleep::fake();
    $this->freezeSecond();
    config()->set([
        'yak.threads.awake_cap' => 1,
        'yak.threads.person_awake_cap' => 10,
        'yak.threads.awake_cap_automation' => 10,
        'yak.threads.eviction_grace_minutes' => 10,
        'yak.threads.memory_floor_gb' => 8,
        'yak.threads.pool_watermark_percent' => 80,
    ]);
    $this->directory = sys_get_temp_dir() . '/yak-move-' . uniqid();
    mkdir($this->directory);
    $this->git = LocalGitSandboxManager::withRepository($this->directory);
    app()->instance(SandboxManager::class, $this->git);
    $this->repository = Repository::factory()->create(['slug' => 'app', 'sandbox_snapshot' => 'yak-tpl-app/ready-v1']);
});

afterEach(fn () => File::deleteDirectory($this->directory));

/** A runner that takes threads, answers and has a ready copy of the repository. */
function moveRunner(string $name, int $cap = 1, int $availableGb = 48): SandboxServer
{
    moveReading($name, $availableGb);
    SandboxTemplateCopy::factory()->ready()->create([
        'server' => $name,
        'repository_id' => test()->repository->id,
        'source' => 'yak-tpl-app/ready-v1',
        'version' => '1',
        'container' => TemplateCopies::containerName('yak-tpl-app', '1', test()->repository->id),
    ]);

    return SandboxServer::factory()->create(['name' => $name, 'accepts_threads' => true, 'awake_cap' => $cap]);
}

function moveReading(string $name, int $availableGb = 48): void
{
    reachableServer($name, ['memory_total' => 64 * MOVE_GB, 'memory_available' => $availableGb * MOVE_GB, 'load1' => 1.0, 'cpu_threads' => 10, 'pool_used' => 10]);
}

function moveThread(array $attributes): Thread
{
    return Thread::factory()->create([
        'repo' => 'app',
        'branch' => test()->git->branch,
        'sandbox_container' => 'yak-thread-' . fake()->unique()->numberBetween(1, 99999),
        'last_activity_at' => now(),
        ...$attributes,
    ])->refresh();
}

/** Takes the only place of the server, and cannot be stopped. */
function fillServer(?string $server): Thread
{
    return moveThread(['sandbox_host' => $server, 'sandbox_state' => ThreadSandboxState::Running]);
}

/** A thread with a stopped sandbox whose turn waits for a place, as {@see ThreadTurns} leaves it. */
function waitsOn(?string $server, array $attributes = []): Thread
{
    $thread = moveThread([
        'sandbox_host' => $server,
        'sandbox_state' => ThreadSandboxState::Stopped,
        'sandbox_state_changed_at' => now()->subHour(),
        'blocked_reason' => ThreadBlockReason::WaitingForSandbox,
        'blocked_at' => now()->subMinutes(2),
        'lock_holder' => ThreadLockHolder::Sandbox,
        ...$attributes,
    ]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::WaitingForSandbox, 'started_at' => now()]);

    return $thread;
}

/** @return list<int> the threads whose move is queued */
function queuedMoves(): array
{
    return Queue::pushed(MoveWaitingThreadJob::class)->map(fn (MoveWaitingThreadJob $job): int => $job->threadId)->all();
}

function queueMoves(): void
{
    app(WaitingThreadMove::class)->queue();
}

function runMove(Thread $thread): void
{
    Queue::pushed(MoveWaitingThreadJob::class)->last(fn (MoveWaitingThreadJob $job): bool => $job->threadId === $thread->id)
        ->handle(app(WaitingThreadMove::class));
}

/** @return list<string> what happened to sandboxes, without the commands inside */
function moveOperations(): array
{
    return array_values(array_filter(array_column(test()->git->calls, 'operation'), fn (string $operation): bool => $operation !== 'exec'));
}

test('the sweep moves a waiting thread to the server with a free place, with its work', function (?string $from, string $to): void {
    moveRunner('runner-1');
    fillServer($from);
    $thread = waitsOn($from, ['waiting_priority_at' => $priority = now()->subMinute()]);
    file_put_contents("{$this->git->workspace}/work.txt", 'precious');

    $this->artisan('yak:thread-sandboxes')->assertSuccessful();

    expect(queuedMoves())->toBe([$thread->id])->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);

    runMove($thread);

    expect($this->git->git(['show', "{$this->git->branch}:work.txt"]))->toBe('precious')
        ->and(moveOperations())->toBe(['start', 'destroy'])
        ->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($thread->sandbox_host)->toBe($to)
        ->and($thread->blocked_reason)->toBeNull()
        ->and($thread->waiting_priority_at?->equalTo($priority))->toBeTrue()
        ->and(app(SandboxCapacity::class)->placeServer($thread))->toBe($to);
})->with([
    'from the main server' => [null, 'runner-1'],
    'from a runner' => ['runner-1', 'local'],
]);

test('the next start rebuilds the sandbox on the other server and tells the agent about it', function (): void {
    moveRunner('runner-1');
    fillServer(null);
    $thread = waitsOn(null);
    queueMoves();
    runMove($thread);
    $this->git->calls = [];

    app(ThreadSandbox::class)->ensureAwake($thread->refresh());

    $notes = array_filter($this->git->calls, fn (array $call): bool => str_contains((string) ($call['arguments']['stdin'] ?? ''), 'Sandbox-only state'));
    expect(moveOperations())->toContain('create')
        ->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($thread->sandbox_host)->toBe('runner-1')
        ->and($thread->restoreSteps()->exists())->toBeTrue()
        ->and($notes)->not->toBeEmpty();
});

test('a thread without its place yet waits in the line with its rank', function (): void {
    moveRunner('runner-1');
    fillServer(null);
    $thread = waitsOn(null);
    queueMoves();
    // Somebody else takes the place while the work is saved.
    $this->mock(WaitingPlace::class)->shouldReceive('line')->andReturn(collect([$thread]))->shouldReceive('handOut');

    runMove($thread);

    expect($thread->refresh()->sandbox_host)->toBeNull()
        ->and($thread->isBoundToServer())->toBeFalse()
        ->and($thread->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox)
        ->and($thread->blocked_at?->equalTo(now()->subMinutes(2)))->toBeTrue();
});

test('nothing moves unless every condition holds, neither from the sweep nor in a job that waited', function (Closure $spoil): void {
    moveRunner('runner-1');
    moveRunner('runner-2');
    fillServer('runner-1');
    fillServer(null);
    $thread = waitsOn('runner-1');
    queueMoves();
    expect(queuedMoves())->toBe([$thread->id]);

    $spoil($thread);
    runMove($thread);

    expect(moveOperations())->toBe([])->and($thread->refresh()->sandbox_host)->toBe('runner-1');

    Queue::fake();
    queueMoves();

    expect(queuedMoves())->toBe([]);
})->with([
    'waits for less than two minutes' => fn (Thread $thread) => $thread->update(['blocked_at' => now()->subSeconds(119)]),
    'waits no more' => fn (Thread $thread) => $thread->update(['blocked_reason' => null]),
    'closed' => fn (Thread $thread) => $thread->update(['status' => 'closed']),
    'a sandbox that is awake' => fn (Thread $thread) => $thread->update(['sandbox_state' => ThreadSandboxState::Paused]),
    'a sandbox without a name' => fn (Thread $thread) => $thread->update(['sandbox_container' => null]),
    'its server has a place again' => fn () => SandboxServer::query()->where('name', 'runner-1')->update(['awake_cap' => 2]),
    'an idle sandbox on its server can stop' => fn () => Thread::query()->where('sandbox_host', 'runner-1')->where('sandbox_state', ThreadSandboxState::Running)
        ->update(['sandbox_state' => ThreadSandboxState::Paused, 'last_activity_at' => now()->subHour()]),
    'the other server is full' => fn () => fillServer('runner-2'),
    'the other server is short of memory' => fn () => moveReading('runner-2', availableGb: 7),
    'the other server takes no threads' => fn () => SandboxServer::query()->where('name', 'runner-2')->update(['accepts_threads' => false]),
    'the other server has no copy' => fn () => SandboxTemplateCopy::query()->where('server', 'runner-2')->delete(),
    'its own server is short of memory' => fn () => moveReading('runner-1', availableGb: 7),
    'its own server is silent' => fn () => app('test.reachable-servers')->offsetUnset('broker:host@runner-1'),
    'its own server is paused' => fn () => app(SandboxServers::class)->pause('runner-1'),
    'a data copy, with a place on the main server' => function (): void {
        config(['yak.threads.awake_cap' => 2]);
        Dataset::factory()->create(['repository_id' => test()->repository->id, 'current_version_id' => 1]);
    },
    'a template that must be built again, with a place on the main server' => function (): void {
        config(['yak.threads.awake_cap' => 2]);
        test()->repository->update(['sandbox_base_version' => 0]);
    },
    'the share of the person is full' => function (Thread $thread): void {
        config(['yak.threads.person_awake_cap' => 1]);
        $owner = User::factory()->create();
        Thread::query()->withoutGlobalScopes()->update(['owner_user_id' => $owner->id]);
        moveThread(['owner_user_id' => User::factory()->create()->id, 'sandbox_container' => null, 'sandbox_state' => ThreadSandboxState::None, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    },
    'work that its owner has not published' => fn (Thread $thread) => $thread->update(['visibility' => 'private', 'unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]),
    'an open terminal' => fn (Thread $thread) => app(ThreadSandbox::class)->markSessionOpen($thread),
    'work after a turn' => fn (Thread $thread) => app(ThreadSandbox::class)->holdAwake($thread, 60),
    'a person who holds the sandbox' => fn (Thread $thread) => TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Completed]),
    'a sub-thread that shares it' => fn (Thread $thread) => Thread::factory()->child($thread)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $thread->sandbox_container, 'sandbox_host' => 'runner-1', 'sandbox_state' => ThreadSandboxState::Stopped]),
    'a sub-thread that waits to copy it' => fn (Thread $thread) => Thread::factory()->child($thread)->create(['repo' => 'app', 'queued_for_slot_at' => now()]),
    'a sub-thread that starts' => fn (Thread $thread) => Thread::factory()->child($thread)->create(['repo' => 'app', 'start_requested_at' => now()]),
    'a place kept by "Run next"' => fn () => moveThread(['sandbox_host' => 'runner-2', 'sandbox_state' => ThreadSandboxState::Stopped, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now(), 'waiting_priority_at' => now()]),
]);

test('a sub-thread in another repository does not hold the move up', function (): void {
    moveRunner('runner-1');
    fillServer(null);
    $thread = waitsOn(null);
    Thread::factory()->child($thread)->create(['repo' => 'other', 'queued_for_slot_at' => now()]);

    queueMoves();

    expect(queuedMoves())->toBe([$thread->id]);
});

test('work that cannot be saved stays with its thread, and the next try is not before 30 minutes', function (Closure $spoil): void {
    moveRunner('runner-1');
    fillServer(null);
    $thread = waitsOn(null);
    file_put_contents("{$this->git->workspace}/work.txt", 'precious');
    $spoil($thread);
    queueMoves();

    runMove($thread);

    expect(moveOperations())->toBe(['start', 'stop'])
        ->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($thread->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox)
        ->and($thread->blocked_at?->equalTo(now()->subMinutes(2)))->toBeTrue()
        ->and(file_get_contents("{$this->git->workspace}/work.txt"))->toBe('precious');

    // Without the reason of the failure only the 30 minutes count.
    $failure = Cache::pull($key = "wip-preserver:failure:{$thread->id}");
    $this->travel(29)->minutes();
    moveReading('runner-1');
    queueMoves();
    expect(queuedMoves())->toHaveCount(1);

    // With it the thread waits longer, because the sandbox refuses another try for an hour after a failed push.
    $this->travel(2)->minutes();
    moveReading('runner-1');
    Cache::put($key, $failure);
    queueMoves();
    expect(queuedMoves())->toHaveCount(1);

    Cache::forget($key);
    queueMoves();
    expect(queuedMoves())->toHaveCount(2);
})->with([
    'a push that fails' => fn () => test()->git->rejectPushes(),
    'files that are not on a branch' => fn (Thread $thread) => $thread->update(['branch' => null]),
]);

test('a sandbox that something else works on stays, and is tried again in the next minute', function (): void {
    moveRunner('runner-1');
    fillServer(null);
    $thread = waitsOn(null);
    queueMoves();
    $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), 60);
    $lock->get();

    runMove($thread);

    expect(moveOperations())->toBe([])->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);

    $lock->release();
    queueMoves();
    expect(queuedMoves())->toHaveCount(2);
});

/** Runs a step while the sandbox is awake to save its work, as another worker would. */
function whileSaving(Closure $step): void
{
    test()->mock(SessionFileSync::class)->shouldReceive('syncFromSandbox')->once()->andReturnUsing($step);
}

test('a refusal without a try costs the 30 minutes too', function (): void {
    moveRunner('runner-1');
    fillServer(null);
    $thread = waitsOn(null);
    // Nothing that the move looks at, so only the sandbox itself refuses.
    Cache::put("thread-sandbox:preserve-backoff:{$thread->id}", true, 3600);

    foreach (range(1, 10) as $minute) {
        queueMoves();
        runMove($thread);
        $this->travel(1)->minutes();
        moveReading('runner-1');
    }

    expect(moveOperations())->toBe([])->and(queuedMoves())->toHaveCount(1);
});

test('the sandbox goes back to sleep when the move has no use any more after the save', function (Closure $change): void {
    moveRunner('runner-1');
    $busy = fillServer(null);
    $thread = waitsOn(null);
    file_put_contents("{$this->git->workspace}/work.txt", 'precious');
    queueMoves();
    whileSaving(fn () => $change($thread, $busy));

    runMove($thread);

    expect(moveOperations())->toBe(['start', 'stop'])
        ->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($thread->sandbox_container)->not->toBeNull()
        ->and($this->git->git(['show', "{$this->git->branch}:work.txt"]))->toBe('precious');
})->with([
    'the turn is stopped' => fn (Thread $thread) => app(ThreadTurns::class)->stop($thread->refresh()),
    'the thread is closed' => fn (Thread $thread) => Thread::query()->whereKey($thread->id)->update(['status' => 'closed']),
    'its own server has a place again' => fn (Thread $thread, Thread $busy) => $busy->update(['sandbox_state' => ThreadSandboxState::Stopped]),
]);

test('a turn that asks for its sandbox during the save waits on with its rank', function (): void {
    moveRunner('runner-1');
    fillServer(null);
    $thread = waitsOn(null);
    TaskRun::query()->where('thread_id', $thread->id)->update(['claude_account_id' => ClaudeAccount::factory()->create()->id]);
    queueMoves();
    $during = null;
    whileSaving(function () use ($thread, &$during): void {
        app(ThreadTurns::class)->resumeWaiting();
        app(WaitingPlace::class)->handOut();
        $during = $thread->fresh();
    });

    runMove($thread);

    expect($during->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox)
        ->and($during->blocked_at->equalTo(now()->subMinutes(2)))->toBeTrue()
        ->and($during->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(TaskRun::query()->where('thread_id', $thread->id)->sole()->turn_state)->toBe(TurnState::WaitingForSandbox)
        ->and(moveOperations())->toBe(['start', 'destroy'])
        ->and($thread->refresh()->sandbox_host)->toBe('runner-1');
});

test('a conversation that cannot be saved keeps the sandbox', function (): void {
    moveRunner('runner-1');
    fillServer(null);
    $thread = waitsOn(null);
    queueMoves();
    whileSaving(fn () => throw new RuntimeException('no store'));

    runMove($thread);

    expect(moveOperations())->toBe(['start', 'stop'])
        ->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($thread->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox)
        ->and(WipPreserver::lastFailure($thread))->toBe(WipPreserver::CONVERSATION_NOT_SAVED);
});

test('a delete that throws gives the mark back, and the sandbox stays with its thread', function (): void {
    moveRunner('runner-1');
    fillServer(null);
    $thread = waitsOn(null);
    queueMoves();
    $this->git->failNextDestroy();

    expect(fn () => runMove($thread))->toThrow(SandboxCommandFailed::class)
        ->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($thread->sandbox_container)->not->toBeNull()
        ->and(Cache::has("waiting-move:mark:{$thread->id}"))->toBeFalse()
        // The turn goes on in the sandbox that the save left awake.
        ->and(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and(moveOperations())->not->toContain('create');
});

test('three moves at most work together, one for each server they leave', function (): void {
    moveRunner('runner-9', cap: 20);
    $threads = collect(['runner-1', 'runner-1', 'runner-2', null, 'runner-3'])->map(function (?string $server): Thread {
        if ($server !== null && SandboxServer::query()->where('name', $server)->doesntExist()) {
            moveRunner($server);
        }

        Thread::query()->where('sandbox_host', $server)->where('sandbox_state', ThreadSandboxState::Running)->exists() || fillServer($server);
        test()->travel(1)->seconds();

        return waitsOn($server);
    });
    $ids = $threads->pluck('id')->all();

    queueMoves();
    queueMoves();
    expect(queuedMoves())->toBe([$ids[0], $ids[2], $ids[3]]);

    // A thread whose turn was stopped left the line, but its job still counts.
    $threads[2]->update(['blocked_reason' => null]);
    queueMoves();
    expect(queuedMoves())->toHaveCount(3);

    runMove($threads[2]);
    expect($threads[2]->refresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
    queueMoves();
    expect(queuedMoves())->toBe([$ids[0], $ids[2], $ids[3], $ids[4]]);

    runMove($threads[0]);
    queueMoves();
    expect(queuedMoves())->toHaveCount(5)->and(queuedMoves()[4])->toBe($ids[1]);
});

test('two threads do not move for one free place', function (): void {
    moveRunner('runner-1');
    fillServer(null);
    $first = waitsOn(null, ['blocked_at' => now()->subMinutes(9)]);
    $second = waitsOn(null);

    queueMoves();
    runMove($first);
    queueMoves();

    expect(queuedMoves())->toBe([$first->id])
        ->and($first->refresh()->sandbox_host)->toBe('runner-1')
        ->and($second->refresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('a second delivery of a job, and a job whose mark ran out, do nothing', function (): void {
    moveRunner('runner-1');
    fillServer(null);
    $thread = waitsOn(null);
    queueMoves();
    $mark = Queue::pushed(MoveWaitingThreadJob::class)->sole()->mark;
    Cache::put("waiting-move:started:{$mark}", true, 60);

    runMove($thread);
    (new MoveWaitingThreadJob($thread->id, 'another'))->handle(app(WaitingThreadMove::class));

    expect(moveOperations())->toBe([])->and(Cache::get("waiting-move:mark:{$thread->id}"))->toBe($mark);
});

test('with only the main server nothing is asked and nothing moves', function (): void {
    fillServer(null);
    waitsOn(null);
    $move = app(WaitingThreadMove::class);
    DB::enableQueryLog();

    $move->queue();

    expect(array_column(DB::getQueryLog(), 'query'))->toHaveCount(1)
        ->and(DB::getQueryLog()[0]['query'])->toContain('sandbox_servers');
    $this->artisan('yak:thread-sandboxes')->assertSuccessful();
    Queue::assertNotPushed(MoveWaitingThreadJob::class);
});

test('the sweeps still leave a sandbox whose turn waits for a place', function (): void {
    $thread = waitsOn(null, ['last_activity_at' => now()->subYear()]);

    app(ThreadSandbox::class)->destroy($thread);

    expect(moveOperations())->toBe([])->and($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});
