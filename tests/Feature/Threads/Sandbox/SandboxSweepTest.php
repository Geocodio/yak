<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\RunnerState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\ThreadSandboxSlotFreed;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\SandboxEviction;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\UnpushedCommits;
use App\Services\Threads\WipPreserver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Sleep::fake(syncWithCarbon: true);
    config(['yak.threads.pause_to_stop_minutes' => 30, 'yak.threads.stop_to_destroy_hours' => 72, 'yak.threads.wake_pause_grace_minutes' => 5, 'yak.threads.awake_cap' => 3, 'yak.threads.person_awake_cap' => 3, 'yak.threads.eviction_grace_minutes' => 10, 'yak.threads.pool_watermark_percent' => 80]);
});

function runSandboxSweep(): void
{
    test()->artisan('yak:thread-sandboxes')->assertSuccessful();
}

/** The real manager, reading no file of the host. */
function sweepWithIncus(): void
{
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (): ?string => null));
    config(['yak.threads.memory_floor_gb' => 0]);
}

function sweepProcessTimeout(): ProcessTimedOutException
{
    $process = new Symfony\Component\Process\Process(['x']);

    return new ProcessTimedOutException(new Symfony\Component\Process\Exception\ProcessTimedOutException($process, 1), new ProcessResult($process));
}

test('a sweep moves each sandbox on after its idle time and leaves the others', function () {
    $pausedLong = Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(31)]);
    $pausedShort = Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(29)]);
    $stoppedLong = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(73)]);
    $stoppedShort = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(71)]);
    $closed = Thread::factory()->closed()->stopped()->create(['last_activity_at' => now(), 'destroy_after_hours' => 168]);
    $longerRepo = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(100), 'destroy_after_hours' => 168]);
    $shorterRepo = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(30), 'destroy_after_hours' => 24]);
    $hugeDelay = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(200), 'destroy_after_hours' => 4000000000]);
    $running = ['sandbox_state' => ThreadSandboxState::Running, 'runner_state' => RunnerState::Idle];
    $wokenLong = Thread::factory()->create([...$running, 'sandbox_container' => 'c-stale', 'sandbox_state_changed_at' => now()->subMinutes(6), 'last_activity_at' => now()->subMinutes(6)]);
    $wokenShort = Thread::factory()->create([...$running, 'sandbox_container' => 'c-fresh', 'sandbox_state_changed_at' => now()->subMinute(), 'last_activity_at' => now()->subMinute()]);
    $busyPaused = Thread::factory()->paused()->create(['last_activity_at' => now()->subHours(2)]);
    $busyStopped = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(73)]);
    TaskRun::factory()->create(['thread_id' => $busyPaused->id, 'turn_state' => TurnState::Running]);
    TaskRun::factory()->create(['thread_id' => $busyStopped->id, 'turn_state' => TurnState::Running]);

    $justUsed = Thread::factory()->create([...$running, 'sandbox_container' => 'c-used', 'sandbox_state_changed_at' => now()->subMinutes(6), 'last_activity_at' => now()->subMinute()]);
    $justWoken = Thread::factory()->create([...$running, 'sandbox_container' => 'c-woken', 'sandbox_state_changed_at' => now()->subMinute(), 'last_activity_at' => now()->subMinutes(6)]);

    runSandboxSweep();

    $states = fn (Thread ...$threads): array => array_map(fn (Thread $thread): ThreadSandboxState => $thread->fresh()->sandbox_state, $threads);
    expect($states($pausedLong, $pausedShort))->toBe([ThreadSandboxState::Stopped, ThreadSandboxState::Paused])
        ->and($states($stoppedLong, $stoppedShort, $closed))->toBe([ThreadSandboxState::Destroyed, ThreadSandboxState::Stopped, ThreadSandboxState::Destroyed])
        ->and($states($longerRepo, $shorterRepo, $hugeDelay))->toBe([ThreadSandboxState::Stopped, ThreadSandboxState::Destroyed, ThreadSandboxState::Destroyed])
        ->and($states($wokenLong, $wokenShort))->toBe([ThreadSandboxState::Paused, ThreadSandboxState::Running])
        ->and($states($justUsed, $justWoken))->toBe([ThreadSandboxState::Running, ThreadSandboxState::Running])
        ->and($states($busyPaused, $busyStopped))->toBe([ThreadSandboxState::Paused, ThreadSandboxState::Stopped]);
});

