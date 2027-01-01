<?php

use App\Enums\RestoreStepStatus;
use App\Enums\SandboxServerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\Sandboxes\DeleteUnnamedSandboxJob;
use App\Jobs\StartChildThreadJob;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\ThreadRestoreStep;
use App\Models\User;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\ResearchChildRunner;
use App\Services\Stacks\SubThreadState;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadChannel;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\WipPreserver;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSessionFileSync;
use Tests\Support\LocalGitSandboxManager;

const CHILD_GB = 1024 ** 3;

/** Notes each sandbox that is made or deleted, with its server and the server of the place that the thread holds then. */
class ServerNotingSandboxManager extends FakeSandboxManager
{
    /** @var list<string> */
    public array $made = [];

    /** @var list<string> */
    public array $deleted = [];

    /** @var array<string, Throwable> by server */
    public array $createFailures = [];

    public ?Throwable $deleteFailure = null;

    public ?Closure $beforeCopy = null;

    public ?string $failingCommand = null;

    public function create(Thread $thread): void
    {
        $this->note('template', $thread);

        if (isset($this->createFailures[$thread->sandboxServer()])) {
            throw $this->createFailures[$thread->sandboxServer()];
        }

        parent::create($thread);
    }

    public function copyFrom(Thread $source, Thread $target): void
    {
        $this->note('copy', $target);

        if ($this->beforeCopy !== null) {
            ($this->beforeCopy)();
        }

        parent::copyFrom($source, $target);
    }

    public function exec(Thread $thread, array $command, #[SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
    {
        return $this->failingCommand !== null && str_contains(implode(' ', $command), $this->failingCommand)
            ? Process::result(exitCode: 1)
            : parent::exec($thread, $command, $stdin, $env, $timeout);
    }

    public function destroy(Thread $thread): void
    {
        if ($this->deleteFailure !== null) {
            throw $this->deleteFailure;
        }

        $this->deleted[] = $thread->sandboxServer();

        if ($this->state($thread) !== ThreadSandboxState::None) {
            parent::destroy($thread);
        }
    }

    private function note(string $kind, Thread $thread): void
    {
        $this->made[] = "{$kind} on {$thread->fresh()->sandboxServer()}, place on " . (app(SandboxCapacity::class)->placeServer($thread) ?? 'none');
    }
}

beforeEach(function (): void {
    Process::fake();
    Queue::fake();
    Sleep::fake();
    $this->freezeSecond();
    config()->set([
        'yak.threads.child_awake_limit' => 0,
        'yak.threads.awake_cap' => 4,
        'yak.threads.person_awake_cap' => 4,
        'yak.threads.memory_floor_gb' => 8,
        'yak.threads.pool_watermark_percent' => 80,
    ]);
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->sandboxes = new ServerNotingSandboxManager;
    // The main server is the fullest one that still has room.
    $this->sandboxes->cpuRatio = 0.5;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->repository = Repository::factory()->create(['slug' => 'app', 'sandbox_snapshot' => 'yak-tpl-app/ready-v1']);
});

/** The sandbox that a terminal built for a sub-thread before its first start. */
function builtByTerminal(Thread $child, ?string $server): void
{
    $child->forceFill(['sandbox_container' => "yak-thread-{$child->id}", 'sandbox_host' => $server, 'sandbox_state' => ThreadSandboxState::Running])->save();
    ThreadRestoreStep::factory()->create(['thread_id' => $child->id, 'status' => RestoreStepStatus::Succeeded, 'finished_at' => now()]);
}

/** The step of each card of the sub-thread in the conversation of its parent. */
function stepsOnCards(Thread $child): array
{
    return ThreadEvent::query()->where('thread_id', $child->parent_thread_id)->where('type', 'child')->orderBy('id')->get()->map(fn (ThreadEvent $event): ?string => $event->payload['step'])->all();
}

/** A runner that answers, takes threads and has a ready copy of the repository. */
function childRunner(string $name, float $load = 1.0, array $attributes = []): SandboxServer
{
    childRunnerAnswers($name, $load);
    childTemplateOn($name, test()->repository);

    return SandboxServer::factory()->create(['name' => $name, 'accepts_threads' => true, ...$attributes]);
}

function childRunnerAnswers(string $name, float $load = 1.0): void
{
    reachableServer($name, ['memory_total' => 64 * CHILD_GB, 'memory_available' => 48 * CHILD_GB, 'load1' => $load, 'cpu_threads' => 10, 'pool_used' => 10]);
}

function childTemplateOn(string $server, Repository $repository): void
{
    [$template] = explode('/', $repository->sandbox_snapshot);
    SandboxTemplateCopy::factory()->ready()->create([
        'server' => $server,
        'repository_id' => $repository->id,
        'source' => $repository->sandbox_snapshot,
        'version' => '1',
        'container' => TemplateCopies::containerName($template, '1', $repository->id),
    ]);
}

function parentOn(?string $server, array $attributes = []): Thread
{
    $parent = Thread::factory()->create(['repo' => 'app', 'branch' => 'yak/parent', 'sandbox_container' => 'yak-thread-parent', 'sandbox_host' => $server, 'sandbox_state' => ThreadSandboxState::Running, 'claude_account_id' => ClaudeAccount::factory()->create()->id, ...$attributes]);
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => 'app']);

    return $parent;
}

