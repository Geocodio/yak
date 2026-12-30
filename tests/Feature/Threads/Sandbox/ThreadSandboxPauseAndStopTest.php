<?php

use App\DataTransferObjects\ConfigSnapshot;
use App\Enums\RunnerState;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\RepositoryConfig;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\WipPreserver;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';

beforeEach(function () {
    Sleep::fake(syncWithCarbon: true);
    $this->freezeSecond();
});

function pauseStopCalls(): array
{
    return array_column(app(SandboxManager::class)->calls, 'operation');
}

test('pausing an idle sandbox records the state and time on every thread that shares it, logs the change and tells open pages', function () {
    Event::fake([ThreadEventBroadcast::class]);
    Log::spy();
    $thread = previewSandboxThread();
    $child = Thread::factory()->child($thread)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $thread->sandbox_container, 'sandbox_state' => ThreadSandboxState::Running]);
    $run = TaskRun::factory()->create(['thread_id' => $child->id, 'turn_state' => TurnState::Running]);
    $other = previewSandboxThread();

    app(ThreadSandbox::class)->pauseIfIdle($thread);
    expect(pauseStopCalls())->toBe([])->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);

    $run->update(['turn_state' => TurnState::Completed]);
    app(ThreadSandbox::class)->pauseIfIdle($thread);

    expect(pauseStopCalls())->toBe(['pause'])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($thread->fresh()->sandbox_state_changed_at->equalTo(now()))->toBeTrue()
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($other->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
    Log::shouldHaveReceived('info')->once()->with('Thread sandbox state recorded', ['thread' => $thread->id, 'container' => $thread->sandbox_container, 'from' => 'running', 'to' => 'paused']);
    $states = Event::dispatched(ThreadEventBroadcast::class)->map(fn (array $arguments): ?string => $arguments[0]->broadcastWith()['data']['sandboxState'] ?? null)->filter()->values();
    expect($states->all())->toBe(['paused']);
});

test('a sandbox that is in use or already moving is not paused', function (Closure $arrange) {
    $thread = previewSandboxThread();
    $arrange($thread);

    app(ThreadSandbox::class)->pauseIfIdle($thread);

    expect(pauseStopCalls())->toBe([]);
})->with([
    'it is a research child in the sandbox of its parent' => [fn (Thread $thread) => $thread->update(['kind' => ThreadKind::Research, 'parent_thread_id' => Thread::factory()->create(['sandbox_container' => $thread->sandbox_container])->id])],
    'a turn runs' => [fn (Thread $thread) => TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running])],
    'a session is open' => [fn (Thread $thread) => app(ThreadSandbox::class)->markSessionOpen($thread)],
    'a hold is on' => [fn (Thread $thread) => app(ThreadSandbox::class)->holdAwake($thread, 60)],
    'another operation holds the lock' => [fn (Thread $thread) => Cache::lock("thread-sandbox:{$thread->id}", 60)->get()],
    'the row changed since the thread was read' => [fn (Thread $thread) => Thread::query()->whereKey($thread->id)->update(['sandbox_state' => ThreadSandboxState::Stopped->value])],
]);

test('an open session lasts until its heartbeats stop', function () {
    $thread = previewSandboxThread();
    $lifetime = (int) config('yak.threads.session_activity_seconds');
    $sandbox = app(ThreadSandbox::class);

    $sandbox->markSessionOpen($thread);
    $this->travel((int) ($lifetime * 0.75))->seconds();
    $sandbox->markSessionOpen($thread);
    $this->travel((int) ($lifetime * 0.75))->seconds();
    $sandbox->pauseIfIdle($thread);
    expect(pauseStopCalls())->toBe([]);

    $this->travel((int) ($lifetime * 0.25) + 2)->seconds();
    $sandbox->pauseIfIdle($thread);

    expect(pauseStopCalls())->toBe(['pause']);
});

test('a sandbox stays held until every holder has released it, and a forgotten hold runs out', function () {
    $thread = previewSandboxThread();
    $sandbox = app(ThreadSandbox::class);

    $sandbox->holdAwake($thread, 600);
    $sandbox->holdAwake($thread, 60, 'setup:7');
    $sandbox->releaseHold($thread);
    expect($sandbox->isHeld($thread))->toBeTrue();

    $this->travel(61)->seconds();
    expect($sandbox->isHeld($thread))->toBeFalse();

    $sandbox->holdAwake($thread, 600);
    $sandbox->holdAwake($thread, 600, 'setup:7');
    $sandbox->releaseHold($thread);
    $sandbox->releaseHold($thread, 'setup:7');
    $sandbox->pauseIfIdle($thread);

    expect(pauseStopCalls())->toBe(['pause']);
});

test('activity is saved at most once in thirty seconds', function () {
    $thread = previewSandboxThread(['last_activity_at' => now()->subHour()]);
    $start = now()->toImmutable();

    app(ThreadSandbox::class)->touch($thread);
    $this->travel(29)->seconds();
    app(ThreadSandbox::class)->touch($thread);
    expect($thread->fresh()->last_activity_at->equalTo($start))->toBeTrue();

    $this->travel(2)->seconds();
    app(ThreadSandbox::class)->touch($thread);

    expect($thread->fresh()->last_activity_at->equalTo($start->addSeconds(31)))->toBeTrue();
});

