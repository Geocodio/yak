<?php

use App\Enums\RestoreStepStatus;
use App\Enums\SandboxServerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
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
use App\Models\ThreadRepository;
use App\Models\ThreadRestoreStep;
use App\Models\User;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Stacks\ChildAwakeLimit;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\ResearchChildRunner;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadChannel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\FakeSessionFileSync;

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