function childOf(Thread $parent, bool $opensPullRequest = false, ThreadKind $kind = ThreadKind::Implement): Thread
{
    return app(ChildSpawner::class)->spawn($parent, 'part', 'Build the part.', $kind, null, opensPullRequest: $opensPullRequest)->refresh();
}

function startChild(Thread $child): Thread
{
    app(ChildSpawner::class)->start($child->refresh());

    return $child->refresh();
}

/** The sweep of each minute asks for every waiting sub-thread, and the workers run what it queued. */
function sweepChildren(): void
{
    Queue::fake();
    app(ChildAwakeLimit::class)->startAllQueued();
    Queue::pushed(StartChildThreadJob::class)->each(fn (StartChildThreadJob $job) => $job->handle(app(ChildSpawner::class)));
}

function hasStarted(Thread $child): bool
{
    return $child->fresh()->queued_for_slot_at === null && TaskRun::query()->where('thread_id', $child->id)->exists();
}

function expectWaitingWithoutPlace(Thread $child): void
{
    $child->refresh();

    expect(hasStarted($child))->toBeFalse()
        ->and($child->queued_for_slot_at)->not->toBeNull()
        ->and($child->blocked_reason)->toBeNull()
        ->and($child->only('sandbox_host', 'sandbox_container', 'place_taken_at'))->toBe(['sandbox_host' => null, 'sandbox_container' => null, 'place_taken_at' => null]);
}

dataset('servers that take nothing new', [
    'draining' => [
        fn () => SandboxServer::query()->where('name', 'runner-1')->update(['state' => SandboxServerState::Draining]),
        fn () => SandboxServer::query()->where('name', 'runner-1')->update(['state' => SandboxServerState::Active]),
    ],
    'paused' => [
        fn () => app(SandboxServers::class)->pause('runner-1'),
        fn () => Cache::forget('sandbox-server-paused:runner-1'),
    ],
    'silent' => [
        fn () => reachableServer('runner-1', ['at' => now()->subMinutes(2)->getTimestamp()]),
        fn () => childRunnerAnswers('runner-1'),
    ],
]);