test('a full disk destroys the oldest stopped sandboxes until it is under the limit, whatever their delay', function () {
    $manager = new class extends FakeSandboxManager
    {
        public function destroy(Thread $thread): void
        {
            parent::destroy($thread);
            $this->poolPercent -= 10;
        }
    };
    $manager->poolPercent = 95;
    app()->instance(SandboxManager::class, $manager);
    $newest = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(3)]);
    $oldest = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(30), 'destroy_after_hours' => 168]);
    $middle = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(10)]);

    runSandboxSweep();

    expect($oldest->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($middle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($newest->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('a full disk destroys nothing whose work cannot be pushed', function () {
    app(SandboxManager::class)->poolPercent = 95;
    $thread = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(3)]);
    $this->mock(WipPreserver::class)->shouldReceive('preserveAll')->once()->andThrow(new RuntimeException('push rejected'));

    runSandboxSweep();

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and(array_column(app(SandboxManager::class)->calls, 'operation'))->toBe(['start', 'stop']);
});

test('low memory stops the oldest paused sandbox first', function () {
    config(['yak.threads.pause_to_stop_minutes' => 600]);
    app(SandboxManager::class)->memoryBytes = 1024 ** 3;
    $newer = Thread::factory()->paused()->create(['last_activity_at' => now()->subHour()]);
    $older = Thread::factory()->paused()->create(['last_activity_at' => now()->subHours(2)]);

    runSandboxSweep();

    $stops = collect(app(SandboxManager::class)->calls)->where('operation', 'stop')->pluck('threadId')->all();
    expect($stops)->toBe([$older->id, $newer->id]);
});

test('a sweep gives the free place to the thread that waits longest', function () {
    Event::fake([ThreadSandboxSlotFreed::class]);
    foreach (['c-1', 'c-2'] as $container) {
        Thread::factory()->create(['sandbox_container' => $container, 'sandbox_state' => ThreadSandboxState::Running, 'runner_state' => RunnerState::Idle, 'last_activity_at' => now()]);
    }
    $waiting = ['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'last_activity_at' => now()];
    $second = Thread::factory()->stopped()->create([...$waiting, 'blocked_at' => now()->subMinutes(5)]);
    $first = Thread::factory()->stopped()->create([...$waiting, 'blocked_at' => now()->subMinutes(10)]);

    runSandboxSweep();

    Event::assertDispatchedTimes(ThreadSandboxSlotFreed::class, 1);
    Event::assertDispatched(ThreadSandboxSlotFreed::class, fn (ThreadSandboxSlotFreed $event): bool => $event->thread->id === $first->id);
    expect($first->fresh()->blocked_reason)->toBeNull()
        ->and($second->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox);
});

test('a research child is left to its parent when the sweep stops the shared sandbox', function () {
    $parent = Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(31)]);
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => $parent->sandbox_container, 'sandbox_state' => ThreadSandboxState::Paused, 'last_activity_at' => now()->subMinutes(31)]);

    runSandboxSweep();

    expect($parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($child->fresh()->sandbox_container)->toBe($parent->sandbox_container)
        ->and(json_encode(app(SandboxManager::class)->calls))->not->toContain('rm -rf');
});

