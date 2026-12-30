<?php

use App\Channels\GitHub\AppService;
use App\Enums\EvictionReason;
use App\Enums\SandboxWarmupState;
use App\Enums\ThreadSandboxState;
use App\Jobs\Threads\DeleteWarmSandboxJob;
use App\Models\Repository;
use App\Models\SandboxWarmup;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\WarmSandboxes;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

function containerHost(string $availableKilobytes = '67108864'): void
{
    $meminfo = "MemTotal:       134217728 kB\nMemAvailable:   {$availableKilobytes} kB\n";
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (string $path): ?string => $path === '/proc/meminfo' ? $meminfo : null));
}

/** Every command that ran so far, one per line, in order. */
function containerCommands(): string
{
    $commands = [];
    Process::assertDidntRun(function (PendingProcess $process) use (&$commands): bool {
        $commands[] = implode(' ', (array) $process->command);

        return false;
    });

    return implode("\n", $commands);
}

beforeEach(function () {
    Sleep::fake(syncWithCarbon: true);
    config(['yak.sandbox.warm_while_typing' => true, 'yak.threads.awake_cap' => 8, 'yak.threads.memory_floor_gb' => 8, 'yak.channels.github.installation_id' => 0]);
    containerHost();
    Queue::fake();
    $this->person = User::factory()->create();
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
    $this->warm = fn (array $attributes = []): SandboxWarmup => SandboxWarmup::factory()->create(['user_id' => $this->person->id, 'repository_id' => $this->repository->id, 'template_source' => 'yak-tpl-widgets/v3', ...$attributes]);
    $this->claimed = function (array $attributes = []): array {
        $thread = Thread::factory()->create(['repo' => 'acme/widgets', 'sandbox_state' => ThreadSandboxState::None]);

        return [$thread, ($this->warm)(['thread_id' => $thread->id, ...$attributes])];
    };
});

test('a warm-up copies the template, starts it and fetches with a read token that is only on stdin', function () {
    config(['yak.channels.github.installation_id' => 42]);
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('getScopedInstallationToken')->once()->with(42, ['widgets'], ['contents' => 'read', 'metadata' => 'read'])->andReturn('ghs_readonly');
    $github->shouldReceive('revokeInstallationToken')->once()->with('ghs_readonly');
    app()->instance(AppService::class, $github);
    Process::fake();
    $warmup = ($this->warm)(['state' => SandboxWarmupState::Starting, 'template_source' => null]);

    app(WarmSandboxes::class)->prepare($warmup->id);

    expect($warmup->fresh()->state)->toBe(SandboxWarmupState::Ready)
        ->and($warmup->fresh()->template_source)->toBe('yak-tpl-widgets/v3')
        ->and(containerCommands())->toContain("incus copy yak-tpl-widgets/v3 {$warmup->container}")
        ->toContain("incus start {$warmup->container}")
        ->toContain('ssh-keygen -A')
        ->not->toContain('ghs_readonly')
        ->not->toContain('mcp-config.json')
        ->not->toContain('.yak-thread.env')
        ->not->toContain('git-token');
    Process::assertRan(fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'fetch --quiet origin "$1" sh main') && $process->input === "ghs_readonly\n");
});

test('a public repository loses the shared credentials before it starts and fetches without a token', function () {
    config(['yak.channels.github.installation_id' => 42]);
    $github = Mockery::mock(AppService::class);
    $github->shouldNotReceive('getScopedInstallationToken');
    app()->instance(AppService::class, $github);
    Process::fake();
    $warmup = ($this->warm)(['state' => SandboxWarmupState::Starting, 'is_limited' => true]);

    app(WarmSandboxes::class)->prepare($warmup->id);

    $commands = containerCommands();
    expect($warmup->fresh()->state)->toBe(SandboxWarmupState::Ready)
        ->and($commands)->toContain("incus file delete {$warmup->container}/home/yak/mcp-config.json")
        ->and(strpos($commands, "incus file delete {$warmup->container}/home/yak/mcp-config.json"))->toBeLessThan(strpos($commands, "incus start {$warmup->container}"));
});

test('a failed start marks the warm-up failed and deletes the container', function () {
    Process::fake(['*incus*start*' => Process::result('', 'boom', 1), '*' => Process::result()]);
    $warmup = ($this->warm)(['state' => SandboxWarmupState::Starting]);

    app(WarmSandboxes::class)->prepare($warmup->id);

    expect($warmup->fresh()->state)->toBe(SandboxWarmupState::Failed)
        ->and(containerCommands())->toContain("incus delete {$warmup->container} --force")->not->toContain('fetch --quiet');
});

test('a warm-up released while its container was being made deletes the container', function () {
    $warmup = ($this->warm)(['state' => SandboxWarmupState::Starting]);
    Process::fake(['*incus*start*' => function () {
        app(WarmSandboxes::class)->release($this->person, 'tab-1');

        return Process::result();
    }, '*' => Process::result()]);

    app(WarmSandboxes::class)->prepare($warmup->id);

    expect(SandboxWarmup::query()->count())->toBe(0)
        ->and(containerCommands())->toContain("incus delete {$warmup->container} --force")->not->toContain('fetch --quiet');
});