test('ending the runner sends the end command and leaves the sandbox and the stored session alone', function () {
    $thread = previewSandboxThread(['runner_state' => RunnerState::Idle]);
    $paused = previewSandboxThread(['sandbox_state' => ThreadSandboxState::Paused, 'runner_state' => RunnerState::Idle]);
    Sleep::whenFakingSleep(fn () => $thread->update(['runner_state' => RunnerState::None]));

    app(ThreadSandbox::class)->endRunner($thread);
    app(ThreadSandbox::class)->endRunner($paused);

    expect(app(BrokerStreams::class)->commands("threads:{$thread->id}"))->toBe([['type' => 'end']])
        ->and($thread->fresh()->runner_state)->toBe(RunnerState::None)
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(app(SessionFileSync::class)->synced)->toBe([])
        ->and(pauseStopCalls())->toBe([])
        ->and(app(BrokerStreams::class)->commands("threads:{$paused->id}"))->toBe([])
        ->and($paused->fresh()->runner_state)->toBe(RunnerState::Idle);
});

test('a stop ends the runner, waits for it to leave, syncs the session and then stops', function () {
    $thread = previewSandboxThread(['sandbox_state' => ThreadSandboxState::Paused, 'runner_state' => RunnerState::Idle]);
    $streams = app(BrokerStreams::class);
    $sync = app(SessionFileSync::class);
    $seenWhileWaiting = [];
    Sleep::whenFakingSleep(function () use ($thread, $streams, $sync, &$seenWhileWaiting) {
        $seenWhileWaiting[] = [count($streams->commands("threads:{$thread->id}")), count($sync->synced), pauseStopCalls()];
        $thread->update(['runner_state' => RunnerState::None]);
    });

    app(ThreadSandbox::class)->stop($thread);

    expect($seenWhileWaiting)->toBe([[1, 0, ['resume']]])
        ->and($streams->commands("threads:{$thread->id}"))->toBe([['type' => 'end']])
        ->and($sync->synced)->toBe([$thread->id])
        ->and(pauseStopCalls())->toBe(['resume', 'stop'])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($thread->fresh()->runner_state)->toBe(RunnerState::None);
});

test('a stop goes on when the runner never leaves and the session cannot be synced', function () {
    config(['yak.threads.stop_timeout_seconds' => 5]);
    $thread = previewSandboxThread(['runner_state' => RunnerState::Idle]);
    app()->instance(SessionFileSync::class, new class implements SessionFileSync
    {
        public function syncFromSandbox(Thread $thread): void
        {
            throw new RuntimeException('boom');
        }

        public function restoreIntoSandbox(Thread $thread): void {}
    });

    app(ThreadSandbox::class)->stop($thread);

    Sleep::assertSleptTimes(5);
    expect(app(SandboxManager::class)->calls)->toHaveCount(1)
        ->and(app(SandboxManager::class)->calls[0]['arguments'])->toBe(['timeoutSeconds' => 5])
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('a stop that arrives late or during other work changes nothing', function (Closure $arrange, ThreadSandboxState $kept) {
    $thread = previewSandboxThread(['runner_state' => RunnerState::None]);
    $arrange($thread);

    app(ThreadSandbox::class)->stop($thread);

    expect(pauseStopCalls())->toBe([])
        ->and(app(BrokerStreams::class)->commands("threads:{$thread->id}"))->toBe([])
        ->and($thread->fresh()->sandbox_state)->toBe($kept);
})->with([
    'a turn runs' => [fn (Thread $thread) => TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]), ThreadSandboxState::Running],
    'a wake holds the lock' => [fn (Thread $thread) => Cache::lock("thread-sandbox:{$thread->id}", 60)->get(), ThreadSandboxState::Running],
    'the sandbox is starting by now' => [fn (Thread $thread) => Thread::query()->whereKey($thread->id)->update(['sandbox_state' => ThreadSandboxState::Starting->value]), ThreadSandboxState::Starting],
    'the sandbox was destroyed meanwhile' => [fn (Thread $thread) => Thread::query()->whereKey($thread->id)->update(['sandbox_state' => ThreadSandboxState::Destroyed->value]), ThreadSandboxState::Destroyed],
]);

test('a stop command that fails is not recorded as stopped and frees the lock', function () {
    app()->instance(SandboxManager::class, new class extends FakeSandboxManager
    {
        public function stop(Thread $thread, int $timeoutSeconds): void
        {
            throw new RuntimeException('incus stop failed');
        }
    });
    $thread = previewSandboxThread(['runner_state' => RunnerState::None]);

    expect(fn () => app(ThreadSandbox::class)->stop($thread))->toThrow(RuntimeException::class, 'incus stop failed')
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(Cache::lock("thread-sandbox:{$thread->id}", 1)->get())->toBeTrue();
});

