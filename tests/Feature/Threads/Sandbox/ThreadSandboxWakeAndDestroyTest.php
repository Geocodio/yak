<?php

use App\Enums\EvictionReason;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Exceptions\SandboxCommandFailed;
use App\Jobs\Threads\StartThreadPreviewJob;
use App\Models\SandboxEviction;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Secrets\SandboxSecrets;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\WipPreserver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';

beforeEach(function () {
    Sleep::fake(syncWithCarbon: true);
});

function wakeDestroyCalls(): array
{
    return array_column(app(SandboxManager::class)->calls, 'operation');
}

test('waking a paused sandbox resumes it, records it as running, clears the unchecked note and tells open pages', function () {
    Event::fake([ThreadEventBroadcast::class]);
    $thread = Thread::factory()->paused()->create(['sandbox_deleted_unchecked_reason' => 'old note']);

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);

    expect($wake->ready)->toBeTrue()
        ->and(wakeDestroyCalls())->toBe(['resume'])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($thread->fresh()->sandbox_deleted_unchecked_reason)->toBeNull();
    $states = Event::dispatched(ThreadEventBroadcast::class)->map(fn (array $arguments): ?string => $arguments[0]->broadcastWith()['data']['sandboxState'] ?? null)->filter()->values();
    expect($states->all())->toBe(['running']);
});

test('waking a stopped sandbox starts it, drops the old runner and queues the dev server', function () {
    Queue::fake();
    $thread = Thread::factory()->stopped()->create(['repo' => 'acme/widgets', 'runner_state' => RunnerState::Idle]);
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('', 7);

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);

    expect($wake->ready)->toBeTrue()
        ->and(wakeDestroyCalls())->toBe(['start', 'exec', 'exec'])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($thread->fresh()->runner_state)->toBe(RunnerState::None)
        ->and($thread->fresh()->place_taken_at)->toBeNull();
    Queue::assertPushed(StartThreadPreviewJob::class);
});

test('ensure awake gives a sandbox its shared keys back, also when no turn follows', function () {
    Queue::fake();
    $thread = Thread::factory()->stopped()->create(['runner_state' => RunnerState::Idle]);
    $stateAtWrite = null;
    app()->instance(SandboxSecrets::class, $secrets = Mockery::mock(SandboxSecrets::class));
    $secrets->shouldReceive('ensure')->once()->andReturnUsing(function (Thread $woken) use (&$stateAtWrite): void {
        $stateAtWrite = $woken->fresh()?->sandbox_state;
    });

    app(ThreadSandbox::class)->ensureAwake($thread);

    expect($stateAtWrite)->toBe(ThreadSandboxState::Running);
});

test('a sandbox gets its shared keys back before its last work is pushed', function () {
    $thread = Thread::factory()->stopped()->create(['runner_state' => RunnerState::None]);
    $order = [];
    app()->instance(SandboxSecrets::class, $secrets = Mockery::mock(SandboxSecrets::class));
    $secrets->shouldReceive('ensure')->andReturnUsing(function () use (&$order): void {
        $order[] = 'keys';
    });
    app()->instance(WipPreserver::class, $wip = Mockery::mock(WipPreserver::class));
    $wip->shouldReceive('preserveAll')->once()->andReturnUsing(function () use (&$order): bool {
        $order[] = 'push';

        return false;
    });

    app(ThreadSandbox::class)->destroy($thread);

    expect($order)->toBe(['keys', 'push']);
});

test('a wake sends nothing when the sandbox is awake, starting or already being woken', function (ThreadSandboxState $state, bool $isLocked, array $expected) {
    $thread = previewSandboxThread(['sandbox_state' => $state]);

    if ($isLocked) {
        Cache::lock("thread-sandbox:{$thread->id}", 60)->get();
    }

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);

    expect([$wake->ready, $wake->restoring, $wake->wakingElsewhere])->toBe($expected)
        ->and(wakeDestroyCalls())->toBe([])
        ->and($thread->fresh()->sandbox_state)->toBe($state);
})->with([
    'running' => [ThreadSandboxState::Running, false, [true, false, false]],
    'starting' => [ThreadSandboxState::Starting, false, [false, true, true]],
    'locked' => [ThreadSandboxState::Stopped, true, [false, true, true]],
]);