test('the thread takes its warm container and the first turn records that it did', function () {
    Process::fake();
    [$thread, $warmup] = ($this->claimed)();

    expect(app(WarmSandboxes::class)->adopt($thread))->toBeTrue()
        ->and($thread->fresh()->sandbox_container)->toBe($warmup->container)
        ->and($warmup->fresh()->state)->toBe(SandboxWarmupState::Adopted)
        ->and(containerCommands())->toContain('cat > ~/.yak-thread.env')->not->toContain('incus copy');

    $run = TaskRun::factory()->create();
    app(WarmSandboxes::class)->recordAdoption($thread, $run);

    expect($run->fresh()->warm_sandbox_adopted)->toBeTrue()
        ->and(SandboxWarmup::query()->count())->toBe(0);
});

test('a thread sent before its sandbox is ready waits for it', function () {
    Process::fake();
    [$thread, $warmup] = ($this->claimed)(['state' => SandboxWarmupState::Starting]);
    Sleep::whenFakingSleep(fn () => $warmup->update(['state' => SandboxWarmupState::Ready]));

    expect(app(WarmSandboxes::class)->adopt($thread))->toBeTrue()
        ->and($thread->fresh()->sandbox_container)->toBe($warmup->container);
    Sleep::assertSleptTimes(1);
});

test('a warm sandbox the thread cannot use is deleted and the thread makes its own', function (Closure $change) {
    Process::fake();
    [$thread, $warmup] = ($this->claimed)();
    $change($warmup, $this->repository);

    expect(app(WarmSandboxes::class)->adopt($thread))->toBeFalse()
        ->and($thread->fresh()->sandbox_container)->toBeNull()
        ->and(SandboxWarmup::query()->count())->toBe(0);
    Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $warmup->container);
})->with([
    'its repository stopped being active' => [fn (SandboxWarmup $warmup, Repository $repository) => $repository->update(['is_active' => false])],
    'it was warmed for another repository' => [fn (SandboxWarmup $warmup) => $warmup->update(['repository_id' => Repository::factory()->create(['sandbox_snapshot' => 'yak-tpl-widgets/v3'])->id])],
    'the template changed' => [fn (SandboxWarmup $warmup, Repository $repository) => $repository->update(['sandbox_snapshot' => 'yak-tpl-widgets/v4'])],
    'it was warmed under other public repo limits' => [fn (SandboxWarmup $warmup) => $warmup->update(['is_limited' => true])],
    'the warm-up failed' => [fn (SandboxWarmup $warmup) => $warmup->update(['state' => SandboxWarmupState::Failed])],
    'it is still starting after 45 seconds' => [fn (SandboxWarmup $warmup) => $warmup->update(['state' => SandboxWarmupState::Starting])],
]);

test('a failure while adopting gives the container up', function () {
    Process::fake();
    [$thread, $warmup] = ($this->claimed)();
    $incus = Mockery::mock(IncusThreadSandboxManager::class)->makePartial();
    $incus->shouldReceive('adoptWarm')->andReturnUsing(function (Thread $given, string $container): never {
        $given->update(['sandbox_container' => $container]);

        throw new RuntimeException('incus went away');
    });
    app()->instance(SandboxManager::class, $incus);

    expect(app(WarmSandboxes::class)->adopt($thread))->toBeFalse()
        ->and($thread->fresh()->sandbox_container)->toBeNull()
        ->and(SandboxWarmup::query()->count())->toBe(0);
    Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job) => $job->container === $warmup->container);
});

test('the restore of a new thread adopts the warm container and creates none', function () {
    Process::fake();
    [$thread, $warmup] = ($this->claimed)();

    expect(app(SandboxRestorer::class)->restore($thread))->toBeTrue()
        ->and($thread->fresh()->sandbox_container)->toBe($warmup->container)
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(containerCommands())->not->toContain('incus copy')
        ->not->toContain("incus start {$warmup->container}");
});

test('a thread that needs memory deletes a warm sandbox first, and never a claimed one', function () {
    Process::fake();
    containerHost('1024');
    [, $claimed] = ($this->claimed)();
    $warmup = ($this->warm)();
    $thread = Thread::factory()->create(['repo' => 'acme/widgets']);

    expect(app(SandboxCapacity::class)->needsEviction($thread))->toBe(EvictionReason::MemoryFloor);
    app(ThreadSandbox::class)->takePlace($thread);

    expect(SandboxWarmup::query()->pluck('id')->all())->toBe([$claimed->id])
        ->and(containerCommands())->toContain("incus delete {$warmup->container} --force")
        ->and(app(WarmSandboxes::class)->evictOne())->toBeFalse()
        ->and($claimed->fresh())->not->toBeNull();
});

test('a warm-up that is ready already is not made again', function () {
    Process::fake();

    app(WarmSandboxes::class)->prepare(($this->warm)()->id);

    Process::assertNothingRan();
});