describe('a copy of the parent', function (): void {
    test('it takes its place on the server of the parent, however empty another one is', function (bool $opensPullRequest): void {
        childRunner('runner-1', load: 6.0);
        childRunner('runner-2');
        $child = startChild(childOf(parentOn('runner-1'), $opensPullRequest));

        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->made)->toBe(['copy on runner-1, place on runner-1'])
            ->and($child->only('sandbox_host', 'place_taken_at'))->toBe(['sandbox_host' => 'runner-1', 'place_taken_at' => null])
            ->and(app(SandboxCapacity::class)->awakeCount('runner-1'))->toBe(2)
            ->and(app(SandboxCapacity::class)->awakeCount('runner-2'))->toBe(0);
    })->with([false, true]);

    test('a parent on the main server keeps its sub-thread there', function (): void {
        childRunner('runner-1');

        expect(startChild(childOf(parentOn(null)))->sandbox_host)->toBe('local')
            ->and($this->sandboxes->made)->toBe(['copy on local, place on local']);
    });

    test('only a sub-thread that still starts as a copy is bound to the parent', function (): void {
        childRunner('runner-1', load: 6.0);
        childRunner('runner-2');
        $parent = parentOn('runner-1');
        $servers = fn (Thread $thread): array => app(SandboxPlacement::class)->serversFor($thread);
        $fresh = childOf($parent);
        $failedStart = Thread::factory()->child($parent)->create(['sandbox_state' => ThreadSandboxState::Destroyed]);
        $worked = Thread::factory()->child($parent)->create(['sandbox_state' => ThreadSandboxState::Destroyed]);
        TaskRun::factory()->create(['thread_id' => $worked->id]);

        expect($servers($fresh))->toBe(['runner-1'])
            ->and($servers($failedStart))->toBe(['runner-1'])
            ->and($servers($worked))->toBe(['runner-2', 'local', 'runner-1']);
    });

    test('it waits for a place on a full server and does not go elsewhere', function (bool $opensPullRequest): void {
        $server = childRunner('runner-1', attributes: ['awake_cap' => 1]);
        childRunner('runner-2');
        $child = startChild(childOf(parentOn('runner-1'), $opensPullRequest));

        expectWaitingWithoutPlace($child);
        expect($this->sandboxes->made)->toBe([]);

        $server->update(['awake_cap' => 2]);
        sweepChildren();

        expect(hasStarted($child))->toBeTrue()->and($this->sandboxes->made)->toBe(['copy on runner-1, place on runner-1']);
    })->with([false, true]);

    test('after the parent moved, the next try deletes what the first one left and copies on the new server', function (): void {
        childRunner('runner-1');
        childRunner('runner-2', load: 6.0);
        $parent = parentOn('runner-1');
        $child = childOf($parent);
        // The first start was cut off after the copy.
        $child->forceFill(['sandbox_container' => "yak-thread-{$child->id}", 'sandbox_host' => 'runner-1', 'place_taken_at' => now()])->save();
        $parent->forceFill(['sandbox_host' => 'runner-2'])->save();

        startChild($child);

        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->deleted)->toBe(['runner-1'])
            ->and($this->sandboxes->made)->toBe(['copy on runner-2, place on runner-2'])
            ->and($child->fresh()->sandbox_host)->toBe('runner-2');
    });

    test('a sandbox that a terminal built stays while its sub-thread waits for a place on the same server', function (?string $server): void {
        config(['yak.threads.awake_cap' => 2]);
        childRunner('runner-1', attributes: ['awake_cap' => 2]);
        $child = childOf(parentOn($server));
        builtByTerminal($child, $server);

        startChild($child);

        expect(hasStarted($child))->toBeFalse()
            ->and($child->queued_for_slot_at)->not->toBeNull()
            ->and($this->sandboxes->deleted)->toBe([])
            ->and($child->only('sandbox_container', 'sandbox_state'))->toBe(['sandbox_container' => "yak-thread-{$child->id}", 'sandbox_state' => ThreadSandboxState::Running]);
    })->with(['the main server' => [null], 'a runner' => ['runner-1']]);

    test('a sandbox that a terminal built makes room for the copy on the same server', function (?string $server): void {
        childRunner('runner-1');
        $child = childOf(parentOn($server));
        builtByTerminal($child, $server);

        startChild($child);

        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->deleted)->toBe([$server ?? 'local'])
            ->and($this->sandboxes->made)->toBe(['copy on ' . ($server ?? 'local') . ', place on ' . ($server ?? 'local')]);
    })->with(['the main server' => [null], 'a runner' => ['runner-1']]);

    test('a sandbox on another server that a person took over is never replaced by a copy', function (): void {
        childRunner('runner-1');
        childRunner('runner-2');
        $child = childOf(parentOn('runner-1'));
        $child->forceFill(['sandbox_container' => "yak-thread-{$child->id}", 'sandbox_host' => 'runner-2', 'sandbox_state' => ThreadSandboxState::Running, 'taken_over_at' => now()])->save();

        startChild($child);

        expect($this->sandboxes->made)->toBe([])
            ->and($this->sandboxes->deleted)->toBe([])
            ->and($child->fresh()->sandbox_host)->toBe('runner-2');
    });

    test('when the parent moves after the place was taken, nothing is copied and the next try follows it', function (): void {
        childRunner('runner-1');
        childRunner('runner-2');
        $parent = parentOn('runner-1');
        $child = childOf($parent);
        $moves = true;
        Thread::saved(function (Thread $saved) use ($child, $parent, &$moves): void {
            if ($moves && $saved->is($child) && $saved->wasChanged('place_taken_at') && $saved->place_taken_at !== null) {
                $moves = false;
                Thread::query()->whereKey($parent->id)->update(['sandbox_host' => 'runner-2']);
            }
        });

        startChild($child);

        expectWaitingWithoutPlace($child);
        expect($moves)->toBeFalse()->and($this->sandboxes->made)->toBe([]);

        sweepChildren();
        expect(hasStarted($child))->toBeTrue()->and($this->sandboxes->made)->toBe(['copy on runner-2, place on runner-2']);
    });
});