test('a research child wakes the sandbox of its parent', function () {
    $parent = Thread::factory()->paused()->create();
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $parent->sandbox_container, 'sandbox_state' => ThreadSandboxState::Paused]);

    expect(app(ThreadSandbox::class)->ensureAwake($child)->ready)->toBeTrue()
        ->and(app(SandboxManager::class)->calls)->toHaveCount(1)
        ->and(app(SandboxManager::class)->calls[0]['threadId'])->toBe($parent->id);
});

test('a wake without a free place marks the thread as waiting and clears the mark when a place is free', function () {
    config(['yak.threads.awake_cap' => 1]);
    $holder = previewSandboxThread();
    $thread = Thread::factory()->stopped()->create();

    $wake = app(ThreadSandbox::class)->ensureAwake($thread);

    expect([$wake->ready, $wake->waitingForSlot])->toBe([false, true])
        ->and($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox)
        ->and($thread->fresh()->blocked_at)->not->toBeNull()
        ->and(wakeDestroyCalls())->toBe([]);

    $holder->update(['sandbox_state' => ThreadSandboxState::Stopped]);

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and($thread->fresh()->blocked_reason)->toBeNull()
        ->and($thread->fresh()->blocked_at)->toBeNull();
});

test('a wake without a free place stops the oldest paused sandbox and notes why', function () {
    config(['yak.threads.awake_cap' => 2]);
    $newer = Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(20), 'runner_state' => RunnerState::None]);
    $older = Thread::factory()->paused()->create(['last_activity_at' => now()->subHour(), 'runner_state' => RunnerState::None]);
    $thread = Thread::factory()->stopped()->create();

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and($older->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($newer->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and(SandboxEviction::query()->pluck('reason')->all())->toBe([EvictionReason::GlobalCap]);
});

test('a container that an unfinished start left running is stopped and started again', function () {
    $thread = previewSandboxThread(['sandbox_state' => ThreadSandboxState::Stopped]);
    app(SandboxManager::class)->leaveRunning($thread);

    expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
        ->and(array_slice(wakeDestroyCalls(), 0, 2))->toBe(['stop', 'start'])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

test('a start that fails leaves the sandbox stopped and gives the place and the lock back', function () {
    app()->instance(SandboxManager::class, new class extends FakeSandboxManager
    {
        public function start(Thread $thread): void
        {
            throw new RuntimeException('forkstart failed');
        }
    });
    $thread = Thread::factory()->stopped()->create();

    expect(fn () => app(ThreadSandbox::class)->ensureAwake($thread))->toThrow(RuntimeException::class, 'forkstart failed')
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($thread->fresh()->place_taken_at)->toBeNull()
        ->and(Cache::lock("thread-sandbox:{$thread->id}", 1)->get())->toBeTrue();
});

test('a destroy whose work cannot be pushed puts the sandbox back as it was', function (ThreadSandboxState $state, array $expected) {
    $thread = previewSandboxThread(['sandbox_state' => $state, 'runner_state' => RunnerState::None]);
    $this->mock(WipPreserver::class)->shouldReceive('preserveAll')->once()->andThrow(new RuntimeException('push rejected'));

    app(ThreadSandbox::class)->destroy($thread);

    expect($thread->fresh()->sandbox_state)->toBe($state)
        ->and(wakeDestroyCalls())->toBe($expected);
})->with([
    'stopped' => [ThreadSandboxState::Stopped, ['start', 'stop']],
    'paused' => [ThreadSandboxState::Paused, ['resume', 'pause']],
    'running' => [ThreadSandboxState::Running, []],
]);

test('a destroy that failed to push waits an hour and then removes the sandbox', function () {
    $thread = Thread::factory()->stopped()->create();
    $preserver = $this->mock(WipPreserver::class);
    $preserver->shouldReceive('preserveAll')->once()->andThrow(new RuntimeException('push rejected'));
    $preserver->shouldReceive('preserveAll')->once()->andReturnFalse();

    app(ThreadSandbox::class)->destroy($thread);
    $this->travel(59)->minutes();
    app(ThreadSandbox::class)->destroy($thread);
    expect(wakeDestroyCalls())->toBe(['start', 'stop']);

    $this->travel(2)->minutes();
    app(ThreadSandbox::class)->destroy($thread);

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and(wakeDestroyCalls())->toBe(['start', 'stop', 'start', 'destroy']);
});

test('a destroy leaves a busy or locked sandbox alone', function (Closure $arrange) {
    $thread = previewSandboxThread();
    $arrange($thread);

    app(ThreadSandbox::class)->destroy($thread);

    expect(wakeDestroyCalls())->toBe([])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
})->with([
    'a turn runs' => [fn (Thread $thread) => TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running])],
    'another operation holds the lock' => [fn (Thread $thread) => Cache::lock("thread-sandbox:{$thread->id}", 60)->get()],
]);

