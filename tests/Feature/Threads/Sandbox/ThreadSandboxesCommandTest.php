<?php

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
use Illuminate\Support\Str;

function sweep(): void
{
    test()->artisan('yak:thread-sandboxes')->assertSuccessful();
}

function sweepOperations(): array
{
    return array_column(app(SandboxManager::class)->calls, 'operation');
}

beforeEach(function () {
    Sleep::fake();
    config(['yak.threads.pause_to_stop_minutes' => 30, 'yak.threads.stop_to_destroy_hours' => 72, 'yak.threads.awake_cap' => 3, 'yak.threads.person_awake_cap' => 3, 'yak.threads.eviction_grace_minutes' => 10, 'yak.threads.pool_watermark_percent' => 80]);
});

test('paused sandboxes stop after the idle window', function () {
    $idle = Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(31)]);
    $recent = Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(5)]);

    sweep();

    expect($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($recent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

test('stopped sandboxes of closed threads are destroyed', function () {
    $closed = Thread::factory()->closed()->stopped()->create(['last_activity_at' => now()]);
    $open = Thread::factory()->stopped()->create(['last_activity_at' => now()]);

    sweep();

    expect($closed->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($open->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

it('clamps an oversized stored delay in the sweep', function () {
    $thread = Thread::factory()->stopped()->create(['destroy_after_hours' => 4000000000, 'last_activity_at' => now()->subHours(200)]);

    sweep();

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

test('stopped sandboxes destroy after 72 hours', function () {
    $old = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(73)]);
    $young = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(71)]);

    sweep();

    expect($old->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($young->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('watermark destroys oldest stopped first and stops at the boundary', function () {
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
    $oldest = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(30)]);
    $middle = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(10)]);
    $third = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(5)]);

    sweep();

    // 95 -> 85 -> 75: two destroys, oldest first.
    expect($oldest->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($middle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($third->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($newest->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('watermark never destroys when the wip push fails', function () {
    app(SandboxManager::class)->poolPercent = 95;
    $thread = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(3)]);
    $this->mock(WipPreserver::class)->shouldReceive('preserveAll')->andThrow(new RuntimeException('push rejected'));

    sweep();

    expect(sweepOperations())->not->toContain('destroy')
        ->and($thread->fresh()->sandbox_state)->not->toBe(ThreadSandboxState::Destroyed);
});

test('ram floor stops the oldest paused first', function () {
    config(['yak.threads.pause_to_stop_minutes' => 600]);
    app(SandboxManager::class)->memoryBytes = 1024 ** 3;
    $newer = Thread::factory()->paused()->create(['last_activity_at' => now()->subHour()]);
    $older = Thread::factory()->paused()->create(['last_activity_at' => now()->subHours(2)]);

    sweep();

    $stops = collect(app(SandboxManager::class)->calls)->where('operation', 'stop')->pluck('threadId')->all();
    expect($stops[0])->toBe($older->id)
        ->and($older->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('waiting threads are released one per free slot oldest first', function () {
    Event::fake([ThreadSandboxSlotFreed::class]);
    Thread::factory()->create(['sandbox_container' => 'c-1', 'sandbox_state' => ThreadSandboxState::Running, 'runner_state' => RunnerState::Idle, 'last_activity_at' => now()]);
    Thread::factory()->create(['sandbox_container' => 'c-2', 'sandbox_state' => ThreadSandboxState::Running, 'runner_state' => RunnerState::Idle, 'last_activity_at' => now()]);

    $second = Thread::factory()->stopped()->create(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinutes(5), 'last_activity_at' => now()]);
    $first = Thread::factory()->stopped()->create(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinutes(10), 'last_activity_at' => now()]);

    sweep();

    Event::assertDispatchedTimes(ThreadSandboxSlotFreed::class, 1);
    Event::assertDispatched(ThreadSandboxSlotFreed::class, fn (ThreadSandboxSlotFreed $event): bool => $event->thread->id === $first->id);
    expect($first->fresh()->blocked_reason)->toBeNull()
        ->and($second->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForSandbox);
});

test('busy sandboxes of open threads are never touched', function () {
    $paused = Thread::factory()->paused()->create(['last_activity_at' => now()->subHours(2)]);
    TaskRun::factory()->create(['thread_id' => $paused->id, 'turn_state' => TurnState::Running]);
    $stopped = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHours(73)]);
    TaskRun::factory()->create(['thread_id' => $stopped->id, 'turn_state' => TurnState::Running]);

    sweep();

    expect(sweepOperations())->toBe([])
        ->and($paused->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($stopped->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('an awake sandbox with no turn and no activity is paused after the grace', function () {
    config(['yak.threads.wake_pause_grace_minutes' => 5]);
    $stale = Thread::factory()->create(['sandbox_container' => 'c-stale', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_state_changed_at' => now()->subMinutes(6), 'last_activity_at' => now()->subMinutes(6), 'runner_state' => RunnerState::Idle]);
    $fresh = Thread::factory()->create(['sandbox_container' => 'c-fresh', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_state_changed_at' => now()->subMinute(), 'last_activity_at' => now()->subMinute(), 'runner_state' => RunnerState::Idle]);

    sweep();

    expect($stale->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($fresh->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});

test('the sweep records the state incus reports when the row has drifted', function () {
    $woken = Thread::factory()->paused()->create(['last_activity_at' => now()]);
    $gone = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running, 'last_activity_at' => now()]);
    $frozen = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running, 'last_activity_at' => now()]);
    $unknown = Thread::factory()->paused()->create(['last_activity_at' => now()]);
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (): ?string => null));
    config(['yak.threads.memory_floor_gb' => 0]);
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

    sweep();

    Log::shouldHaveReceived('warning')->with('Thread sandbox state drifted from Incus', Mockery::on(fn (array $context): bool => $context['container'] === $woken->sandbox_container
        && $context['recorded'] === 'paused' && $context['incus'] === 'running'))->once();
    Log::shouldHaveReceived('warning')->with('Thread sandbox state drifted from Incus', Mockery::any())->times(3);
    expect($woken->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and($gone->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($frozen->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($unknown->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

test('scheduled every minute without overlap', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => Str::contains($event->command, 'yak:thread-sandboxes'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});

test('a research child is left alone when its parent sandbox is stopped by the sweep', function () {
    $parent = Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(31)]);
    $child = Thread::factory()->child($parent)->create([
        'kind' => ThreadKind::Research,
        'name' => 'scan',
        'sandbox_container' => $parent->sandbox_container,
        'sandbox_state' => ThreadSandboxState::Paused,
        'last_activity_at' => now()->subMinutes(31),
    ]);

    sweep();

    expect($parent->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($child->fresh()->sandbox_container)->toBe($parent->sandbox_container)
        ->and(collect(app(SandboxManager::class)->calls)->contains(fn (array $call): bool => $call['operation'] === 'exec' && str_contains(implode(' ', $call['arguments']['command']), 'rm -rf')))->toBeFalse();
});

it('keeps an idle stopped thread whose repo asks for a longer destroy delay', function () {
    $longer = Thread::factory()->stopped()->create(['last_activity_at' => now(), 'destroy_after_hours' => 168]);
    $default = Thread::factory()->stopped()->create(['last_activity_at' => now()]);

    $this->travel(100)->hours();
    sweep();

    expect($longer->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($default->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

it('destroys a thread past its shorter per-repo delay', function () {
    $shorter = Thread::factory()->stopped()->create(['last_activity_at' => now(), 'destroy_after_hours' => 24]);
    $default = Thread::factory()->stopped()->create(['last_activity_at' => now()]);

    $this->travel(30)->hours();
    sweep();

    expect($shorter->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($default->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

it('still destroys a closed thread immediately regardless of the delay', function () {
    $closed = Thread::factory()->closed()->stopped()->create(['last_activity_at' => now(), 'destroy_after_hours' => 168]);

    sweep();

    expect($closed->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

it('ignores the per-repo destroy delay when the pool is over the watermark', function () {
    $manager = new class extends FakeSandboxManager
    {
        public function destroy(Thread $thread): void
        {
            parent::destroy($thread);
            $this->poolPercent -= 20;
        }
    };
    $manager->poolPercent = 95;
    app()->instance(SandboxManager::class, $manager);

    $older = Thread::factory()->stopped()->create(['destroy_after_hours' => 168, 'last_activity_at' => now()->subHour()]);
    $younger = Thread::factory()->stopped()->create(['destroy_after_hours' => 168, 'last_activity_at' => now()]);

    sweep();

    // 95 -> 75: one destroy despite the 168 hour delay, then the pool is under the watermark.
    expect($older->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($younger->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('one thread failing to stop does not stop the sweep for the others', function () {
    $broken = Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(40)]);
    $fine = Thread::factory()->paused()->create(['last_activity_at' => now()->subMinutes(31)]);

    $this->mock(ThreadSandbox::class, function ($mock) use ($broken, $fine) {
        $mock->shouldReceive('stop')->once()->withArgs(fn ($thread) => $thread->is($broken))->andThrow(new RuntimeException('stop failed'));
        $mock->shouldReceive('stop')->once()->withArgs(fn ($thread) => $thread->is($fine));
        $mock->shouldReceive('pauseIfIdle')->zeroOrMoreTimes();
        $mock->shouldReceive('destroy')->zeroOrMoreTimes();
    });

    sweep();
});

test('the sweep retries a failed push, clears the flag on success and stops at the attempt cap', function () {
    $pushedBranch = Mockery::mock(EnsurePushedBranch::class);
    $pushedBranch->shouldReceive('pushPrimaryIfBehind')->once()->andReturn(true);
    app()->instance(EnsurePushedBranch::class, $pushedBranch);
    $due = Thread::factory()->paused()->create(['last_activity_at' => now(), 'unpushed_commits_error' => 'push failed', 'unpushed_commits_attempts' => 1, 'unpushed_commits_at' => now()->subMinutes(10)]);
    $tooSoon = Thread::factory()->paused()->create(['last_activity_at' => now(), 'unpushed_commits_error' => 'push failed', 'unpushed_commits_attempts' => 1, 'unpushed_commits_at' => now()->subMinute()]);
    $gaveUp = Thread::factory()->paused()->create(['last_activity_at' => now(), 'unpushed_commits_error' => 'push failed', 'unpushed_commits_attempts' => UnpushedCommits::SWEEP_ATTEMPTS, 'unpushed_commits_at' => now()->subHour()]);

    sweep();

    expect($due->fresh()->unpushed_commits_error)->toBeNull()
        ->and($due->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($tooSoon->fresh()->unpushed_commits_error)->toBe('push failed')
        ->and($gaveUp->fresh()->unpushed_commits_error)->toBe('push failed');
});

test('the sweep leaves a thread with a turn in progress alone and opens the pull request a failed push held back', function () {
    $pushedBranch = Mockery::mock(EnsurePushedBranch::class);
    $pushedBranch->shouldReceive('pushPrimaryIfBehind')->once()->andReturn(true);
    app()->instance(EnsurePushedBranch::class, $pushedBranch);
    $flagged = ['last_activity_at' => now(), 'unpushed_commits_error' => 'push failed', 'unpushed_commits_attempts' => 1, 'unpushed_commits_at' => now()->subMinutes(10)];
    $busy = Thread::factory()->paused()->create($flagged);
    TaskRun::factory()->create(['thread_id' => $busy->id, 'turn_state' => TurnState::Running]);
    $held = Thread::factory()->paused()->create($flagged);
    Cache::put("open-pull-request:waits-for-push:{$held->id}", true);

    sweep();

    expect($busy->fresh()->unpushed_commits_error)->toBe('push failed')
        ->and($held->fresh()->unpushed_commits_error)->toBeNull()
        ->and(Cache::has("open-pull-request:waits-for-push:{$held->id}"))->toBeFalse();
});

test('a server that does not answer holds up no other thread of the sweep', function () {
    Exceptions::fake();
    config(['yak.threads.memory_floor_gb' => 0]);
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (): ?string => null));
    $away = Thread::factory()->paused()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $idle = Thread::factory()->paused()->create(['last_activity_at' => now()->subHours(2)]);
    Process::fake(fn ($process) => str_contains(implode(' ', (array) $process->command), 'runner-1')
        ? Process::result('', 'unexpected command on runner-1', 1)
        : Process::result("Status: FROZEN\nspace used: \"0\"\ntotal space: \"100\"\n"));

    sweep();

    Process::assertNotRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'runner-1'));
    Exceptions::assertReported(SandboxServerUnreachable::class);
    expect($away->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('the memory step stops one paused sandbox on a runner that is low on memory, and none on the main server', function () {
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.memory_floor_gb' => 1, 'yak.threads.eviction_grace_minutes' => 10, 'yak.threads.pause_to_stop_minutes' => 100000]);
    reachableServer('runner-1', ['memory_available' => 1]);
    $onLocal = Thread::factory()->paused()->create(['last_activity_at' => now()->subHour()]);
    $first = Thread::factory()->paused()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $second = Thread::factory()->paused()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHour()]);

    sweep();

    expect($first->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($second->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and($onLocal->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and(SandboxEviction::query()->pluck('server')->all())->toBe(['runner-1']);
});

test('the disk step destroys one stopped sandbox on a runner whose pool is over the limit', function () {
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.pool_watermark_percent' => 80, 'yak.threads.stop_to_destroy_hours' => 100000]);
    reachableServer('runner-1', ['pool_used' => 90]);
    $first = Thread::factory()->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $second = Thread::factory()->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHour()]);

    sweep();

    expect($first->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($second->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('the disk step of a runner goes past a sandbox that is refused and destroys the next one only', function () {
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.pool_watermark_percent' => 80, 'yak.threads.stop_to_destroy_hours' => 100000]);
    reachableServer('runner-1', ['pool_used' => 90]);
    $oldest = Thread::factory()->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(3)]);
    $second = Thread::factory()->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $third = Thread::factory()->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHour()]);
    $this->mock(WipPreserver::class)->shouldReceive('preserveAll')
        ->andReturnUsing(fn (Thread $thread): bool => $thread->is($oldest) ? throw new RuntimeException('push rejected') : false);

    sweep();

    expect($oldest->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
        ->and($second->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($third->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

function incusTimeout(): ProcessTimedOutException
{
    return new ProcessTimedOutException(
        new Symfony\Component\Process\Exception\ProcessTimedOutException(new Symfony\Component\Process\Process(['x']), 1),
        new ProcessResult(new Symfony\Component\Process\Process(['x'])),
    );
}

test('a runner that goes silent while a failed push is retried holds up nothing else', function () {
    Exceptions::fake();
    config(['yak.threads.memory_floor_gb' => 0]);
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (): ?string => null));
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

    sweep();

    expect($next->fresh()->unpushed_commits_error)->toBeNull()
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('the sweep does not bring back a sandbox that was deleted while Incus answered', function () {
    config(['yak.threads.memory_floor_gb' => 0]);
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (): ?string => null));
    $thread = Thread::factory()->paused()->create(['last_activity_at' => now()]);
    Process::fake(function ($process) use ($thread) {
        if (is_array($process->command) && array_slice($process->command, 0, 2) === ['incus', 'info']) {
            Thread::query()->whereKey($thread->id)->update(['sandbox_state' => ThreadSandboxState::Destroyed]);

            return Process::result("Status: RUNNING\n");
        }

        return Process::result("space used: \"0\"\ntotal space: \"100\"\n");
    });

    sweep();

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed);
});

test('a server whose lookup times out gets no second command and does not hold up the others', function () {
    Exceptions::fake();
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.memory_floor_gb' => 0]);
    reachableServer('runner-1');
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (): ?string => null));
    Thread::factory()->count(2)->paused()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $idle = Thread::factory()->paused()->create(['last_activity_at' => now()->subHours(2)]);
    $sentToRunner = 0;
    Process::fake(function ($process) use (&$sentToRunner) {
        if (str_contains(implode(' ', (array) $process->command), 'runner-1')) {
            $sentToRunner++;

            throw incusTimeout();
        }

        return Process::result("Status: FROZEN\nspace used: \"0\"\ntotal space: \"100\"\n");
    });

    sweep();

    // The lookup, and the question whether Incus still answers.
    expect($sentToRunner)->toBe(2)
        ->and($idle->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

test('a lookup on the main server that times out ends the sweep at once', function () {
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (): ?string => null));
    Thread::factory()->count(3)->paused()->create(['last_activity_at' => now()->subHours(2)]);
    $sent = 0;
    Process::fake(function () use (&$sent) {
        $sent++;

        throw incusTimeout();
    });

    expect(fn () => test()->artisan('yak:thread-sandboxes')->run())->toThrow(ProcessTimedOutException::class)
        ->and($sent)->toBe(1);
});

test('the disk step leaves a runner after a slow sandbox only when Incus does not answer there', function (bool $incusAnswers, int $expected) {
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.pool_watermark_percent' => 80, 'yak.threads.stop_to_destroy_hours' => 100000]);
    reachableServer('runner-1', ['pool_used' => 90]);
    Thread::factory()->count(3)->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(3)]);
    Process::fake(fn () => $incusAnswers ? Process::result('{}') : throw incusTimeout());
    $tried = 0;
    $this->mock(WipPreserver::class)->shouldReceive('preserveAll')->andReturnUsing(function () use (&$tried): bool {
        $tried++;
        $this->travel(600)->seconds();

        throw new RuntimeException('no answer');
    });

    sweep();

    expect($tried)->toBe($expected);
})->with([
    'Incus hangs' => [false, 1],
    'one sandbox is slow' => [true, 3],
]);

test('a full disk on the main server destroys no sandbox on a runner', function () {
    config(['yak.sandbox.servers' => 'runner-1', 'yak.threads.pool_watermark_percent' => 80, 'yak.threads.stop_to_destroy_hours' => 100000]);
    reachableServer('runner-1');
    app(SandboxManager::class)->poolPercent = 95.0;
    $onRunner = Thread::factory()->stopped()->create(['sandbox_host' => 'runner-1', 'last_activity_at' => now()->subHours(2)]);
    $onLocal = Thread::factory()->stopped()->create(['last_activity_at' => now()->subHour()]);

    sweep();

    expect($onLocal->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($onRunner->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});
