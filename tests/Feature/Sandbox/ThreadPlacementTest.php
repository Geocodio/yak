<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\EvictionReason;
use App\Enums\PlacementReason;
use App\Enums\RepositoryPermission;
use App\Enums\TemplateCopyStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\TurnState;
use App\Jobs\Threads\HandOutSandboxPlacesJob;
use App\Models\ClaudeAccount;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\SandboxEviction;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\SandboxWarmup;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlacement;
use App\Models\User;
use App\Services\Ask\AskSandboxes;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\WaitingPlace;
use App\Services\Threads\WarmSandboxes;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;

const PLACEMENT_GB = 1024 ** 3;

beforeEach(function (): void {
    Process::preventStrayProcesses();
    Queue::fake();
    Sleep::fake();
    $this->freezeSecond();
    config()->set([
        'yak.threads.awake_cap' => 4,
        'yak.threads.person_awake_cap' => 4,
        'yak.threads.awake_cap_automation' => 3,
        'yak.threads.eviction_grace_minutes' => 10,
        'yak.threads.memory_floor_gb' => 8,
        'yak.threads.pool_watermark_percent' => 80,
    ]);
    // The main server is fuller than an empty runner, unless a test says otherwise.
    app(SandboxManager::class)->cpuRatio = 0.5;
    app(SandboxManager::class)->memoryBytes = 32 * PLACEMENT_GB;
    app(SandboxManager::class)->totalMemoryBytes = 64 * PLACEMENT_GB;
    $this->repository = Repository::factory()->create(['slug' => 'app', 'sandbox_snapshot' => 'yak-tpl-app/ready-v1']);
});

/** The reading of a runner with 10 CPU threads and 64 GB. */
function runnerReading(string $name, float $load = 1.0, int $availableGb = 48, int $poolUsed = 10): void
{
    reachableServer($name, ['memory_total' => 64 * PLACEMENT_GB, 'memory_available' => $availableGb * PLACEMENT_GB, 'load1' => $load, 'cpu_threads' => 10, 'pool_used' => $poolUsed]);
}

/** A runner that takes threads, answers and has a ready copy of the repository. */
function threadRunner(string $name, array $attributes = [], float $load = 1.0, int $availableGb = 48): SandboxServer
{
    runnerReading($name, $load, $availableGb);
    SandboxTemplateCopy::factory()->ready()->create([
        'server' => $name,
        'repository_id' => test()->repository->id,
        'source' => 'yak-tpl-app/ready-v1',
        'version' => '1',
        'container' => TemplateCopies::containerName('yak-tpl-app', '1', test()->repository->id),
    ]);

    return SandboxServer::factory()->create(['name' => $name, 'accepts_threads' => true, ...$attributes]);
}

function newThread(array $attributes = []): Thread
{
    return Thread::factory()->create(['repo' => 'app', ...$attributes])->refresh();
}

function runningOn(?string $server, array $attributes = []): Thread
{
    return newThread(['sandbox_container' => 'yak-thread-' . fake()->unique()->numberBetween(1, 99999), 'sandbox_host' => $server, 'sandbox_state' => ThreadSandboxState::Running, ...$attributes]);
}

function idleOn(?string $server, int $hoursAgo, array $attributes = []): Thread
{
    return runningOn($server, ['sandbox_state' => ThreadSandboxState::Paused, 'last_activity_at' => now()->subHours($hoursAgo), ...$attributes]);
}

function waitsFirst(array $attributes = []): Thread
{
    return newThread(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now(), 'waiting_priority_at' => now(), ...$attributes]);
}

/** @return list<string> */
function serversOf(Thread $thread): array
{
    return app(SandboxPlacement::class)->serversFor($thread);
}

function takesPlace(Thread $thread): EvictionReason|bool
{
    return app(SandboxCapacity::class)->takePlace($thread);
}

test('without a runner a thread goes to the main server and nothing else is read', function (): void {
    $this->partialMock(SandboxServers::class)->shouldNotReceive('reading');
    $manager = $this->mock(SandboxManager::class);
    $manager->shouldReceive('availableMemoryBytes')->once()->andReturn(32 * PLACEMENT_GB);
    $thread = newThread();

    expect(takesPlace($thread))->toBeTrue()
        ->and($thread->refresh()->sandboxServer())->toBe('local')
        ->and($thread->place_taken_at)->not->toBeNull()
        ->and(ThreadPlacement::query()->exists())->toBeFalse();
});

test('a runner that may take the thread comes before a fuller main server', function (): void {
    threadRunner('runner-1');
    $thread = newThread();

    expect(serversOf($thread))->toBe(['runner-1', 'local'])
        ->and(takesPlace($thread))->toBeTrue()
        ->and($thread->refresh()->sandbox_host)->toBe('runner-1')
        ->and($thread->place_taken_at)->not->toBeNull();
});

test('a runner that may not take a new sandbox is left out', function (Closure $spoil): void {
    $runner = threadRunner('runner-1');
    $spoil($runner);

    expect(serversOf(newThread()))->toBe(['local']);
})->with([
    'threads off' => [fn (SandboxServer $runner) => $runner->update(['accepts_threads' => false])],
    'draining' => [fn (SandboxServer $runner) => $runner->update(['state' => 'draining'])],
    'stale reading' => [fn () => test()->travel(31)->seconds()],
    'paused' => [fn () => app(SandboxServers::class)->pause('runner-1')],
    'its network is not in the settings yet' => [fn () => config(['yak.sandbox.networks' => 'runner-2=10.0.0.0/8'])],
    'full disk' => [fn () => runnerReading('runner-1', poolUsed: 81)],
    'no copy' => [fn () => SandboxTemplateCopy::query()->delete()],
    'copy not ready' => [fn () => SandboxTemplateCopy::query()->update(['status' => TemplateCopyStatus::Copying])],
    'old copy' => [fn () => test()->repository->update(['sandbox_snapshot' => 'yak-tpl-app/ready-v2'])],
    'dataset' => [fn () => Dataset::factory()->create(['repository_id' => test()->repository->id, 'current_version_id' => 1])],
]);

test('a dataset without a version keeps nothing on the main server', function (): void {
    threadRunner('runner-1');
    Dataset::factory()->create(['repository_id' => $this->repository->id, 'current_version_id' => null]);

    expect(serversOf(newThread()))->toBe(['runner-1', 'local']);
});

test('a thread without a repository of its own goes to the main server', function (string $repo): void {
    threadRunner('runner-1');

    expect(serversOf(newThread(['repo' => $repo])))->toBe(['local']);
})->with(['the workspace' => Repository::WORKSPACE_SLUG, 'no row' => 'gone/away']);

test('a thread with a sandbox stays on its server, whatever the state of that server is', function (ThreadSandboxState $state): void {
    threadRunner('runner-1');
    threadRunner('runner-2', ['state' => 'draining', 'accepts_threads' => false]);

    expect(serversOf(runningOn('runner-2', ['sandbox_state' => $state])))->toBe(['runner-2'])
        ->and(serversOf(runningOn('runner-9', ['sandbox_state' => $state])))->toBe(['runner-9'])
        ->and(serversOf(runningOn(null, ['sandbox_state' => $state])))->toBe(['local']);
})->with([ThreadSandboxState::Starting, ThreadSandboxState::Running, ThreadSandboxState::Paused, ThreadSandboxState::Stopped]);