describe('the server of the parent takes nothing new', function (): void {
    test('a sub-thread with its own pull request starts from the template on another server', function (Closure $lose, Closure $use): void {
        childRunner('runner-1');
        childRunner('runner-2');
        $child = childOf(parentOn('runner-1'), opensPullRequest: true);
        $lose();

        startChild($child);

        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->made)->toBe(['template on runner-2, place on runner-2'])
            ->and($child->fresh()->only('sandbox_host', 'place_taken_at'))->toBe(['sandbox_host' => 'runner-2', 'place_taken_at' => null])
            ->and(collect($this->sandboxes->calls)->where('threadId', $child->parent_thread_id))->toBeEmpty();
    })->with('servers that take nothing new');

    test('any other sub-thread waits until the server is used again', function (Closure $lose, Closure $use, ThreadKind $kind): void {
        childRunner('runner-1');
        childRunner('runner-2');
        $child = childOf(parentOn('runner-1'), kind: $kind);
        $lose();

        startChild($child);
        sweepChildren();

        expectWaitingWithoutPlace($child);
        expect($this->sandboxes->calls)->toBe([]);

        $use();
        sweepChildren();
        expect(hasStarted($child))->toBeTrue()->and($child->fresh()->sandbox_host)->toBe('runner-1');
    })->with('servers that take nothing new')->with([ThreadKind::Implement, ThreadKind::General, ThreadKind::Research]);

    test('a sub-thread that waits only for it keeps no free place from another person', function (SandboxServerState $state, bool $opensPullRequest, string $repo, bool $waitsForPlace): void {
        childRunner('runner-1', attributes: ['state' => $state]);
        $child = childOf(parentOn('runner-1', ['owner_user_id' => User::factory()->create()->id]), $opensPullRequest);
        $child->forceFill(['repo' => $repo, 'queued_for_slot_at' => now()])->save();

        expect(app(SandboxCapacity::class)->anotherPersonWaits(User::factory()->create()->id))->toBe($waitsForPlace);
    })->with([
        'a copy of a parent on a draining server' => [SandboxServerState::Draining, false, 'app', false],
        'a sub-thread that starts from the template' => [SandboxServerState::Draining, true, 'app', true],
        'a sub-thread in another repository' => [SandboxServerState::Draining, false, 'other', true],
        'a parent on a server in use' => [SandboxServerState::Active, false, 'app', true],
    ]);

    test('a sub-thread that waits for it stops no idle sandbox elsewhere', function (): void {
        childRunner('runner-1', attributes: ['state' => SandboxServerState::Draining]);
        childRunner('runner-2', attributes: ['awake_cap' => 1]);
        SandboxServer::query()->where('name', 'local')->update(['awake_cap' => 0]);
        $idle = Thread::factory()->create(['sandbox_container' => 'yak-thread-idle', 'sandbox_host' => 'runner-2', 'sandbox_state' => ThreadSandboxState::Paused, 'last_activity_at' => now()->subHours(9)]);

        expectWaitingWithoutPlace(startChild(childOf(parentOn('runner-1'))));
        expect($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
    });

    test('the wait ends too when the parent has a sandbox elsewhere', function (ThreadKind $kind): void {
        childRunner('runner-1', attributes: ['state' => SandboxServerState::Draining]);
        childRunner('runner-2');
        $parent = parentOn('runner-1');
        $child = startChild(childOf($parent, kind: $kind));
        expectWaitingWithoutPlace($child);

        $parent->forceFill(['sandbox_host' => 'runner-2'])->save();
        sweepChildren();

        expect(hasStarted($child))->toBeTrue()
            ->and($child->fresh()->sandbox_host)->toBe('runner-2')
            ->and(ThreadChannel::for($child->fresh()))->toBe("threads:{$child->id}@runner-2");
    })->with([ThreadKind::Implement, ThreadKind::Research]);

    test('a parent without a sandbox wakes on another server first', function (): void {
        childRunner('runner-1', attributes: ['state' => SandboxServerState::Draining]);
        childRunner('runner-2');
        $parent = parentOn('runner-1', ['sandbox_container' => null, 'sandbox_state' => ThreadSandboxState::None]);

        $child = startChild(childOf($parent));

        // The fake names no container, so only the servers are compared.
        expect($this->sandboxes->made)->toBe(['template on runner-2, place on runner-2', 'copy on runner-2, place on runner-2'])
            ->and($child->sandbox_host)->toBe($parent->fresh()->sandbox_host);
    });
});