test('discarding a sandbox removes it without waking, syncing or pushing', function () {
    $thread = Thread::factory()->stopped()->create();
    $this->mock(WipPreserver::class)->shouldNotReceive('preserveAll');

    app(ThreadSandbox::class)->destroy($thread, preserveWork: false);

    expect(wakeDestroyCalls())->toBe(['destroy'])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

test('a late call that holds an old copy of the row leaves the newer state alone', function (ThreadSandboxState $seen, ThreadSandboxState $now, string $method) {
    $thread = previewSandboxThread(['sandbox_state' => $seen, 'runner_state' => RunnerState::None]);
    Thread::query()->whereKey($thread->id)->update(['sandbox_state' => $now->value]);

    app(ThreadSandbox::class)->{$method}($thread);

    expect(wakeDestroyCalls())->toBe([])
        ->and($thread->fresh()->sandbox_state)->toBe($now);
})->with([
    'a wake of one that runs by now' => [ThreadSandboxState::Stopped, ThreadSandboxState::Running, 'ensureAwake'],
    'a restore check of one that runs by now' => [ThreadSandboxState::Destroyed, ThreadSandboxState::Running, 'restoreIfNeeded'],
    'a retry of a restore that is done' => [ThreadSandboxState::Destroyed, ThreadSandboxState::Running, 'restore'],
    'a destroy of one that is gone' => [ThreadSandboxState::Running, ThreadSandboxState::Destroyed, 'destroy'],
]);

test('a start that Incus refuses is an error, not a container that was left running', function () {
    app()->instance(SandboxManager::class, new class extends FakeSandboxManager
    {
        public function start(Thread $thread): void
        {
            throw new SandboxCommandFailed('forkstart failed', 1);
        }
    });
    $thread = Thread::factory()->stopped()->create();

    expect(fn () => app(ThreadSandbox::class)->ensureAwake($thread))->toThrow(SandboxCommandFailed::class, 'forkstart failed')
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('a wake waits when the sandbox that should make room cannot be stopped', function () {
    config(['yak.threads.awake_cap' => 1]);
    $paused = Thread::factory()->paused()->create(['last_activity_at' => now()->subHour(), 'runner_state' => RunnerState::None]);
    $this->mock(WipPreserver::class)->shouldReceive('preserveAll')->once()->andThrow(new RuntimeException('push rejected'));

    expect(app(ThreadSandbox::class)->ensureAwake(Thread::factory()->stopped()->create())->waitingForSlot)->toBeTrue()
        ->and(SandboxEviction::query()->count())->toBe(0)
        ->and($paused->fresh()->sandbox_state)->not->toBe(ThreadSandboxState::Stopped);
});