test('a container that could not be deleted keeps the thread on its server, and a sandbox that is gone does not', function (): void {
    threadRunner('runner-1');

    expect(serversOf(runningOn('runner-9', ['sandbox_state' => ThreadSandboxState::None])))->toBe(['runner-9'])
        ->and(serversOf(runningOn('runner-9', ['sandbox_state' => ThreadSandboxState::Destroying])))->toBe(['runner-9'])
        ->and(serversOf(runningOn('runner-9', ['sandbox_state' => ThreadSandboxState::Destroyed])))->toBe(['runner-9'])
        ->and(serversOf(runningOn(null, ['sandbox_state' => ThreadSandboxState::None])))->toBe(['local'])
        ->and(serversOf(runningOn(null, ['sandbox_state' => ThreadSandboxState::Destroyed])))->toBe(['runner-1', 'local'])
        ->and(serversOf(newThread(['sandbox_host' => 'runner-9'])))->toBe(['runner-1', 'local']);
});

test('a research sub-thread uses the server of its parent', function (): void {
    threadRunner('runner-1');
    $parent = runningOn('runner-9');
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $parent->sandbox_container, 'sandbox_state' => ThreadSandboxState::Running]);

    expect($child->sharesParentSandbox())->toBeTrue()->and(serversOf($child))->toBe(['runner-9']);
});

test('the server with the lowest score comes first', function (array $first, array $second, int $onFirst, int $onSecond): void {
    threadRunner('runner-1', ['awake_cap' => $first[0]], $first[1], $first[2]);
    threadRunner('runner-2', ['awake_cap' => $second[0]], $second[1], $second[2]);
    array_map(fn () => runningOn('runner-1'), array_fill(0, $onFirst, null));
    array_map(fn () => runningOn('runner-2'), array_fill(0, $onSecond, null));

    expect(array_values(array_diff(serversOf(newThread()), ['local'])))->toBe(['runner-2', 'runner-1']);
})->with([
    // [awake_cap, load on 10 threads, available of 64 GB]
    'share of its limit' => [[4, 1.0, 48], [8, 1.0, 48], 2, 2],
    'load' => [[null, 6.0, 48], [null, 3.0, 48], 0, 0],
    'memory' => [[null, 1.0, 16], [null, 1.0, 32], 0, 0],
    'the highest of the three counts' => [[null, 0.0, 16], [null, 7.0, 48], 0, 0],
]);

test('each of the three numbers of the main server counts', function (Closure $fill): void {
    $manager = app(SandboxManager::class);
    [$manager->cpuRatio, $manager->memoryBytes] = [0.0, 64 * PLACEMENT_GB];
    threadRunner('runner-1');
    expect(serversOf(newThread()))->toBe(['local', 'runner-1']);

    $fill($manager);

    expect(serversOf(newThread()))->toBe(['runner-1', 'local']);
})->with([
    'load' => [fn (SandboxManager $manager) => $manager->cpuRatio = 0.3],
    'memory' => [fn (SandboxManager $manager) => $manager->memoryBytes = 40 * PLACEMENT_GB],
    'awake' => [fn () => [runningOn(null), runningOn('local')]],
]);

test('on a tie a runner beats the main server, and runners go by name', function (): void {
    threadRunner('runner-2', load: 5.0);
    threadRunner('runner-1', load: 5.0);

    expect(serversOf(newThread()))->toBe(['runner-1', 'runner-2', 'local']);
});

test('numbers of zero in a reading do no harm', function (): void {
    threadRunner('runner-1');
    reachableServer('runner-1', ['memory_total' => 0, 'memory_available' => 0, 'cpu_threads' => 0, 'pool_total' => 0]);

    expect(serversOf(newThread()))->toBe(['runner-1', 'local']);
});

test('the limit of a server is its own number, or the main limit', function (): void {
    $capacity = app(SandboxCapacity::class);
    threadRunner('runner-1');
    threadRunner('runner-2', ['awake_cap' => 2]);

    expect(array_map($capacity->awakeCap(...), ['local', 'runner-1', 'runner-2']))->toBe([4, 4, 2]);

    SandboxServer::query()->where('name', 'local')->update(['awake_cap' => 1]);
    runningOn(null);

    expect($capacity->awakeCap('local'))->toBe(1)
        ->and(takesPlace(newThread(['repo' => 'gone/away'])))->toBe(EvictionReason::GlobalCap);
});

test('two starts with one place left on each of two servers get one each, and a third gets none', function (): void {
    config(['yak.threads.awake_cap' => 1]);
    threadRunner('runner-1');
    [$first, $second, $third] = [newThread(), newThread(), newThread()];

    expect([takesPlace($first), takesPlace($second), takesPlace($third)])->toBe([true, true, EvictionReason::GlobalCap])
        ->and([$first->refresh()->sandbox_host, $second->refresh()->sandbox_host, $third->refresh()->sandbox_host])->toBe(['runner-1', 'local', null])
        ->and($third->place_taken_at)->toBeNull();
});

test('a second request keeps the server of the place while that server qualifies', function (): void {
    // One place only, so the thread's own place must not count against it.
    $runner = threadRunner('runner-1', ['awake_cap' => 1]);
    $thread = newThread();
    takesPlace($thread);
    threadRunner('runner-2', load: 0.0, availableGb: 64);

    expect(takesPlace($thread))->toBeTrue()->and($thread->refresh()->sandbox_host)->toBe('runner-1');

    $runner->update(['state' => 'draining']);

    expect(takesPlace($thread))->toBeTrue()->and($thread->refresh()->sandbox_host)->toBe('runner-2');
});

test('a place that expired no longer keeps the server', function (): void {
    threadRunner('runner-1');
    $thread = newThread();
    takesPlace($thread);
    $this->travel(11)->minutes();
    runnerReading('runner-1', load: 9.0);

    expect(serversOf($thread->refresh()))->toBe(['local', 'runner-1']);
});

test('the reason is the cap when one allowed server is full by count, else the memory', function (): void {
    threadRunner('runner-1', ['awake_cap' => 1]);
    runnerReading('runner-1', availableGb: 4);
    app(SandboxManager::class)->memoryBytes = 4 * PLACEMENT_GB;

    expect(takesPlace(newThread()))->toBe(EvictionReason::MemoryFloor);

    runningOn('runner-1');

    expect(takesPlace(newThread()))->toBe(EvictionReason::GlobalCap);
});

test('a server below the memory floor is passed over', function (): void {
    threadRunner('runner-1', load: 0.0);
    runnerReading('runner-1', load: 0.0, availableGb: 7);
    app(SandboxManager::class)->cpuRatio = 1.0;
    $thread = newThread();

    expect(serversOf($thread))->toBe(['runner-1', 'local'])
        ->and(takesPlace($thread))->toBeTrue()
        ->and($thread->refresh()->sandbox_host)->toBe('local');
});