describe('the sandbox that a person opened before the first turn', function (): void {
    beforeEach(function (): void {
        childRunner('runner-1');
        childRunner('runner-2');
    });

    dataset('servers of the parent and of the terminal', [
        'only the main server' => [null, null],
        'the same runner' => ['runner-1', 'runner-1'],
        'two runners' => ['runner-1', 'runner-2'],
    ]);

    test('it stays while a terminal is open, and the sub-thread says so', function (?string $parentServer, ?string $server): void {
        config(['yak.threads.awake_cap' => 3]);
        SandboxServer::query()->where('name', '!=', 'local')->update(['awake_cap' => 3]);
        $child = childOf(parentOn($parentServer));
        builtByTerminal($child, $server);
        // With this one the server of the parent is full, so a place would stop it.
        $idle = Thread::factory()->create(['sandbox_container' => 'yak-thread-idle', 'sandbox_host' => $parentServer, 'sandbox_state' => ThreadSandboxState::Paused, 'last_activity_at' => now()->subHours(9)]);
        $other = Thread::factory()->create(['sandbox_container' => 'yak-thread-other', 'sandbox_host' => $parentServer, 'sandbox_state' => ThreadSandboxState::Running, 'last_activity_at' => now()]);
        app(ThreadSandbox::class)->markSessionOpen($child);
        $before = count(stepsOnCards($child));

        startChild($child);
        sweepChildren();

        $reason = 'Waits until the terminal or editor in its sandbox is closed';
        expect(hasStarted($child))->toBeFalse()
            ->and($this->sandboxes->calls)->toBe([])
            ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
            ->and($child->refresh()->only('sandbox_container', 'sandbox_host', 'sandbox_state', 'place_taken_at', 'current_step'))
            ->toBe(['sandbox_container' => "yak-thread-{$child->id}", 'sandbox_host' => $server, 'sandbox_state' => ThreadSandboxState::Running, 'place_taken_at' => null, 'current_step' => $reason])
            ->and(array_slice(stepsOnCards($child), $before))->toBe([$reason])
            ->and(SubThreadState::for(Thread::query()->withoutGlobalScopes()->whereKey($child->id)->get(), User::factory()->create())[$child->id]['text'])->toBe($reason);

        $idle->delete();
        $other->delete();
        $this->travel((int) config('yak.threads.session_activity_seconds') + 1)->seconds();
        foreach (['runner-1', 'runner-2'] as $runner) {
            childRunnerAnswers($runner);
        }
        sweepChildren();

        $where = $parentServer ?? 'local';
        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->deleted)->toBe([$server ?? 'local'])
            ->and($this->sandboxes->made)->toBe(["copy on {$where}, place on {$where}"])
            ->and($child->fresh()->current_step)->toBeNull();
    })->with('servers of the parent and of the terminal');

    test('a start that finds the sandbox lock taken touches nothing and is tried again', function (?string $parentServer, ?string $server): void {
        $child = childOf(parentOn($parentServer));
        // The restore of the terminal took its place and has not named its container yet.
        $child->forceFill(['sandbox_host' => $server, 'place_taken_at' => now()])->save();
        $lock = Cache::lock(SandboxCapacity::sandboxLockName($child), 60);
        $lock->get();

        startChild($child);

        expect(hasStarted($child))->toBeFalse()
            ->and($child->queued_for_slot_at)->not->toBeNull()
            ->and($child->only('sandbox_host', 'current_step'))->toBe(['sandbox_host' => $server, 'current_step' => 'Waits while its sandbox is started or deleted'])
            ->and($child->place_taken_at)->not->toBeNull()
            ->and($this->sandboxes->calls)->toBe([]);

        builtByTerminal($child, $server);
        $child->forceFill(['place_taken_at' => null])->save();
        $lock->release();
        sweepChildren();

        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->deleted)->toBe([$server ?? 'local'])
            ->and($child->fresh()->sandbox_host)->toBe($parentServer ?? 'local');
    })->with('servers of the parent and of the terminal');

    test('a lock that is taken after the place keeps the copy away', function (): void {
        $child = childOf(parentOn('runner-1'));
        Thread::saved(function (Thread $saved) use ($child): void {
            if ($saved->is($child) && $saved->wasChanged('place_taken_at') && $saved->place_taken_at !== null) {
                Cache::lock(SandboxCapacity::sandboxLockName($child), 60)->get();
            }
        });

        startChild($child);

        expect(hasStarted($child))->toBeFalse()
            ->and($this->sandboxes->made)->toBe([])
            ->and($child->only('sandbox_container', 'sandbox_host', 'place_taken_at'))->toBe(['sandbox_container' => null, 'sandbox_host' => null, 'place_taken_at' => null]);
    });

    test('its work is pushed before it goes, and it stays while that fails', function (?string $parentServer, ?string $server): void {
        // Git runs for real in a local repository, and nothing else does.
        Process::swap(new Factory);
        Process::fake(['*incus*' => Process::result()]);
        $directory = sys_get_temp_dir() . '/yak-child-' . uniqid();
        File::makeDirectory($directory);
        $git = LocalGitSandboxManager::withRepository($directory);
        app()->instance(SandboxManager::class, $git);
        $child = childOf(parentOn($parentServer));
        $child->forceFill(['branch' => $git->branch])->save();
        builtByTerminal($child, $server);
        file_put_contents("{$git->workspace}/work.txt", 'precious');
        $git->rejectPushes();
        $destroyed = fn (): int => count(array_filter($git->calls, fn (array $call): bool => $call['operation'] === 'destroy'));

        startChild($child);

        expect(hasStarted($child))->toBeFalse()
            ->and($destroyed())->toBe(0)
            ->and($child->sandboxServer())->toBe($server ?? 'local')
            ->and($child->only('sandbox_container', 'sandbox_state', 'place_taken_at', 'current_step'))
            ->toBe(['sandbox_container' => "yak-thread-{$child->id}", 'sandbox_state' => ThreadSandboxState::Running, 'place_taken_at' => null, 'current_step' => 'Waits because Yak could not save the work in its sandbox. Yak tries again every hour']);

        unlink("{$git->bare}/hooks/pre-receive");
        $this->travel(62)->minutes();
        foreach (['runner-1', 'runner-2'] as $runner) {
            childRunnerAnswers($runner);
        }
        sweepChildren();

        expect($git->git(['show', "{$git->branch}:work.txt"]))->toBe('precious')
            ->and($destroyed())->toBe(1)
            ->and(hasStarted($child))->toBeTrue()
            ->and($child->fresh()->sandbox_host)->toBe($parentServer ?? 'local');
        File::deleteDirectory($directory);
    })->with('servers of the parent and of the terminal');

    test('the card follows when the wait goes on for another reason', function (): void {
        config(['yak.threads.awake_cap' => 2]);
        $child = childOf(parentOn(null));
        builtByTerminal($child, null);
        app(ThreadSandbox::class)->markSessionOpen($child);
        startChild($child);

        $this->travel((int) config('yak.threads.session_activity_seconds') + 1)->seconds();
        sweepChildren();

        expect(hasStarted($child))->toBeFalse()
            ->and($child->fresh()->current_step)->toBeNull()
            ->and(array_slice(stepsOnCards($child), -2))->toBe(['Waits until the terminal or editor in its sandbox is closed', null]);
    });

    test('the sub-thread waits before it takes a place while something else keeps the sandbox', function (Closure $keep, string $reason): void {
        $child = childOf(parentOn('runner-1', ['visibility' => ThreadVisibility::Private]));
        builtByTerminal($child, 'runner-1');
        $keep($child);

        startChild($child);

        expect(hasStarted($child))->toBeFalse()
            ->and($child->current_step)->toBe($reason)
            ->and($this->sandboxes->calls)->toBe([]);
    })->with([
        'work of Yak' => [fn (Thread $child) => app(ThreadSandbox::class)->holdAwake($child, 600), 'Waits while Yak finishes work in its sandbox'],
        'work that the owner has to publish' => [fn (Thread $child) => $child->forceFill(['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE])->save(), 'Waits until the work in its sandbox is published'],
    ]);

    test('files that are on no branch keep it', function (): void {
        $child = childOf(parentOn('runner-1'));
        $child->forceFill(['branch' => null])->save();
        builtByTerminal($child, 'runner-1');
        $this->mock(WipPreserver::class)->shouldReceive('preserveAll')->once()->withArgs(fn (Thread $thread, bool $isStrict): bool => $isStrict)->andThrow(new SandboxCommandFailed(WipPreserver::WITHOUT_BRANCH));

        startChild($child);

        expect(hasStarted($child))->toBeFalse()->and($this->sandboxes->deleted)->toBe([]);
    });

    test('what a failed start built goes at once, without a look at its files', function (Closure $leave): void {
        $child = childOf(parentOn('runner-1'), opensPullRequest: true);
        $leave($child);
        $this->sandboxes->calls = [];

        startChild($child);

        expect(hasStarted($child))->toBeTrue()
            ->and(collect($this->sandboxes->calls)->where('threadId', $child->id)->first()['operation'])->toBe('destroy');
    })->with([
        'a restore that stopped half way' => [function (Thread $child): void {
            builtByTerminal($child, 'runner-1');
            $child->restoreSteps()->update(['status' => RestoreStepStatus::Failed]);
        }],
        'its own build, whose checkout failed' => [function (Thread $child): void {
            test()->sandboxes->failNextCopy();
            test()->sandboxes->failingCommand = 'checkout --force';
            rescue(fn () => startChild($child), report: false);
            test()->sandboxes->failingCommand = null;
        }],
    ]);

    test('a sandbox that its server cannot delete stays on the row', function (): void {
        $child = childOf(parentOn('runner-1'));
        builtByTerminal($child, 'runner-2');
        $this->sandboxes->deleteFailure = SandboxServerUnreachable::named('runner-2');

        startChild($child);

        Queue::assertNotPushed(DeleteUnnamedSandboxJob::class);
        expect(hasStarted($child))->toBeFalse()
            ->and($this->sandboxes->made)->toBe([])
            ->and($child->only('sandbox_host', 'sandbox_state', 'current_step'))->toBe(['sandbox_host' => 'runner-2', 'sandbox_state' => ThreadSandboxState::Running, 'current_step' => 'Waits until its old sandbox can be deleted']);
    });
});

test('a later turn of a research sub-thread follows a parent that was rebuilt on another server', function (): void {
    childRunner('runner-1');
    childRunner('runner-2');
    $parent = parentOn('runner-1');
    $child = startChild(childOf($parent, kind: ThreadKind::Research));
    expect($child->sandbox_host)->toBe('runner-1');
    $parent->forceFill(['sandbox_host' => 'runner-2'])->save();

    expect(app(ResearchChildRunner::class)->refreshWorktree($child))->toBeTrue()
        ->and($child->fresh()->only('sandbox_container', 'sandbox_host'))->toBe(['sandbox_container' => 'yak-thread-parent', 'sandbox_host' => 'runner-2'])
        ->and($this->sandboxes->made)->toBe([]);
});

test('a sub-thread in another repository is placed like a new thread', function (): void {
    childRunner('runner-1', load: 6.0);
    childRunner('runner-2');
    $other = Repository::factory()->create(['slug' => 'other', 'sandbox_snapshot' => 'yak-tpl-other/ready-v1']);
    childTemplateOn('runner-1', $other);
    childTemplateOn('runner-2', $other);

    $child = childOf(parentOn('runner-1'));
    $child->forceFill(['repo' => 'other'])->save();
    startChild($child);

    expect(hasStarted($child))->toBeTrue()
        ->and($child->sandbox_host)->toBe('runner-2')
        ->and($this->sandboxes->made)->toBe(['template on runner-2, place on runner-2']);
});

describe('a copy that fails', function (): void {
    test('the new sandbox keeps the place while a new thread may use that server', function (bool $opensPullRequest): void {
        childRunner('runner-1', load: 6.0);
        childRunner('runner-2');
        $this->sandboxes->failNextCopy();

        $child = startChild(childOf(parentOn('runner-1'), $opensPullRequest));

        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->made)->toBe(['copy on runner-1, place on runner-1', 'template on runner-1, place on runner-1'])
            ->and($child->only('sandbox_host', 'place_taken_at'))->toBe(['sandbox_host' => 'runner-1', 'place_taken_at' => null]);
    })->with([false, true]);

    test('it moves its place when that server takes no new threads', function (bool $opensPullRequest): void {
        childRunner('runner-1', attributes: ['accepts_threads' => false]);
        childRunner('runner-2');
        $this->sandboxes->failNextCopy();

        $child = startChild(childOf(parentOn('runner-1'), $opensPullRequest));

        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->made)->toBe(['copy on runner-1, place on runner-1', 'template on runner-2, place on runner-2'])
            ->and($child->only('sandbox_host', 'place_taken_at'))->toBe(['sandbox_host' => 'runner-2', 'place_taken_at' => null])
            ->and(app(SandboxCapacity::class)->awakeCount())->toBe(2);
    })->with([false, true]);

    test('it waits without a place when no other server has room, and the next try copies again', function (): void {
        childRunner('runner-1', attributes: ['accepts_threads' => false]);
        childRunner('runner-2', attributes: ['awake_cap' => 0]);
        SandboxServer::query()->where('name', 'local')->update(['awake_cap' => 0]);
        $this->sandboxes->failNextCopy();

        $child = startChild(childOf(parentOn('runner-1')));

        expectWaitingWithoutPlace($child);
        expect(app(SandboxCapacity::class)->awakeCount())->toBe(1);

        sweepChildren();
        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->made)->toBe(['copy on runner-1, place on runner-1', 'copy on runner-1, place on runner-1']);
    });

    test('a server that also fails the template hands the sub-thread to another one', function (): void {
        childRunner('runner-1');
        childRunner('runner-2');
        $this->sandboxes->failNextCopy();
        $this->sandboxes->createFailures['runner-1'] = new SandboxCommandFailed('no space left');

        $child = startChild(childOf(parentOn('runner-1'), opensPullRequest: true));

        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->made)->toBe(['copy on runner-1, place on runner-1', 'template on runner-1, place on runner-1', 'template on runner-2, place on runner-2'])
            ->and($child->blocked_reason)->toBeNull()
            ->and($child->sandbox_host)->toBe('runner-2');
    });

    test('one that must be a copy goes back to the server of the parent after a failed start, and never to another one', function (): void {
        childRunner('runner-1');
        childRunner('runner-2', attributes: ['awake_cap' => 0]);
        SandboxServer::query()->where('name', 'local')->update(['awake_cap' => 0]);
        $this->sandboxes->failNextCopy();
        $this->sandboxes->createFailures['runner-1'] = new SandboxCommandFailed('no space left');
        $child = childOf(parentOn('runner-1'));
        rescue(fn () => startChild($child), report: false);
        expect(hasStarted($child))->toBeFalse();

        // The pause of the server is over, and another server has room by now.
        $this->travel(6)->minutes();
        childRunnerAnswers('runner-1');
        childRunnerAnswers('runner-2');
        SandboxServer::query()->update(['awake_cap' => null]);
        $this->sandboxes->createFailures = [];
        $this->sandboxes->made = [];
        startChild($child);

        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->made)->toBe(['copy on runner-1, place on runner-1']);
    });

    test('the place that it holds itself does not count against the limit of the parent', function (): void {
        childRunner('runner-1', attributes: ['accepts_threads' => false]);
        childRunner('runner-2');
        $this->sandboxes->failNextCopy();

        expect(hasStarted(startChild(childOf(parentOn('runner-1', ['child_awake_limit' => 1])))))->toBeTrue();
    });

    test('a server that is lost during the copy leaves the copy to a job', function (bool $opensPullRequest): void {
        childRunner('runner-1');
        childRunner('runner-2');
        $child = childOf(parentOn('runner-1'), $opensPullRequest);
        $this->sandboxes->failNextCopy();
        $this->sandboxes->beforeCopy = function (): void {
            reachableServer('runner-1', ['at' => now()->subMinutes(2)->getTimestamp()]);
            $this->sandboxes->deleteFailure = SandboxServerUnreachable::named('runner-1');
        };

        startChild($child);

        Queue::assertPushed(DeleteUnnamedSandboxJob::class, fn (DeleteUnnamedSandboxJob $job): bool => [$job->server, $job->container] === ['runner-1', "yak-thread-{$child->id}"]);

        if (! $opensPullRequest) {
            expectWaitingWithoutPlace($child);

            return;
        }

        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->made)->toBe(['copy on runner-1, place on runner-1', 'template on runner-2, place on runner-2']);
    })->with([false, true]);

    test('a server that answers but cannot delete the copy keeps the sub-thread', function (): void {
        childRunner('runner-1');
        childRunner('runner-2');
        $this->sandboxes->failNextCopy();
        $this->sandboxes->deleteFailure = new SandboxCommandFailed('busy');

        $child = startChild(childOf(parentOn('runner-1'), opensPullRequest: true));

        Queue::assertNotPushed(DeleteUnnamedSandboxJob::class);
        expect($child->queued_for_slot_at)->not->toBeNull()
            ->and($child->only('sandbox_container', 'sandbox_host', 'place_taken_at'))->toBe(['sandbox_container' => "yak-thread-{$child->id}", 'sandbox_host' => 'runner-1', 'place_taken_at' => null]);
    });

    test('with one server the sub-thread keeps its place and asks for no other', function (bool $opensPullRequest): void {
        $this->sandboxes->failNextCopy();
        // A second question for a place would find too little memory.
        $this->sandboxes->beforeCopy = fn () => $this->sandboxes->memoryBytes = 0;

        $child = startChild(childOf(parentOn(null), $opensPullRequest));

        expect(hasStarted($child))->toBeTrue()
            ->and($this->sandboxes->made)->toBe(['copy on local, place on local', 'template on local, place on local'])
            ->and($child->blocked_reason)->not->toBe(ThreadBlockReason::WaitingForSandbox);
    })->with([false, true]);
});