test('a sweep records and logs the state that Incus reports when a row has drifted', function () {
    sweepWithIncus();
    $woken = Thread::factory()->paused()->create(['last_activity_at' => now()]);
    $gone = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running, 'last_activity_at' => now()]);
    $frozen = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running, 'last_activity_at' => now()]);
    $unknown = Thread::factory()->paused()->create(['last_activity_at' => now()]);
    $statuses = [
        $woken->sandbox_container => Process::result("Status: RUNNING\n"),
        $gone->sandbox_container => Process::result("Status: STOPPED\n"),
        $frozen->sandbox_container => Process::result("Status: FROZEN\n"),
        $unknown->sandbox_container => Process::result('', 'Error: timed out', 1),
    ];
    Process::fake(fn ($process) => is_array($process->command) && array_slice($process->command, 0, 2) === ['incus', 'info']
        ? $statuses[$process->command[2]]
        : Process::result("space used: \"0\"\ntotal space: \"100\"\n"));
    Log::spy();

    runSandboxSweep();

    Log::shouldHaveReceived('warning')->with('Thread sandbox state drifted from Incus', Mockery::on(fn (array $context): bool => $context['container'] === $woken->sandbox_container
        && $context['recorded'] === 'paused' && $context['incus'] === 'running'))->once();
    Log::shouldHaveReceived('warning')->with('Thread sandbox state drifted from Incus', Mockery::any())->times(3);
    expect($woken->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($gone->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($frozen->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($unknown->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

test('a sweep does not bring back a sandbox that was removed while it looked', function () {
    sweepWithIncus();
    $thread = Thread::factory()->paused()->create(['last_activity_at' => now()]);
    Process::fake(function ($process) use ($thread) {
        if (is_array($process->command) && array_slice($process->command, 0, 2) === ['incus', 'info']) {
            $thread->update(['sandbox_state' => ThreadSandboxState::Destroyed]);

            return Process::result("Status: STOPPED\n");
        }

        return Process::result("space used: \"0\"\ntotal space: \"100\"\n");
    });

    runSandboxSweep();

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

test('the sweep runs every minute without overlap', function () {
    $event = collect(app(Schedule::class)->events())->sole(fn ($event): bool => str_contains((string) $event->command, 'yak:thread-sandboxes'));

    expect($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});

test('one thread that fails to stop does not stop the sweep for the others', function () {
    Exceptions::fake();
    $broken = Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(40)]);
    $fine = Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(31)]);
    $this->mock(ThreadSandbox::class, function ($mock) use ($broken, $fine) {
        $mock->shouldReceive('stop')->once()->withArgs(fn (Thread $thread) => $thread->is($broken))->andThrow(new RuntimeException('stop failed'));
        $mock->shouldReceive('stop')->once()->withArgs(fn (Thread $thread) => $thread->is($fine));
    });

    runSandboxSweep();

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'stop failed');
});

test('the sweep pushes what is due, and leaves early, spent and busy threads flagged', function () {
    $pushedBranch = Mockery::mock(EnsurePushedBranch::class);
    $pushedBranch->shouldReceive('pushPrimaryIfBehind')->once()->andReturnTrue();
    app()->instance(EnsurePushedBranch::class, $pushedBranch);
    $flagged = ['last_activity_at' => now(), 'unpushed_commits_error' => 'push failed', 'unpushed_commits_attempts' => 1, 'unpushed_commits_at' => now()->subMinutes(10)];
    $due = Thread::factory()->paused()->create($flagged);
    $tooSoon = Thread::factory()->paused()->create([...$flagged, 'unpushed_commits_at' => now()->subMinute()]);
    $gaveUp = Thread::factory()->paused()->create([...$flagged, 'unpushed_commits_attempts' => UnpushedCommits::SWEEP_ATTEMPTS, 'unpushed_commits_at' => now()->subHour()]);
    $busy = Thread::factory()->paused()->create($flagged);
    TaskRun::factory()->create(['thread_id' => $busy->id, 'turn_state' => TurnState::Running]);
    Cache::put("open-pull-request:waits-for-push:{$due->id}", true);

    runSandboxSweep();

    expect($due->fresh()->unpushed_commits_error)->toBeNull()
        ->and($due->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and(Cache::has("open-pull-request:waits-for-push:{$due->id}"))->toBeFalse()
        ->and($tooSoon->fresh()->unpushed_commits_error)->toBe('push failed')
        ->and($gaveUp->fresh()->unpushed_commits_error)->toBe('push failed')
        ->and($busy->fresh()->unpushed_commits_error)->toBe('push failed');
});

test('a refused pause after one push does not stop the pushes of the threads after it', function () {
    Exceptions::fake();
    $pushedBranch = Mockery::mock(EnsurePushedBranch::class);
    $pushedBranch->shouldReceive('pushPrimaryIfBehind')->twice()->andReturnTrue();
    app()->instance(EnsurePushedBranch::class, $pushedBranch);
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('holdAwake', 'releaseHold');
    $sandbox->shouldReceive('ensureAwake')->andReturn(SandboxWake::ready());
    $sandbox->shouldReceive('pauseIfIdle')->twice()->andThrow(SandboxServerUnreachable::named('runner-1'));
    app()->instance(ThreadSandbox::class, $sandbox);
    $flagged = ['unpushed_commits_error' => 'push failed', 'unpushed_commits_attempts' => 1, 'unpushed_commits_at' => now()->subMinutes(10)];
    $threads = Thread::factory()->paused()->count(2)->create($flagged);

    app(UnpushedCommits::class)->retryDue();

    expect($threads->map(fn (Thread $thread): ?string => $thread->fresh()->unpushed_commits_error)->all())->toBe([null, null]);
});

test('a server that does not answer gets no command and holds up no other thread', function () {
    Exceptions::fake();
    sweepWithIncus();
    $away = Thread::factory()->paused()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $idle = Thread::factory()->paused()->create(['last_activity_at' => now()->subHours(2)]);
    Process::fake(fn () => Process::result("Status: FROZEN\nspace used: \"0\"\ntotal space: \"100\"\n"));

    runSandboxSweep();

    Process::assertNotRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'runner-1'));
    Exceptions::assertReported(SandboxServerUnreachable::class);
    expect($away->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('a runner whose lookup times out gets no further command and the main server is still swept', function () {
    Exceptions::fake();
    config(['yak.sandbox.servers' => 'runner-1']);
    reachableServer('runner-1');
    sweepWithIncus();
    Thread::factory()->count(2)->paused()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $idle = Thread::factory()->paused()->create(['last_activity_at' => now()->subHours(2)]);
    $sentToRunner = 0;
    Process::fake(function ($process) use (&$sentToRunner) {
        if (str_contains(implode(' ', (array) $process->command), 'runner-1')) {
            $sentToRunner++;

            throw sweepProcessTimeout();
        }

        return Process::result("Status: FROZEN\nspace used: \"0\"\ntotal space: \"100\"\n");
    });

    runSandboxSweep();

    // The lookup, and the question whether Incus still answers.
    expect($sentToRunner)->toBe(2)
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('a lookup on the main server that times out ends the sweep at once', function () {
    sweepWithIncus();
    Thread::factory()->count(2)->paused()->create(['last_activity_at' => now()->subHours(2)]);
    $sent = 0;
    Process::fake(function () use (&$sent) {
        $sent++;

        throw sweepProcessTimeout();
    });

    expect(fn () => test()->artisan('yak:thread-sandboxes')->run())->toThrow(ProcessTimedOutException::class)
        ->and($sent)->toBe(1);
});

test('low memory on a runner stops one sandbox there and none on the main server', function () {
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.memory_floor_gb' => 1, 'yak.threads.pause_to_stop_minutes' => 100000]);
    reachableServer('runner-1', ['memory_available' => 1]);
    $onLocal = Thread::factory()->paused()->create(['last_activity_at' => now()->subHour()]);
    $first = Thread::factory()->paused()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $second = Thread::factory()->paused()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHour()]);

    runSandboxSweep();

    expect($first->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($second->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($onLocal->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and(SandboxEviction::query()->pluck('server')->all())->toBe(['runner-1']);
});

test('a full disk on a runner destroys one sandbox there, going past one that is refused', function () {
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.stop_to_destroy_hours' => 100000]);
    reachableServer('runner-1', ['pool_used' => 90]);
    $onLocal = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(9)]);
    $oldest = Thread::factory()->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(3)]);
    $second = Thread::factory()->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $third = Thread::factory()->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHour()]);
    $this->mock(WipPreserver::class)->shouldReceive('preserveAll')
        ->andReturnUsing(fn (Thread $thread): bool => $thread->is($oldest) ? throw new RuntimeException('push rejected') : false);

    runSandboxSweep();

    expect($oldest->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($second->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($third->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($onLocal->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('after a slow sandbox the disk step leaves a runner only when Incus does not answer there', function (bool $incusAnswers, int $expected) {
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.stop_to_destroy_hours' => 100000]);
    reachableServer('runner-1', ['pool_used' => 90]);
    Thread::factory()->count(3)->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(3)]);
    Process::fake(fn () => $incusAnswers ? Process::result('{}') : throw sweepProcessTimeout());
    $tried = 0;
    $this->mock(WipPreserver::class)->shouldReceive('preserveAll')->andReturnUsing(function () use (&$tried): bool {
        $tried++;
        $this->travel(600)->seconds();

        throw new RuntimeException('no answer');
    });

    runSandboxSweep();

    expect($tried)->toBe($expected);
})->with([
    'Incus hangs' => [false, 1],
    'one sandbox is slow' => [true, 3],
]);

test('a full disk on the main server destroys no sandbox on a runner', function () {
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.stop_to_destroy_hours' => 100000]);
    reachableServer('runner-1');
    app(SandboxManager::class)->poolPercent = 95.0;
    $onRunner = Thread::factory()->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $onLocal = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHour()]);

    runSandboxSweep();

    expect($onLocal->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($onRunner->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('a runner that goes silent while a failed push is retried holds up nothing else', function () {
    Exceptions::fake();
    sweepWithIncus();
    reachableServer('runner-1');
    $flagged = ['unpushed_commits_error' => 'push failed', 'unpushed_commits_attempts' => 1, 'unpushed_commits_at' => now()->subMinutes(10)];
    Thread::factory()->paused()->create([...$flagged, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $next = Thread::factory()->paused()->create([...$flagged, 'last_activity_at' => now()]);
    $idle = Thread::factory()->paused()->create(['last_activity_at' => now()->subHours(2)]);
    $this->mock(EnsurePushedBranch::class)->shouldReceive('pushPrimaryIfBehind')->twice()->andReturnUsing(function (Thread $thread): bool {
        if ($thread->sandboxServer() === 'runner-1') {
            app('test.reachable-servers')->offsetUnset('broker:host@runner-1');

            throw new RuntimeException('connection lost');
        }

        return true;
    });
    Process::fake(fn ($process) => Process::result(str_contains(implode(' ', (array) $process->command), 'runner-1')
        ? "Status: RUNNING\n"
        : "Status: FROZEN\nspace used: \"0\"\ntotal space: \"100\"\n"));

    runSandboxSweep();

    expect($next->fresh()->unpushed_commits_error)->toBeNull()
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('the sweep does not bring back a sandbox that was deleted while Incus answered', function () {
    sweepWithIncus();
    $thread = Thread::factory()->paused()->create(['last_activity_at' => now()]);
    Process::fake(function ($process) use ($thread) {
        if (is_array($process->command) && array_slice($process->command, 0, 2) === ['incus', 'info']) {
            Thread::query()->whereKey($thread->id)->update(['sandbox_state' => ThreadSandboxState::Destroyed]);

            return Process::result("Status: RUNNING\n");
        }

        return Process::result("space used: \"0\"\ntotal space: \"100\"\n");
    });

    runSandboxSweep();

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});