test('the share of a person counts over all servers together', function (): void {
    config(['yak.threads.person_awake_cap' => 2]);
    threadRunner('runner-1');
    $owner = User::factory()->create();
    runningOn(null, ['owner_user_id' => $owner->id]);
    $idle = idleOn('runner-1', 2, ['owner_user_id' => $owner->id]);
    newThread(['owner_user_id' => User::factory()->create()->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    // On the main server only, so the candidate is on a server that the thread itself may not use.
    $thread = newThread(['repo' => 'gone/away', 'owner_user_id' => $owner->id]);

    expect(takesPlace($thread))->toBe(EvictionReason::PersonShare)
        ->and(app(SandboxCapacity::class)->evictionCandidate($thread, EvictionReason::PersonShare)?->id)->toBe($idle->id);
});

test('the share of automations counts over all servers together and does not grow', function (): void {
    config(['yak.threads.awake_cap_automation' => 2]);
    threadRunner('runner-1');
    runningOn(null, ['source' => ThreadSource::Automation]);
    $idle = idleOn('runner-1', 2, ['source' => ThreadSource::Automation]);
    $thread = newThread(['repo' => 'gone/away', 'source' => ThreadSource::Automation]);

    expect(takesPlace($thread))->toBe(EvictionReason::AutomationShare)
        ->and(app(SandboxCapacity::class)->evictionCandidate($thread, EvictionReason::AutomationShare)?->id)->toBe($idle->id);
});

test('idle sandboxes on a server that does not answer leave the share of automations to others, and busy ones do not', function (): void {
    config(['yak.threads.awake_cap_automation' => 2]);
    threadRunner('runner-1');
    $automation = ['source' => ThreadSource::Automation];
    idleOn('runner-1', 2, $automation);
    $second = idleOn('runner-1', 2, $automation);
    $thread = newThread(['repo' => 'gone/away', ...$automation]);
    $capacity = app(SandboxCapacity::class);
    expect(takesPlace($thread))->toBe(EvictionReason::AutomationShare);

    unset(app('test.reachable-servers')['broker:host@runner-1']);
    $this->travel(60)->seconds();
    expect($capacity->automationAwakeCount())->toBe(0);

    TaskRun::factory()->create(['thread_id' => $second->id, 'turn_state' => TurnState::Running]);
    expect($capacity->automationAwakeCount())->toBe(1)
        ->and(takesPlace($thread))->toBeTrue();
});

test('idle sandboxes on a server that does not answer leave the share of a person too', function (): void {
    threadRunner('runner-1');
    $owner = User::factory()->create();
    idleOn('runner-1', 2, ['owner_user_id' => $owner->id]);
    $busy = idleOn('runner-1', 2, ['owner_user_id' => $owner->id]);
    TaskRun::factory()->create(['thread_id' => $busy->id, 'turn_state' => TurnState::Running]);
    runningOn(null, ['owner_user_id' => $owner->id]);
    $capacity = app(SandboxCapacity::class);
    app(SandboxServers::class)->pause('runner-1');
    expect($capacity->awakeCountFor($owner->id))->toBe(3);

    unset(app('test.reachable-servers')['broker:host@runner-1']);

    expect($capacity->awakeCountFor($owner->id))->toBe(2);
});

test('run next keeps one place over all servers that its thread may use', function (): void {
    config(['yak.threads.awake_cap' => 1]);
    threadRunner('runner-1');
    $first = waitsFirst();
    $other = newThread();

    // Two free places and one kept: one is left.
    expect(takesPlace($other))->toBeTrue()
        // One free place and one kept: none is left.
        ->and(takesPlace(newThread()))->toBe(EvictionReason::GlobalCap)
        ->and(takesPlace($first))->toBeTrue()
        ->and([$other->refresh()->sandbox_host, $first->refresh()->sandbox_host])->toBe(['runner-1', 'local']);
});

test('run next keeps no place on a server that its thread may not use', function (): void {
    config(['yak.threads.awake_cap' => 1]);
    threadRunner('runner-1');
    waitsFirst(['sandbox_container' => 'yak-thread-1', 'sandbox_state' => ThreadSandboxState::Stopped]);
    [$first, $second] = [newThread(), newThread()];

    expect(takesPlace($first))->toBeTrue()
        ->and($first->refresh()->sandbox_host)->toBe('runner-1')
        ->and(takesPlace($second))->toBe(EvictionReason::GlobalCap);
});

test('the thread takes the server of the oldest idle sandbox of all allowed servers', function (): void {
    config(['yak.threads.awake_cap' => 1]);
    threadRunner('runner-1');
    $onLocal = idleOn(null, 2);
    $onRunner = idleOn('runner-1', 5);
    // Older, but on a server that takes no new sandbox.
    idleOn('runner-9', 9);
    runnerReading('runner-9');
    $thread = newThread();

    expect(app(ThreadSandbox::class)->takePlace($thread))->toBeTrue()
        ->and($thread->refresh()->sandbox_host)->toBe('runner-1')
        ->and($onRunner->refresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($onLocal->refresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and(SandboxEviction::query()->pluck('server')->all())->toBe(['runner-1']);
});

test('for memory only a sandbox on a server below the floor stops', function (): void {
    threadRunner('runner-1');
    runnerReading('runner-1', availableGb: 4);
    idleOn(null, 9);
    $onRunner = idleOn('runner-1', 2);

    expect(app(SandboxCapacity::class)->evictionCandidate(newThread(), EvictionReason::MemoryFloor)?->id)->toBe($onRunner->id);
});

test('a runner that is low on memory costs no warm or sleeping sandbox of the main server', function (): void {
    threadRunner('runner-1');
    runnerReading('runner-1', availableGb: 4);
    $this->mock(WarmSandboxes::class)->shouldReceive('evictOne')->with(['runner-1'])->andReturnFalse();
    $this->mock(AskSandboxes::class)->shouldNotReceive('evictOne');

    expect(app(ThreadSandbox::class)->takePlace(runningOn('runner-1', ['sandbox_state' => ThreadSandboxState::Stopped])))->toBeFalse();
});

test('a sandbox on a server that does not answer is never the one to stop', function (Closure $lose): void {
    config(['yak.threads.person_awake_cap' => 1]);
    $owner = User::factory()->create();
    runnerReading('runner-1');
    idleOn('runner-1', 9, ['owner_user_id' => $owner->id]);
    $onLocal = idleOn(null, 2, ['owner_user_id' => $owner->id]);
    $lose();

    expect(app(SandboxCapacity::class)->evictionCandidate(newThread(['owner_user_id' => $owner->id]), EvictionReason::PersonShare)?->id)->toBe($onLocal->id);
})->with([
    'no reading' => [fn () => test()->travel(31)->seconds()],
    'Incus hangs' => [fn () => app(SandboxServers::class)->pause('runner-1')],
]);

test('the limits for a parent count the servers that the thread may use', function (): void {
    threadRunner('runner-1', ['awake_cap' => 2]);
    $limits = app(ChildAwakeLimit::class);
    $free = newThread(['child_awake_limit' => 0]);

    expect($limits->maximum($free))->toBe(6)
        ->and($limits->maximum(runningOn('runner-1')))->toBe(2);

    array_map(fn () => runningOn(null), range(1, 4));
    expect($limits->hasFreeSlot($free))->toBeTrue()->and(app(SandboxCapacity::class)->canWake($free))->toBeTrue();

    [runningOn('runner-1'), runningOn('runner-1')];
    expect($limits->hasFreeSlot($free))->toBeFalse()->and(app(SandboxCapacity::class)->canWake($free))->toBeFalse();
});

test('a thread that gives its place up without a sandbox has no server', function (Closure $giveUp): void {
    threadRunner('runner-1');
    $thread = newThread();
    takesPlace($thread);

    $giveUp($thread);

    expect($thread->refresh()->sandbox_host)->toBeNull()->and($thread->place_taken_at)->toBeNull();
})->with([
    'the start failed' => [fn (Thread $thread) => app(SandboxCapacity::class)->leavePlace($thread)],
    'the turn ended first' => [function (Thread $thread): void {
        $method = new ReflectionMethod(ThreadTurns::class, 'leaveLine');
        $method->invoke(app(ThreadTurns::class), $thread)->save();
    }],
]);

test('a thread keeps its server after the start while a container is there', function (ThreadSandboxState $state): void {
    $thread = runningOn('runner-1', ['sandbox_state' => $state, 'place_taken_at' => now()]);

    app(SandboxCapacity::class)->leavePlace($thread);

    expect($thread->refresh()->sandbox_host)->toBe('runner-1')->and($thread->place_taken_at)->toBeNull();
})->with(['running' => ThreadSandboxState::Running, 'stopped' => ThreadSandboxState::Stopped, 'undeleted copy' => ThreadSandboxState::None]);

test('a thread that has to wait has no server', function (): void {
    config(['yak.threads.awake_cap' => 1]);
    runningOn(null);
    $thread = newThread(['sandbox_host' => 'runner-9']);

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeFalse()
        ->and($thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox)
        ->and($thread->sandbox_host)->toBeNull();
});

test('the line gives a waiting thread the runner that has room, and its start uses that runner', function (): void {
    threadRunner('runner-1');
    $thread = newThread(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);

    app(WaitingPlace::class)->handOut();
    expect($thread->refresh()->sandbox_host)->toBe('runner-1')->and($thread->blocked_reason)->toBeNull();

    runnerReading('runner-1', load: 9.0);

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and($thread->refresh()->sandbox_host)->toBe('runner-1')
        ->and($thread->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($thread->place_taken_at)->toBeNull();
});

test('a destroyed sandbox leaves its server, its channel and its placeholder behind', function (?string $server, string $suffix): void {
    $thread = runningOn($server, ['sandbox_ip' => '10.101.0.5', 'sandbox_state' => ThreadSandboxState::Stopped]);
    $child = Thread::factory()->child($thread)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $thread->sandbox_container, 'sandbox_host' => $server, 'sandbox_state' => ThreadSandboxState::Stopped]);
    $streams = app(BrokerStreams::class);
    $streams->register("threads:{$thread->id}{$suffix}");
    $streams->register("threads:{$child->id}{$suffix}");
    $placeholder = app(AuthProxyPlaceholders::class)->issue($thread, ClaudeAccount::factory()->create(), '10.101.0.5');
    expect(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.101.0.5'))->not->toBeNull();

    app(ThreadSandbox::class)->destroy($thread);

    expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and([$thread->sandbox_host, $thread->sandbox_ip, $child->refresh()->sandbox_host])->toBe([null, null, null])
        ->and($streams->channels('threads:'))->toBe([]);

    // The next sandbox has the same container name, also on another server.
    $thread->update(['sandbox_state' => ThreadSandboxState::Running]);
    expect(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.101.0.5'))->toBeNull();
})->with(['a runner' => ['runner-1', '@runner-1'], 'the main server' => [null, '']]);

test('a sandbox that is gone is recorded as gone when a channel cannot be cleared', function (): void {
    $thread = runningOn('runner-1', ['sandbox_state' => ThreadSandboxState::Stopped]);
    $child = Thread::factory()->child($thread)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $thread->sandbox_container, 'sandbox_host' => 'runner-1', 'sandbox_state' => ThreadSandboxState::Stopped]);
    $streams = Mockery::mock(FakeBrokerStreams::class)->makePartial();
    $cleared = [];
    $streams->shouldReceive('unregister')->times(3)->andReturnUsing(function (string $channel) use (&$cleared): void {
        $cleared[] = $channel;

        if (count($cleared) === 1) {
            throw new RuntimeException('Redis went away.');
        }
    });
    app()->instance(BrokerStreams::class, $streams);
    Exceptions::fake();

    app(ThreadSandbox::class)->destroy($thread);

    Exceptions::assertReported(fn (RuntimeException $failure): bool => $failure->getMessage() === 'Redis went away.');
    expect($cleared)->toEqualCanonicalizing(["threads:{$thread->id}@runner-1", "threads:{$child->id}@runner-1", "threads:{$child->id}"])
        ->and($thread->refresh()->only('sandbox_state', 'sandbox_host'))->toBe(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_host' => null])
        ->and($child->refresh()->only('sandbox_state', 'sandbox_host'))->toBe(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_host' => null]);
});

test('a sandbox that is kept keeps its server and its channel', function (): void {
    $thread = runningOn('runner-1');
    app(BrokerStreams::class)->register("threads:{$thread->id}@runner-1");
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);

    app(ThreadSandbox::class)->destroy($thread);

    expect($thread->refresh()->sandbox_host)->toBe('runner-1')
        ->and(app(BrokerStreams::class)->channels('threads:'))->toBe(["threads:{$thread->id}@runner-1"]);
});

test('a released research sub-thread leaves the server after its runner got the kill', function (): void {
    $parent = runningOn('runner-1');
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $parent->sandbox_container, 'sandbox_host' => 'runner-1', 'sandbox_state' => ThreadSandboxState::Running]);
    $streams = app(BrokerStreams::class);
    $streams->register("threads:{$child->id}@runner-1");

    app(ThreadSandbox::class)->destroy($child);

    expect(array_column($streams->commands("threads:{$child->id}@runner-1"), 'type'))->toBe(['kill'])
        ->and($streams->channels('threads:'))->toBe([])
        ->and($child->refresh()->sandbox_host)->toBeNull()
        ->and($parent->refresh()->sandbox_host)->toBe('runner-1');
});

test('closing a thread closes the channel of the server that it left', function (): void {
    $thread = runningOn('runner-1');
    $streams = app(BrokerStreams::class);
    $streams->register("threads:{$thread->id}@runner-1");
    // Something opens the channel again while the sandbox goes.
    $this->partialMock(ThreadSandbox::class)->shouldReceive('destroy')->andReturnUsing(fn (Thread $closing) => $closing->forceFill(['sandbox_host' => null, 'sandbox_state' => ThreadSandboxState::Destroyed])->save());

    app(ThreadCloser::class)->close($thread, 'manual');

    expect($streams->channels('threads:'))->toBe([]);
});

/** Runs the step while another process copies the container of the thread that starts. */
function whileItStarts(Closure $step): void
{
    $manager = Mockery::mock(app(SandboxManager::class))->makePartial();
    $manager->shouldReceive('create')->once()->andReturnUsing(function (Thread $thread) use ($step): void {
        $step($thread->fresh());
    });
    $manager->shouldReceive('start');
    app()->instance(SandboxManager::class, $manager);
}

test('a person who stops the turn while the sandbox starts does not take its server away', function (): void {
    threadRunner('runner-1');
    $thread = newThread();
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Pending]);
    $during = null;
    whileItStarts(function (Thread $starting) use (&$during): void {
        app(ThreadTurns::class)->stop($starting);
        $during = $starting->fresh();
    });

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and($during->sandbox_host)->toBe('runner-1')
        ->and($during->place_taken_at)->not->toBeNull()
        ->and($thread->fresh()->sandbox_host)->toBe('runner-1')
        ->and($thread->fresh()->place_taken_at)->toBeNull();
});