test('a stop stores the destroy delay of the repository, and a config it cannot read keeps the old one', function (Closure $config, int $expected) {
    $thread = previewSandboxThread(['runner_state' => RunnerState::None, 'destroy_after_hours' => 48]);
    Repository::factory()->create(['slug' => $thread->repo]);
    $config();

    app(ThreadSandbox::class)->stop($thread);

    expect($thread->fresh()->destroy_after_hours)->toBe($expected)
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
})->with([
    'read' => [fn () => fakeYakFiles(['config.yml' => "version: 1\ndestroy_after_hours: 168\n"]), 168],
    'unavailable' => [fn () => bindConfigSnapshot(ConfigSnapshot::unavailable()), 48],
    'the read throws' => [fn () => app()->instance(RepositoryConfig::class, new class extends RepositoryConfig
    {
        public function __construct() {}

        public function snapshot(Repository $repository): ConfigSnapshot
        {
            throw new RuntimeException('github down');
        }
    }), 48],
]);

test('a destroy delay that cannot be saved is logged and the sandbox still stops', function () {
    Log::spy();
    $thread = previewSandboxThread(['runner_state' => RunnerState::None, 'destroy_after_hours' => 48]);
    Repository::factory()->create(['slug' => $thread->repo]);
    fakeYakFiles(['config.yml' => "version: 1\ndestroy_after_hours: 168\n"]);
    Thread::saving(fn (Thread $saving) => $saving->isDirty('destroy_after_hours') ? throw new RuntimeException('database down') : null);

    try {
        app(ThreadSandbox::class)->stop($thread);
    } finally {
        Thread::flushEventListeners();
        Thread::clearBootedModels();
    }

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'destroy delay'))->once();
    expect($thread->fresh()->destroy_after_hours)->toBe(48)
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('stopping or destroying a research child syncs its transcript, removes its folders and leaves the parent sandbox alone', function (string $action, bool $syncFails) {
    $parent = previewSandboxThread();
    $child = Thread::factory()->child($parent)->create(['name' => 'scan', 'kind' => ThreadKind::Research, 'sandbox_container' => $parent->sandbox_container, 'sandbox_state' => ThreadSandboxState::Running, 'claude_config_dir' => '/home/yak/.claude-child']);
    $sync = new class($syncFails) implements SessionFileSync
    {
        public ?int $callsBefore = null;

        public function __construct(private bool $fails) {}

        public function syncFromSandbox(Thread $thread): void
        {
            $this->callsBefore = count(app(SandboxManager::class)->calls);

            if ($this->fails) {
                throw new RuntimeException('boom');
            }
        }

        public function restoreIntoSandbox(Thread $thread): void {}
    };
    app()->instance(SessionFileSync::class, $sync);

    app(ThreadSandbox::class)->{$action}($child);

    $calls = app(SandboxManager::class)->calls;
    expect($sync->callsBefore)->toBe(0)
        ->and(pauseStopCalls())->toBe(['exec'])
        ->and($calls[0]['threadId'])->toBe($parent->id)
        ->and(end($calls[0]['arguments']['command']))->toBe('/home/yak/.claude-child')
        ->and($calls[0]['arguments']['command'][2])->toContain('rm -rf')
        ->and(app(BrokerStreams::class)->commands("threads:{$child->id}"))->toBe([['type' => 'kill']])
        ->and($child->fresh()->sandbox_container)->toBeNull()
        ->and($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
})->with([['stop', false], ['stop', true], ['destroy', false]]);

test('a late end of the runner sends nothing to a sandbox that was stopped meanwhile', function () {
    $thread = previewSandboxThread(['runner_state' => RunnerState::Idle]);
    Thread::query()->whereKey($thread->id)->update(['sandbox_state' => ThreadSandboxState::Stopped->value]);

    app(ThreadSandbox::class)->endRunner($thread);

    expect(app(BrokerStreams::class)->commands("threads:{$thread->id}"))->toBe([]);
});

test('a destroy syncs on a best effort and removes the sandbox when the session cannot be read', function () {
    app()->instance(SessionFileSync::class, new class implements SessionFileSync
    {
        public function syncFromSandbox(Thread $thread): void
        {
            throw new RuntimeException('boom');
        }

        public function restoreIntoSandbox(Thread $thread): void {}
    });
    $thread = previewSandboxThread(['runner_state' => RunnerState::None]);
    $this->mock(WipPreserver::class)->shouldReceive('preserveAll')->andReturnFalse();

    app(ThreadSandbox::class)->destroy($thread);

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

test('a research child is released, and loses its placeholder, also when its folders cannot be removed', function () {
    $parent = previewSandboxThread();
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $parent->sandbox_container, 'sandbox_state' => ThreadSandboxState::Running]);
    app()->instance(SandboxManager::class, new class extends FakeSandboxManager
    {
        public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
        {
            throw new RuntimeException('incus exec failed');
        }
    });
    $this->mock(AuthProxyPlaceholders::class)->shouldReceive('revoke')->once()->withArgs(fn (Thread $given) => $given->is($child));

    app(ThreadSandbox::class)->destroy($child);

    expect($child->fresh()->sandbox_container)->toBeNull();
});