test('a stop while a sub-thread copies its parent does not take its server away either', function (): void {
    threadRunner('runner-1');
    $thread = newThread();
    takesPlace($thread);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Pending]);
    Cache::lock("child-start:{$thread->id}", 900)->get();

    app(ThreadTurns::class)->stop($thread);

    expect($thread->refresh()->sandbox_host)->toBe('runner-1')->and($thread->place_taken_at)->not->toBeNull();
});

test('a stop before the start gives the place and the server back', function (): void {
    threadRunner('runner-1');
    $thread = newThread();
    takesPlace($thread);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Pending]);

    app(ThreadTurns::class)->stop($thread);

    expect($thread->refresh()->sandbox_host)->toBeNull()->and($thread->place_taken_at)->toBeNull();
});

test('the line does not move a thread whose sandbox starts, although its runner drains or hangs', function (Closure $lose): void {
    $runner = threadRunner('runner-1');
    $thread = newThread(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    $during = null;
    whileItStarts(function (Thread $starting) use ($lose, $runner, &$during): void {
        $lose($runner);
        app(WaitingPlace::class)->handOut();
        $during = $starting->fresh();
    });

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and($during->sandbox_host)->toBe('runner-1')
        ->and($thread->fresh()->sandbox_host)->toBe('runner-1');
})->with([
    'drains' => [fn (SandboxServer $runner) => $runner->update(['state' => 'draining'])],
    'hangs' => [fn () => app(SandboxServers::class)->pause('runner-1')],
]);

test('the line moves a place whose start did not begin when its runner drains', function (): void {
    $runner = threadRunner('runner-1');
    $thread = newThread(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    takesPlace($thread);
    $runner->update(['state' => 'draining']);

    app(WaitingPlace::class)->handOut();

    expect($thread->refresh()->sandbox_host)->toBe('local');
});

test('a thread that got its sandbox after it was read keeps the server of that sandbox', function (): void {
    threadRunner('runner-1');
    $stale = newThread();
    Thread::query()->whereKey($stale->id)->update(['sandbox_host' => 'runner-9', 'sandbox_container' => 'yak-thread-1', 'sandbox_state' => ThreadSandboxState::Stopped]);

    expect(takesPlace($stale))->toBeTrue()->and($stale->fresh()->sandbox_host)->toBe('runner-9');
});

test('the line gives nothing to a thread that stopped waiting after the line was read', function (array $change): void {
    threadRunner('runner-1');
    $stale = newThread(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    Thread::query()->whereKey($stale->id)->update($change);
    $line = Mockery::mock(WaitingPlace::class, [app(SandboxCapacity::class), app(ThreadActions::class)])->makePartial();
    $line->shouldReceive('line')->andReturn(collect([$stale]), collect());

    $line->handOut();

    expect($stale->fresh()->place_taken_at)->toBeNull()->and($stale->fresh()->sandbox_host)->toBeNull();
})->with([
    'its block went' => [['blocked_reason' => null]],
    'it was closed' => [['status' => 'closed']],
]);

test('at the cap a sandbox stops where that frees a place, not where memory is short', function (): void {
    config(['yak.threads.awake_cap' => 1]);
    threadRunner('runner-1');
    runnerReading('runner-1', availableGb: 4);
    $onShort = idleOn('runner-1', 9);
    $onFull = idleOn(null, 2);
    $capacity = app(SandboxCapacity::class);
    $thread = newThread();

    expect(takesPlace($thread))->toBe(EvictionReason::GlobalCap)
        ->and($capacity->evictionCandidate($thread, EvictionReason::GlobalCap)?->id)->toBe($onFull->id);

    // Nothing to stop there, so the server that is short of memory is next.
    $onFull->update(['sandbox_state' => ThreadSandboxState::Running]);
    expect($capacity->evictionCandidate($thread, EvictionReason::GlobalCap)?->id)->toBe($onShort->id);
});

test('a terminal does not move a sub-thread while its starter copies the parent', function (): void {
    $runner = threadRunner('runner-1');
    $child = Thread::factory()->child(runningOn('runner-1'))->create(['repo' => 'app'])->refresh();
    takesPlace($child);
    Cache::lock("child-start:{$child->id}", 900)->get();
    $runner->update(['state' => 'draining']);
    $sandbox = app(ThreadSandbox::class);

    expect($sandbox->ensureAwake($child))->toEqual(SandboxWake::wakingElsewhere())
        ->and($sandbox->restore($child))->toBeFalse()
        ->and($sandbox->restoreIfNeeded($child))->toBeNull()
        ->and($child->refresh()->sandbox_host)->toBe('runner-1')
        ->and($child->place_taken_at)->not->toBeNull()
        ->and($child->blocked_reason)->toBeNull();

    // Once it has its copy, a terminal opens although its first turn is still being prepared.
    $child->update(['sandbox_container' => "yak-thread-{$child->id}", 'sandbox_state' => ThreadSandboxState::Running]);
    expect($sandbox->ensureAwake($child)->ready)->toBeTrue()->and($sandbox->restoreIfNeeded($child)?->ready)->toBeTrue();
});

test('a destroyed sandbox never names a server, not even for a moment', function (): void {
    $thread = runningOn('runner-1', ['sandbox_state' => ThreadSandboxState::Stopped]);
    Thread::factory()->child($thread)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $thread->sandbox_container, 'sandbox_host' => 'runner-1', 'sandbox_state' => ThreadSandboxState::Stopped]);
    $between = $updates = 0;
    DB::listen(function (QueryExecuted $query) use (&$between, &$updates): void {
        if (preg_match('/^update [`"]threads[`"]/', $query->sql) === 1) {
            $updates++;
            $between += DB::table('threads')->where('sandbox_state', 'destroyed')->whereNotNull('sandbox_host')->count();
        }
    });

    app(ThreadSandbox::class)->destroy($thread);

    expect($thread->refresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)->and($updates)->toBeGreaterThan(0)->and($between)->toBe(0);
});

test('on a runner one sandbox stops for memory, and the next one only after a newer reading', function (bool $isRedis): void {
    $isRedis && cacheNumbersAsRedisDoes();
    threadRunner('runner-1', availableGb: 4);
    $stopped = runningOn('runner-1', ['sandbox_state' => ThreadSandboxState::Stopped]);
    $idle = [idleOn('runner-1', 9), idleOn('runner-1', 8), idleOn('runner-1', 7)];
    $states = fn (): array => array_map(fn (Thread $thread): string => $thread->fresh()->sandbox_state->value, $idle);
    $sandbox = app(ThreadSandbox::class);

    expect($sandbox->takePlace($stopped))->toBeFalse()
        ->and($states())->toBe(['stopped', 'paused', 'paused'])
        // Neither another start nor the sweep stops one more on the same reading.
        ->and($sandbox->takePlace(runningOn('runner-1', ['sandbox_state' => ThreadSandboxState::Stopped])))->toBeFalse()
        ->and(app(SandboxCapacity::class)->canWake($stopped))->toBeFalse()
        ->and(app(SandboxCapacity::class)->evictionCandidate(new Thread, EvictionReason::MemoryFloor, 'runner-1'))->toBeNull()
        ->and($states())->toBe(['stopped', 'paused', 'paused']);

    $this->travel(5)->seconds();
    runnerReading('runner-1', availableGb: 6);
    expect($sandbox->takePlace($stopped))->toBeFalse()->and($states())->toBe(['stopped', 'stopped', 'paused']);

    $this->travel(5)->seconds();
    runnerReading('runner-1', availableGb: 12);
    expect($sandbox->takePlace($stopped))->toBeTrue()->and($states())->toBe(['stopped', 'stopped', 'paused']);
})->with(['another cache' => false, 'a Redis cache' => true]);

test('the line is asked again soon after a stop for memory on a runner, and after no other stop', function (?string $server, int $availableGb, int $asked): void {
    threadRunner('runner-1', availableGb: $availableGb);
    app(SandboxManager::class)->memoryBytes = $availableGb * PLACEMENT_GB;

    app(ThreadSandbox::class)->stop(runningOn($server));

    Queue::assertPushed(HandOutSandboxPlacesJob::class, $asked);
    Queue::pushed(HandOutSandboxPlacesJob::class)->each(fn (HandOutSandboxPlacesJob $job) => expect($job->delay)->toBe(10));
})->with([
    'a runner that is short of memory' => ['runner-1', 4, 1],
    'a runner with enough memory' => ['runner-1', 48, 0],
    'the main server' => [null, 4, 0],
]);

test('a warm sandbox that went for memory on a runner also waits for a newer reading', function (): void {
    threadRunner('runner-1', availableGb: 4);
    $idle = idleOn('runner-1', 9);
    SandboxWarmup::factory()->count(2)->create(['repository_id' => $this->repository->id, 'sandbox_host' => 'runner-1']);

    expect(app(ThreadSandbox::class)->takePlace(runningOn('runner-1', ['sandbox_state' => ThreadSandboxState::Stopped])))->toBeFalse()
        ->and(SandboxWarmup::query()->count())->toBe(1)
        ->and(Queue::pushed(HandOutSandboxPlacesJob::class))->toHaveCount(1)
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

test('a runner that waits for its reading costs no sandbox of the main server either', function (): void {
    threadRunner('runner-1', availableGb: 4);
    app(SandboxManager::class)->memoryBytes = 4 * PLACEMENT_GB;
    $onRunner = idleOn('runner-1', 9);
    $onLocal = idleOn(null, 8);

    expect(app(ThreadSandbox::class)->takePlace(newThread()))->toBeFalse()
        ->and($onRunner->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($onLocal->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

test('a sandbox that stops for the cap frees its place at once, whatever the reading says', function (): void {
    config(['yak.threads.awake_cap' => 1]);
    threadRunner('runner-1');
    $idle = idleOn('runner-1', 9);

    expect(app(ThreadSandbox::class)->takePlace(runningOn('runner-1', ['sandbox_state' => ThreadSandboxState::Stopped])))->toBeTrue()
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('at the cap a warm sandbox goes first where memory is short too', function (): void {
    config(['yak.threads.awake_cap' => 1]);
    threadRunner('runner-1', availableGb: 4);
    $idle = idleOn('runner-1', 9);
    SandboxWarmup::factory()->count(2)->create(['repository_id' => $this->repository->id, 'sandbox_host' => 'runner-1']);
    $onLocal = SandboxWarmup::factory()->create(['repository_id' => $this->repository->id]);
    $stopped = runningOn('runner-1', ['sandbox_state' => ThreadSandboxState::Stopped]);

    // One warm sandbox for the memory and one of a thread for the place; the rest waits for the next reading.
    expect(takesPlace($stopped))->toBe(EvictionReason::GlobalCap)
        ->and(app(ThreadSandbox::class)->takePlace($stopped))->toBeFalse()
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and(SandboxWarmup::query()->count())->toBe(2)
        ->and($onLocal->fresh())->not->toBeNull();
});

test('with one server the place comes first at the cap, as before', function (): void {
    config(['yak.threads.awake_cap' => 1]);
    app(SandboxManager::class)->memoryBytes = 4 * PLACEMENT_GB;
    $this->mock(WarmSandboxes::class)->shouldReceive('evictOne')->andReturnUsing(function (): bool {
        expect(Thread::query()->where('sandbox_state', ThreadSandboxState::Paused)->exists())->toBeFalse();

        return false;
    });
    $idle = idleOn(null, 9);

    expect(app(ThreadSandbox::class)->takePlace(newThread()))->toBeFalse()
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('at the cap a warm sandbox stays where memory is fine', function (): void {
    config(['yak.threads.awake_cap' => 1]);
    threadRunner('runner-1');
    $idle = idleOn('runner-1', 9);
    $warm = SandboxWarmup::factory()->create(['repository_id' => $this->repository->id, 'sandbox_host' => 'runner-1']);

    expect(app(ThreadSandbox::class)->takePlace(runningOn('runner-1', ['sandbox_state' => ThreadSandboxState::Stopped])))->toBeTrue()
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($warm->fresh())->not->toBeNull();
});

test('a full main server does not let one reading of a runner stop two sandboxes', function (): void {
    threadRunner('runner-1', ['awake_cap' => 4], availableGb: 4);
    config(['yak.threads.awake_cap' => 1]);
    SandboxServer::query()->where('name', 'local')->update(['awake_cap' => 1]);
    runningOn(null);
    $idle = [idleOn('runner-1', 9), idleOn('runner-1', 8)];
    $thread = newThread();

    expect(takesPlace($thread))->toBe(EvictionReason::GlobalCap)
        ->and(app(ThreadSandbox::class)->takePlace($thread))->toBeFalse()
        ->and($idle[0]->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($idle[1]->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

/** @return array{0: string, 1: PlacementReason, 2: array<string, string>} the server, the rule, and the result of each server */
function routeOf(Thread $thread): array
{
    $placement = ThreadPlacement::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();

    return [$placement->server, $placement->reason, array_column($placement->compared, 'result', 'server')];
}

test('a new sandbox saves why its server was chosen, with the numbers from before it took the place', function (): void {
    threadRunner('runner-1');
    threadRunner('runner-2', load: 4.0);
    runningOn('runner-1');
    $thread = newThread();

    expect(takesPlace($thread))->toBeTrue()
        ->and(routeOf($thread))->toBe(['runner-1', PlacementReason::LeastFull, ['local' => 'Fuller', 'runner-1' => 'Chosen', 'runner-2' => 'Fuller']])
        ->and(ThreadPlacement::query()->sole()->compared[1])->toBe(['server' => 'runner-1', 'awake' => 1, 'cap' => 4, 'cpu' => 10, 'memory' => 25, 'full' => 25, 'result' => 'Chosen']);
});

test('a route names what closes each server that could not take the thread', function (Closure $close, string $reason): void {
    $runner = threadRunner('runner-1');
    $thread = newThread();
    $close($runner, $thread);
    takesPlace($thread);

    expect(routeOf($thread))->toBe(['local', PlacementReason::OnlyOption, ['local' => 'Chosen', 'runner-1' => $reason]]);
})->with([
    'threads are off' => [fn (SandboxServer $runner) => $runner->update(['accepts_threads' => false]), 'Takes no threads'],
    'it drains' => [fn (SandboxServer $runner) => $runner->update(['state' => 'draining']), 'Draining'],
    'it is silent' => [fn () => app('test.reachable-servers')->offsetUnset('broker:host@runner-1'), 'No answer'],
    'its disk is full' => [fn () => runnerReading('runner-1', poolUsed: 90), 'Disk too full'],
    'no template' => [fn () => SandboxTemplateCopy::query()->delete(), 'No template of this repository'],
    'a start failed' => [fn (SandboxServer $runner, Thread $thread) => app(SandboxPlacement::class)->avoid($thread, 'runner-1'), 'A start failed there before'],
]);

test('a route says when a less full server had no room', function (): void {
    threadRunner('runner-1', availableGb: 7);
    config()->set('yak.threads.memory_floor_gb', 8);
    reachableServer('runner-1', ['memory_total' => 8 * PLACEMENT_GB, 'memory_available' => 7 * PLACEMENT_GB, 'load1' => 1.0, 'cpu_threads' => 10, 'pool_used' => 10]);
    $thread = newThread();
    takesPlace($thread);

    expect(routeOf($thread))->toBe(['local', PlacementReason::NextBest, ['local' => 'Chosen', 'runner-1' => 'Too little memory']]);
});

test('the reason comes from the numbers of the choice, also when the load of the main server changes meanwhile', function (): void {
    threadRunner('runner-1', load: 5.2);
    $manager = app(SandboxManager::class);
    $changing = Mockery::mock($manager)->makePartial();
    $changing->shouldReceive('cpuUsedRatio')->andReturn(0.50, 0.53);
    $this->instance(SandboxManager::class, $changing);
    $thread = newThread();
    takesPlace($thread);

    expect(routeOf($thread))->toBe(['local', PlacementReason::LeastFull, ['local' => 'Chosen', 'runner-1' => 'Fuller']]);
});

test('a route says when an equally full server that goes first had no room', function (): void {
    config()->set(['yak.threads.awake_cap' => 1, 'yak.threads.person_awake_cap' => 10]);
    app(SandboxManager::class)->cpuRatio = 1.0;
    threadRunner('runner-1');
    runningOn('runner-1');
    $thread = newThread();
    takesPlace($thread);

    expect(routeOf($thread))->toBe(['local', PlacementReason::NextBest, ['local' => 'Chosen', 'runner-1' => 'No free place']]);
});

test('a route shows no memory below zero when the disk cache counts as free', function (): void {
    app(SandboxManager::class)->memoryBytes = 80 * PLACEMENT_GB;
    threadRunner('runner-1');
    takesPlace(newThread());

    expect(ThreadPlacement::query()->sole()->compared[0]['memory'])->toBe(0);
});

test('a route names the warm sandbox and the parent', function (): void {
    threadRunner('runner-1', load: 3.0);
    threadRunner('runner-2');
    $warm = newThread();
    SandboxWarmup::factory()->create(['thread_id' => $warm->id, 'sandbox_host' => 'runner-1', 'repository_id' => $this->repository->id]);
    takesPlace($warm);
    $parent = runningOn('runner-1');
    $child = newThread(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement]);
    takesPlace($child);

    expect(routeOf($warm))->toBe(['runner-1', PlacementReason::WarmSandbox, ['local' => 'Fuller', 'runner-1' => 'Chosen', 'runner-2' => 'Less full, not warm']])
        ->and(routeOf($child))->toBe(['runner-1', PlacementReason::Parent, []]);
});

test('no route is saved without a choice', function (): void {
    threadRunner('runner-1');
    takesPlace(runningOn('runner-1', ['sandbox_state' => ThreadSandboxState::Stopped]));
    $asksTwice = newThread();
    takesPlace($asksTwice);
    takesPlace($asksTwice);

    expect(ThreadPlacement::query()->pluck('thread_id')->all())->toBe([$asksTwice->id]);
});

test('a start that made no sandbox leaves no route, also after the next server took the thread', function (ThreadSandboxState $state): void {
    threadRunner('runner-1');
    threadRunner('runner-2', load: 2.0);
    $thread = newThread(['sandbox_state' => $state]);
    takesPlace($thread);
    takesPlace($thread);
    app(SandboxPlacement::class)->avoid($thread, 'runner-1');
    app(SandboxCapacity::class)->leavePlace($thread);

    expect(ThreadPlacement::query()->exists())->toBeFalse();

    takesPlace($thread);
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-1'])->save();
    app(SandboxCapacity::class)->leavePlace($thread);

    expect(ThreadPlacement::query()->pluck('server')->all())->toBe(['runner-2'])
        ->and(routeOf($thread)[2]['runner-1'])->toBe('A start failed there before');
})->with(['a first sandbox' => ThreadSandboxState::None, 'a new sandbox for an old thread' => ThreadSandboxState::Destroyed]);

test('a first start whose worker died leaves no second route', function (): void {
    threadRunner('runner-1');
    $thread = newThread();
    takesPlace($thread);
    $this->travel(11)->minutes();
    runnerReading('runner-1');
    takesPlace($thread);

    expect(ThreadPlacement::query()->where('thread_id', $thread->id)->count())->toBe(1);
});

test('a route that cannot be saved does not stop the start', function (): void {
    Exceptions::fake();
    threadRunner('runner-1');
    ThreadPlacement::creating(fn () => throw new RuntimeException('The disk is full.'));
    $thread = newThread();

    expect(takesPlace($thread))->toBeTrue()->and($thread->refresh()->sandbox_host)->toBe('runner-1');
    Exceptions::assertReported(RuntimeException::class);
});

test('admins see the routes of all servers, with waiting threads first', function (): void {
    config()->set(['yak.threads.awake_cap' => 1, 'yak.threads.person_awake_cap' => 10]);
    threadRunner('runner-1');
    runningOn('runner-1');
    runningOn(null);
    newThread(['title' => 'Waits', 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    idleOn('runner-1', 0, ['title' => 'Goes back', 'sandbox_state' => ThreadSandboxState::Stopped, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    ThreadPlacement::factory()->for(newThread(['title' => 'Private one', 'visibility' => 'private']))->create();
    ThreadPlacement::factory()->for(newThread(['title' => 'Older one']))->create(['server' => 'runner-gone', 'created_at' => now()->subDays(2)]);
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get(route('servers.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('routing.share', [['label' => 'Main server', 'count' => 0], ['label' => 'runner-1', 'count' => 1]])
        ->where('routing.moreWaiting', 0)
        ->has('routing.threads', 3)
        ->where('routing.threads.0.title', 'Waits')
        ->where('routing.threads.0.server', null)
        ->where('routing.threads.0.why', 'Every server that may take it is full. It takes the next free place.')
        ->where('routing.threads.0.compared.1.result', 'No free place')
        ->where('routing.threads.1.title', 'Older one')
        ->where('routing.threads.2.title', 'Private one')
        ->where('routing.threads.2.url', null));

    $this->actingAs($admin)->get(route('servers.show', 'runner-1'))->assertInertia(fn (Assert $page) => $page->where('routing', null));
    $this->actingAs(User::factory()->create())->get(route('servers.index'))->assertInertia(fn (Assert $page) => $page->where('routing', null));
});

test('a waiting thread says whether its servers or the share of its owner hold it back', function (): void {
    config()->set('yak.threads.person_awake_cap', 1);
    threadRunner('runner-1');
    $owner = User::factory()->create();
    runningOn(null, ['owner_user_id' => $owner->id]);
    newThread(['owner_user_id' => $owner->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinute()]);
    waitsFirst(['owner_user_id' => User::factory()->create()->id, 'repo' => 'app']);

    $this->actingAs(User::factory()->admin()->create())->get(route('servers.index'))->assertInertia(fn (Assert $page) => $page
        ->where('routing.threads.0.why', 'There is a place for it now. It starts soon.')
        ->where('routing.threads.0.compared.1.result', 'Has room')
        ->where('routing.threads.1.why', 'Its owner has as many awake sandboxes as one person may have while somebody else waits.')
        ->where('routing.threads.1.compared.1.result', 'Has room'));
});

test('a share that holds a thread back is named also while every server is full', function (): void {
    config()->set(['yak.threads.awake_cap' => 1, 'yak.threads.person_awake_cap' => 2, 'yak.threads.awake_cap_automation' => 1]);
    threadRunner('runner-1');
    threadRunner('runner-2');
    $owner = User::factory()->create();
    runningOn(null, ['owner_user_id' => $owner->id]);
    runningOn('runner-1', ['owner_user_id' => $owner->id]);
    runningOn('runner-2', ['source' => ThreadSource::Automation]);
    $waits = ['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()];
    newThread(['title' => 'Of the owner', 'owner_user_id' => $owner->id, ...$waits]);
    newThread(['title' => 'Of an automation', 'source' => ThreadSource::Automation, ...$waits]);
    newThread(['title' => 'Of somebody else', 'owner_user_id' => User::factory()->create()->id, ...$waits]);

    $response = $this->actingAs(User::factory()->admin()->create())->get(route('servers.index'));

    expect(array_column($response->inertiaProps('routing.threads'), 'why', 'title'))->toEqual([
        'Of the owner' => 'Its owner has as many awake sandboxes as one person may have while somebody else waits.',
        'Of an automation' => 'Automations have as many awake sandboxes as they may have.',
        'Of somebody else' => 'Every server that may take it is full. It takes the next free place.',
    ]);
});

test('more waiting threads and routes add few queries to the page', function (): void {
    config()->set(['yak.threads.awake_cap' => 1, 'yak.threads.person_awake_cap' => 10]);

    foreach (['runner-1', 'runner-2', 'runner-3'] as $runner) {
        threadRunner($runner);
        runningOn($runner);
    }

    runningOn(null);
    askGitHubWhoOpensRepositories();
    $admin = User::factory()->admin()->withGitHub(101, 'jane')->create();
    letOpen($this->repository, RepositoryPermission::Write, $admin);
    $add = function () use ($admin): void {
        newThread(['owner_user_id' => $admin->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
        ThreadPlacement::factory()->for(newThread(['owner_user_id' => $admin->id]))->create();
    };
    $queries = function () use ($admin): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($admin)->get(route('servers.index'))->assertOk();

        return count(DB::getQueryLog());
    };
    $add();
    $queries();
    $one = $queries();
    $add();
    $add();
    $add();
    $add();

    expect($queries() - $one)->toBeLessThan(4);
});

test('the list shows five waiting threads and counts the rest', function (): void {
    threadRunner('runner-1');
    Thread::factory()->count(7)->create(['repo' => 'app', 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);

    $this->actingAs(User::factory()->admin()->create())->get(route('servers.index'))->assertInertia(fn (Assert $page) => $page
        ->has('routing.threads', 5)->where('routing.moreWaiting', 2));
});

test('a route in a repository that the admin cannot open has no title, repository or link', function (): void {
    askGitHubWhoOpensRepositories();
    threadRunner('runner-1');
    ThreadPlacement::factory()->for(newThread(['title' => 'Secret plan']))->create();

    $this->actingAs(User::factory()->admin()->create())->get(route('servers.index'))->assertDontSee('Secret plan')->assertInertia(fn (Assert $page) => $page
        ->where('routing.threads.0.title', null)->where('routing.threads.0.repo', null)->where('routing.threads.0.url', null)
        ->where('routing.threads.0.server', 'runner-1'));
});

test('a private thread that read a sensitive connection shows its title only to people who can open it', function (): void {
    threadRunner('runner-1');
    $owner = User::factory()->admin()->create();
    $thread = readsSensitiveConnection(Thread::factory()->private()->create(['repo' => 'app', 'owner_user_id' => $owner->id, 'title' => 'Refund Jane Cooper']));
    ThreadPlacement::factory()->for($thread)->create();

    $this->actingAs(User::factory()->admin()->create())->get(route('servers.index'))->assertInertia(fn (Assert $page) => $page
        ->where('routing.threads.0.title', 'Private thread')->where('routing.threads.0.url', null));
    $this->actingAs($owner)->get(route('servers.index'))->assertInertia(fn (Assert $page) => $page
        ->where('routing.threads.0.title', 'Refund Jane Cooper'));
});

test('routes are kept for 14 days', function (): void {
    ThreadPlacement::factory()->create(['created_at' => now()->subDays(15)]);
    $kept = ThreadPlacement::factory()->create(['created_at' => now()->subDays(13)]);
    $daily = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains((string) $event->command, 'model:prune'));
    $this->artisan('model:prune', ['--model' => [ThreadPlacement::class]])->assertSuccessful();

    expect(ThreadPlacement::query()->pluck('id')->all())->toBe([$kept->id])
        ->and($daily->command)->toContain('ThreadPlacement');
});
