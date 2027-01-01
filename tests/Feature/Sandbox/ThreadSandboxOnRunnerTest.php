<?php

use App\Enums\GitHubVisibility;
use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\RunnerState;
use App\Enums\SandboxWarmupState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxNotCreated;
use App\Jobs\Sandboxes\DeleteUnnamedSandboxJob;
use App\Jobs\Threads\DeleteWarmSandboxJob;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\SandboxWarmup;
use App\Models\Thread;
use App\Models\ThreadRestoreStep;
use App\Models\User;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\LostServers;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\SandboxRestorer;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\WarmSandboxes;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;
use Illuminate\Process\ProcessResult as FakedResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\FakeSessionFileSync;

const RUNNER_GB = 1024 ** 3;

beforeEach(function (): void {
    Queue::fake();
    Sleep::fake(syncWithCarbon: true);
    $this->freezeSecond();
    config()->set([
        'yak.sandbox.warm_while_typing' => true,
        'yak.threads.awake_cap' => 4,
        'yak.threads.person_awake_cap' => 4,
        'yak.threads.memory_floor_gb' => 8,
        'yak.threads.pool_watermark_percent' => 80,
        'yak.mcp_config_path' => null,
        // Below the age at which the reading of a runner is too old.
        'yak.sandbox.ready_timeout_seconds' => 2,
    ]);
    // A main server that is fuller than an empty runner.
    $files = ['/proc/meminfo' => "MemTotal: 67108864 kB\nMemAvailable: 16777216 kB\n", '/proc/loadavg' => '0.5 0.5 0.5', '/proc/cpuinfo' => "processor : 0\n"];
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (string $path): ?string => $files[$path] ?? null));
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->repository = Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/ready-v3', 'github_visibility' => GitHubVisibility::Private]);
    $this->commands = [];
    startRunner('runner-1');
    incusAnswers();
});

/** The container of the copy, which has the same name on each runner. */
function copyName(string $version = '3'): string
{
    return TemplateCopies::containerName('yak-tpl-widgets', $version, test()->repository->id);
}

/** A runner that takes threads, answers and holds the current copy of the repository. */
function startRunner(string $name, array $attributes = []): SandboxServer
{
    threadServerAnswers($name);
    SandboxTemplateCopy::factory()->ready()->create(['server' => $name, 'repository_id' => test()->repository->id, 'source' => 'yak-tpl-widgets/ready-v3', 'container' => copyName()]);

    return SandboxServer::factory()->create(['name' => $name, 'accepts_threads' => true, ...$attributes]);
}

function threadServerAnswers(string $name, int $availableGb = 60): void
{
    reachableServer($name, ['memory_total' => 64 * RUNNER_GB, 'memory_available' => $availableGb * RUNNER_GB, 'load1' => 0.1, 'cpu_threads' => 8]);
}

/**
 * Records every command. The first part of a command that matches a key gives its answer; everything else succeeds.
 *
 * @param  array<string, Closure(PendingProcess): ?ProcessResult>  $answers
 */
function incusAnswers(array $answers = []): void
{
    Process::swap(new Factory);
    Process::fake(function (PendingProcess $process) use ($answers) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;
        test()->commands = [...test()->commands, $command];

        foreach ($answers as $part => $answer) {
            if (str_contains($command, $part) && ($result = $answer($process)) !== null) {
                return $result;
            }
        }

        return Process::result();
    });
}

function hangsForever(): Closure
{
    return fn (PendingProcess $process) => throw new ProcessTimedOutException(
        new SymfonyTimedOut(SymfonyProcess::fromShellCommandline('incus'), SymfonyTimedOut::TYPE_GENERAL),
        new FakedResult(SymfonyProcess::fromShellCommandline('incus')),
    );
}

function failsWith(string $error = 'Error: boom'): Closure
{
    return fn () => Process::result(errorOutput: $error, exitCode: 1);
}

function sandboxThread(array $attributes = []): Thread
{
    return Thread::factory()->create(['repo' => 'widgets', 'branch' => 'yak/work', 'runner_state' => RunnerState::None, ...$attributes])->refresh();
}

function warmupOn(?string $server, array $attributes = []): SandboxWarmup
{
    return SandboxWarmup::factory()->create(['repository_id' => test()->repository->id, 'sandbox_host' => $server, 'template_source' => $server === null ? 'yak-tpl-widgets/ready-v3' : "{$server}:" . copyName() . '/ready', ...$attributes]);
}

/** @return list<string> the commands with the text in them */
function commandsWith(string $part): array
{
    return array_values(array_filter(test()->commands, fn (string $command): bool => str_contains($command, $part)));
}

describe('the first sandbox of a thread', function (): void {
    test('it is a clone of the copy on the runner, ready before it starts', function (): void {
        $thread = sandboxThread();
        $named = null;
        incusAnswers(['incus copy' => function () use ($thread, &$named) {
            $named = $thread->fresh()->only('sandbox_container', 'sandbox_host');

            return null;
        }]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and($named)->toBe(['sandbox_container' => "yak-thread-{$thread->id}", 'sandbox_host' => 'runner-1'])
            ->and($thread->fresh()->only('sandbox_container', 'sandbox_host', 'place_taken_at'))->toBe(['sandbox_container' => "yak-thread-{$thread->id}", 'sandbox_host' => 'runner-1', 'place_taken_at' => null])
            ->and(array_slice($this->commands, 0, 5))->toBe([
                'incus copy runner-1:' . copyName() . "/ready runner-1:yak-thread-{$thread->id}",
                "incus config set runner-1:yak-thread-{$thread->id} limits.cpu=4 limits.memory=8GB",
                "incus config device set runner-1:yak-thread-{$thread->id} root size=30GB",
                "incus start runner-1:yak-thread-{$thread->id}",
                "incus exec runner-1:yak-thread-{$thread->id} -- true",
            ])
            ->and(commandsWith('yak-tpl-widgets/ready-v3'))->toBe([]);
    });

    test('a thread of a public repository loses the shared access before the first start', function (): void {
        $this->repository->update(['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => true]);
        $thread = sandboxThread();

        app(ThreadSandbox::class)->ensureAwake($thread);

        $removal = array_search("incus file delete runner-1:yak-thread-{$thread->id}/home/yak/mcp-config.json", $this->commands, true);
        expect($thread->hasPublicRepoLimits())->toBeTrue()
            ->and($removal)->toBeInt()
            ->and($removal)->toBeLessThan(array_search("incus start runner-1:yak-thread-{$thread->id}", $this->commands, true));
    });

    test('the server is written again after the clone, because another process can clear it', function (): void {
        $thread = sandboxThread(['sandbox_host' => 'runner-1']);
        incusAnswers(['incus copy' => function () use ($thread) {
            Thread::query()->whereKey($thread->id)->update(['sandbox_host' => null]);

            return null;
        }]);

        app(SandboxManager::class)->create($thread);

        expect($thread->fresh()->sandbox_host)->toBe('runner-1');
    });

    test('a repository that becomes public during the clone deletes the new sandbox and blocks the thread', function (): void {
        $thread = sandboxThread();
        incusAnswers(['incus copy' => function () {
            Repository::query()->update(['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => true]);

            return null;
        }]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeFalse()
            ->and(commandsWith('incus start'))->toBe([])
            ->and(commandsWith('incus delete'))->not->toBe([])
            ->and($thread->fresh()->only('blocked_reason', 'sandbox_container', 'sandbox_host'))->toBe(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'sandbox_container' => null, 'sandbox_host' => null])
            ->and($thread->restoreSteps()->pluck('error')->filter()->all())->toBe(['widgets is public now, so it gets no sandbox with private access.'])
            ->and(app(SandboxServers::class)->isPaused('runner-1'))->toBeFalse();
    });

    test('a copy that is replaced during the clone lets the thread ask for a place again by itself', function (bool $isNewCopyReady, bool $isDeleted, string $server): void {
        $thread = sandboxThread();
        $source = $server === 'local' ? 'yak-tpl-widgets/ready-v4' : 'runner-1:' . copyName('4') . '/ready';
        incusAnswers([
            'incus copy runner-1:' . copyName() => function () use ($isNewCopyReady) {
                Repository::query()->where('slug', 'widgets')->update(['sandbox_snapshot' => 'yak-tpl-widgets/ready-v4']);
                $copy = ['server' => 'runner-1', 'repository_id' => test()->repository->id, 'source' => 'yak-tpl-widgets/ready-v4', 'container' => copyName('4')];
                $isNewCopyReady && SandboxTemplateCopy::factory()->ready()->create($copy);

                return null;
            },
            'incus delete' => $isDeleted ? fn () => null : failsWith(),
        ]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and($thread->fresh()->only('sandbox_host', 'blocked_reason'))->toBe(['sandbox_host' => $server, 'blocked_reason' => null])
            ->and(array_map(fn (string $command): string => explode(' ', $command)[2], commandsWith('incus copy')))->toBe(['runner-1:' . copyName() . '/ready', $source])
            ->and(app(SandboxServers::class)->isPaused('runner-1'))->toBeFalse();
        Queue::assertPushed(DeleteUnnamedSandboxJob::class, $isDeleted ? 0 : 1);
    })->with([
        'the new one is ready' => [true, true, 'runner-1'],
        'the new one is not there yet' => [false, true, 'local'],
        // The name is still in use there.
        'the old container stays' => [true, false, 'local'],
    ]);

    test('a failure of the runner sends the thread to the main server in the same call', function (string $part, Closure $failure, bool $isPaused, ThreadSandboxState $state): void {
        $thread = sandboxThread(['sandbox_state' => $state, 'sandbox_container' => $state === ThreadSandboxState::None ? null : 'yak-warm-old']);
        incusAnswers([$part => fn (PendingProcess $process) => str_contains(implode(' ', (array) $process->command), 'runner-1:yak-thread') ? $failure($process) : null]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and($thread->fresh()->only('sandbox_state', 'sandbox_host', 'sandbox_container', 'blocked_reason', 'place_taken_at'))->toBe(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_host' => 'local', 'sandbox_container' => "yak-thread-{$thread->id}", 'blocked_reason' => null, 'place_taken_at' => null])
            ->and($thread->restoreSteps()->whereNotNull('error')->exists())->toBeFalse()
            ->and(commandsWith("incus delete runner-1:yak-thread-{$thread->id} --force"))->not->toBe([])
            ->and(app(SandboxServers::class)->isPaused('runner-1'))->toBe($isPaused);
        Queue::assertNotPushed(DeleteUnnamedSandboxJob::class);
    })->with([
        'the clone fails' => ['incus copy', failsWith(), true],
        'the clone hangs' => ['incus copy', hangsForever(), true],
        'the start fails' => ['incus start', failsWith(), true],
        'the start hangs' => ['incus start', hangsForever(), true],
        // The template can be the reason, and it would pause one server after the other.
        'it never gets ready' => ['-- true', failsWith(), false],
    ])->with([ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed]);

    test('each runner is tried once, although the pause of the first one is over by then', function (): void {
        startRunner('runner-2');
        $thread = sandboxThread();
        incusAnswers(['incus copy' => function (PendingProcess $process) {
            if (! str_contains(implode(' ', $process->command), ':yak-thread')) {
                return null;
            }

            test()->travel(6)->minutes();
            threadServerAnswers('runner-1');
            threadServerAnswers('runner-2');

            return Process::result(errorOutput: 'Error: boom', exitCode: 1);
        }]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and(array_map(fn (string $command): string => explode(' ', $command)[3], commandsWith('incus copy')))->toBe(["runner-1:yak-thread-{$thread->id}", "runner-2:yak-thread-{$thread->id}", "yak-thread-{$thread->id}"]);
    });

    test('the thread waits for a place when no other server has one', function (): void {
        config(['yak.threads.awake_cap' => 1]);
        Thread::factory()->create(['sandbox_container' => 'yak-thread-busy', 'sandbox_state' => ThreadSandboxState::Running]);
        $thread = sandboxThread();
        incusAnswers(['incus copy' => failsWith()]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->waitingForSlot)->toBeTrue()
            ->and($thread->fresh()->only('blocked_reason', 'sandbox_host', 'sandbox_container', 'place_taken_at'))->toBe(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'sandbox_host' => null, 'sandbox_container' => null, 'place_taken_at' => null])
            ->and($thread->restoreSteps()->count())->toBe(0);
    });

    test('a container that the runner does not delete is noted for a later delete, and the thread moves', function (Closure $failure, ThreadSandboxState $state): void {
        $thread = sandboxThread(['sandbox_state' => $state]);
        incusAnswers(['incus start runner-1' => failsWith(), 'incus delete runner-1' => $failure]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and($thread->fresh()->only('sandbox_host', 'blocked_reason'))->toBe(['sandbox_host' => 'local', 'blocked_reason' => null]);
        Queue::assertPushed(DeleteUnnamedSandboxJob::class, fn (DeleteUnnamedSandboxJob $job): bool => $job->server === 'runner-1' && $job->container === "yak-thread-{$thread->id}" && $job->delay === 60);
    })->with(['it hangs' => [hangsForever()], 'it refuses' => [failsWith()]])->with([ThreadSandboxState::None, ThreadSandboxState::Destroyed]);

    test('a failed restore leaves a row alone that names another container meanwhile', function (array $named, Closure $delete): void {
        $thread = sandboxThread(['sandbox_host' => 'runner-1']);
        $row = ['sandbox_container' => "yak-thread-{$thread->id}", 'sandbox_host' => 'runner-1', ...$named];
        incusAnswers([
            'incus start runner-1' => function () use ($thread, $row): ProcessResult {
                Thread::query()->whereKey($thread->id)->update($row);

                return Process::result(errorOutput: 'Error: boom', exitCode: 1);
            },
            'incus delete runner-1' => $delete,
        ]);

        expect(fn () => app(SandboxRestorer::class)->restore($thread))->toThrow(SandboxNotCreated::class);
        expect(commandsWith("incus delete runner-1:yak-thread-{$thread->id} --force"))->not->toBe([])
            ->and($thread->fresh()->only('sandbox_container', 'sandbox_host'))->toBe($row)
            ->and($thread->only('sandbox_container', 'sandbox_host'))->toBe($row);
    })->with([
        'of the same name on another server' => [['sandbox_host' => 'runner-2']],
        'of another name' => [['sandbox_container' => 'yak-thread-other']],
    ])->with(['the new one is deleted' => [fn () => null], 'the new one cannot be deleted' => [failsWith()]]);

    test('the commands of a new sandbox on a runner have their own time limits', function (): void {
        $limits = [];
        incusAnswers(['incus ' => function (PendingProcess $process) use (&$limits) {
            $limits[$process->command[1]] ??= $process->timeout;

            return null;
        }]);

        app(ThreadSandbox::class)->ensureAwake(sandboxThread());

        expect(array_slice($limits, 0, 3))->toBe(['copy' => 300, 'config' => 90, 'start' => 90]);
        $limits = [];

        // The job of a warm-up has 120 seconds.
        app(WarmSandboxes::class)->prepare(warmupOn('runner-1', ['state' => SandboxWarmupState::Starting])->id);
        expect($limits['copy'])->toBe(90);
    });

    test('its place is held while the longest copy on a runner runs', function (): void {
        $onRunner = sandboxThread(['sandbox_host' => 'runner-1', 'place_taken_at' => now()]);
        $onLocal = sandboxThread(['sandbox_host' => 'local', 'place_taken_at' => now()]);
        $this->travel(9)->minutes();

        expect(app(SandboxCapacity::class)->placeServer($onRunner))->toBe('runner-1')
            ->and(app(SandboxCapacity::class)->placeServer($onLocal))->toBeNull();

        $this->travel(2)->minutes();
        expect(app(SandboxCapacity::class)->placeServer($onRunner))->toBeNull();
    });

    test('a container that may hold work is not deleted', function (): void {
        $thread = sandboxThread(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => 'yak-warm-old']);
        incusAnswers(['incus copy' => failsWith('Error: Instance already exists')]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeFalse()
            ->and(commandsWith('incus delete'))->toBe([])
            ->and($thread->fresh()->only('sandbox_host', 'sandbox_container'))->toBe(['sandbox_host' => null, 'sandbox_container' => null]);
    });

    test('a name that an earlier sandbox still has on the runner sends the thread to another server, and the job deletes the old one', function (): void {
        $thread = sandboxThread(['sandbox_state' => ThreadSandboxState::Destroyed]);
        // It shared the earlier sandbox on the runner and still names it there.
        sandboxThread(['sandbox_container' => "yak-thread-{$thread->id}", 'sandbox_host' => 'runner-1', 'sandbox_state' => ThreadSandboxState::Destroyed, 'kind' => ThreadKind::Research]);
        incusAnswers(['incus copy runner-1:' => failsWith('Error: Instance already exists')]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and($thread->fresh()->only('sandbox_host', 'blocked_reason'))->toBe(['sandbox_host' => 'local', 'blocked_reason' => null])
            ->and(commandsWith('incus delete'))->toBe([]);
        Queue::assertPushed(DeleteUnnamedSandboxJob::class, fn (DeleteUnnamedSandboxJob $job): bool => $job->server === 'runner-1' && $job->container === "yak-thread-{$thread->id}");
    });

    test('a leftover on the runner is replaced when only a row of another server has its name', function (): void {
        $thread = sandboxThread(['sandbox_state' => ThreadSandboxState::None]);
        sandboxThread(['sandbox_container' => "yak-thread-{$thread->id}", 'sandbox_state' => ThreadSandboxState::Destroyed, 'kind' => ThreadKind::Research]);
        $copies = 0;
        incusAnswers(['incus copy runner-1:' => function () use (&$copies) {
            return $copies++ === 0 ? Process::result(errorOutput: 'Error: Instance already exists', exitCode: 1) : null;
        }]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and($thread->fresh()->sandbox_host)->toBe('runner-1')
            ->and($copies)->toBe(2);
    });

    test('a copy that is left on a runner takes its place there with it', function (): void {
        $thread = sandboxThread(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-old', 'place_taken_at' => now()]);
        runnerIsLost('runner-1');
        app(ThreadSandbox::class)->destroy($thread, preserveWork: false);

        expect($thread->fresh()->only('sandbox_host', 'sandbox_container', 'place_taken_at'))->toBe(['sandbox_host' => null, 'sandbox_container' => null, 'place_taken_at' => null]);
        Queue::assertPushed(DeleteUnnamedSandboxJob::class);
    });

    test('a stopped sandbox does not move when its runner fails', function (): void {
        $thread = sandboxThread(['sandbox_state' => ThreadSandboxState::Stopped, 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-old']);
        incusAnswers(['incus start' => failsWith()]);

        expect(fn () => app(ThreadSandbox::class)->ensureAwake($thread))->toThrow(RuntimeException::class);
        expect($thread->fresh()->only('sandbox_state', 'sandbox_host', 'sandbox_container'))->toBe(['sandbox_state' => ThreadSandboxState::Stopped, 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-old'])
            ->and(commandsWith('incus delete'))->toBe([])
            ->and(commandsWith('incus copy'))->toBe([]);
    });

    test('a failure after the sandbox runs, such as of the setup script, keeps the thread there', function (): void {
        $thread = sandboxThread();
        incusAnswers(['.yak/setup.sh' => fn (PendingProcess $process) => in_array('bash', $process->command, true) ? Process::result(exitCode: 1) : null]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeFalse()
            ->and($thread->fresh()->only('blocked_reason', 'sandbox_state', 'sandbox_host'))->toBe(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_host' => 'runner-1'])
            ->and(app(SandboxServers::class)->isPaused('runner-1'))->toBeFalse();
    });

    test('on the main server a failed start runs the same commands as before', function (): void {
        SandboxServer::query()->where('name', 'runner-1')->delete();
        $thread = sandboxThread();
        $name = "yak-thread-{$thread->id}";
        incusAnswers(['incus start' => failsWith()]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeFalse()
            ->and($this->commands)->toBe([
                "incus copy yak-tpl-widgets/ready-v3 {$name}",
                "incus config set {$name} limits.cpu=4 limits.memory=8GB",
                "incus config device set {$name} root size=30GB",
                "incus start {$name}",
                "incus delete {$name} --force",
            ])
            ->and($thread->fresh()->only('blocked_reason', 'sandbox_container'))->toBe(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'sandbox_container' => null]);
    });
});

test('a copy that fails on the main server leaves the name as it was, so the thread is not kept there', function (): void {
    $thread = sandboxThread(['sandbox_host' => 'local']);
    incusAnswers(['incus copy' => failsWith()]);

    expect(fn () => app(SandboxManager::class)->create($thread))->toThrow(SandboxCommandFailed::class);
    expect($thread->fresh()->sandbox_container)->toBeNull()->and($thread->fresh()->isBoundToServer())->toBeFalse();
});

describe('a sub-thread', function (): void {
    test('its first sandbox moves too, and it waits when nothing else has room', function (int $cap, bool $isReady, bool $isWaiting, ?string $server): void {
        config(['yak.threads.awake_cap' => $cap]);
        $parent = sandboxThread(['sandbox_container' => 'yak-thread-parent', 'sandbox_state' => ThreadSandboxState::Running]);
        $child = Thread::factory()->child($parent)->create(['repo' => 'widgets', 'branch' => 'yak/child']);
        $child->startsFromTemplate = true;
        incusAnswers(['incus copy runner-1' => failsWith()]);

        app(ThreadSandbox::class)->takePlace($child);
        $wake = app(ThreadSandbox::class)->build($child);

        expect($wake->ready)->toBe($isReady)->and($wake->waitingForSlot)->toBe($isWaiting)
            ->and($child->fresh()->sandbox_host)->toBe($server);
    })->with([
        'room on the main server' => [2, true, false, 'local'],
        'no room' => [1, false, true, null],
    ]);

    test('a wake before its first turn goes to another server when the one of its parent cannot make it', function (Closure $prepare, array $answers): void {
        $parent = sandboxThread(['sandbox_container' => 'yak-thread-parent', 'sandbox_host' => 'runner-1', 'sandbox_state' => ThreadSandboxState::Running]);
        $child = Thread::factory()->child($parent)->create(['repo' => 'widgets', 'branch' => 'yak/child']);
        incusAnswers($answers);
        $prepare();

        expect(app(ThreadSandbox::class)->ensureAwake($child)->ready)->toBeTrue()
            ->and($child->fresh()->sandbox_host)->toBe('local')
            // Its starter may copy the parent again.
            ->and(Cache::has("sandbox-placement:avoid:thread-{$child->id}:runner-1"))->toBeFalse();
    })->with([
        'it has no copy of the template' => [fn () => SandboxTemplateCopy::query()->delete(), []],
        'the new sandbox does not get ready' => [fn () => null, ['incus exec runner-1:' => failsWith()]],
        'the name is taken' => [fn () => null, ['incus copy runner-1:' => failsWith('Error: Instance already exists')]],
    ]);
});

describe('the later delete', function (): void {
    test('one that hangs holds up neither a wake nor the deletes on other servers', function (): void {
        $second = (new DeleteUnnamedSandboxJob('runner-1', 'yak-thread-6'))->withFakeQueueInteractions();
        $elsewhere = (new DeleteUnnamedSandboxJob('runner-2', 'yak-thread-7'))->withFakeQueueInteractions();
        $ran = [];
        $run = fn (DeleteUnnamedSandboxJob $job, Closure $handle) => $job->middleware()[0]->handle($job, $handle);

        $run(new DeleteUnnamedSandboxJob('runner-1', 'yak-thread-5'), function () use ($run, $second, $elsewhere, &$ran): void {
            $run($second, function () use (&$ran): void {
                $ran[] = 'second';
            });
            $run($elsewhere, function () use (&$ran): void {
                $ran[] = 'elsewhere';
            });
        });

        $second->assertReleased(60);
        expect($ran)->toBe(['elsewhere'])->and($second->queue)->toBe('yak-one-shots');
    });

    test('it deletes a container that no row names on that server', function (): void {
        // The same name on another server is a different container.
        sandboxThread(['sandbox_container' => 'yak-thread-5', 'sandbox_host' => 'local', 'sandbox_state' => ThreadSandboxState::Running]);

        app()->call([new DeleteUnnamedSandboxJob('runner-1', 'yak-thread-5'), 'handle']);

        expect($this->commands)->toBe(['incus delete runner-1:yak-thread-5 --force']);
    });

    test('it leaves a container that a row names there', function (Closure $name): void {
        $name();

        app()->call([new DeleteUnnamedSandboxJob('runner-1', 'yak-warm-5'), 'handle']);

        expect($this->commands)->toBe([]);
    })->with([
        'a thread' => [fn () => sandboxThread(['sandbox_container' => 'yak-warm-5', 'sandbox_host' => 'runner-1'])],
        'a warm sandbox' => [fn () => warmupOn('runner-1', ['container' => 'yak-warm-5'])],
    ]);

    test('it holds the sandbox lock of the thread while it looks and deletes', function (): void {
        $thread = sandboxThread();
        $isLocked = null;
        incusAnswers(['incus delete' => function () use ($thread, &$isLocked) {
            $isLocked = Cache::lock(SandboxCapacity::sandboxLockName($thread))->isLocked();

            return null;
        }]);

        app()->call([new DeleteUnnamedSandboxJob('runner-1', "yak-thread-{$thread->id}"), 'handle']);

        expect($isLocked)->toBeTrue()
            ->and(Cache::lock(SandboxCapacity::sandboxLockName($thread))->isLocked())->toBeFalse();
    });

    test('it waits while something else changes the sandbox of the thread', function (Closure $lockName): void {
        $thread = sandboxThread();
        Cache::lock($lockName($thread), 60)->get();
        $job = (new DeleteUnnamedSandboxJob('runner-1', "yak-thread-{$thread->id}"))->withFakeQueueInteractions();

        app()->call([$job, 'handle']);

        $job->assertReleased(300);
        expect($this->commands)->toBe([]);
    })->with([
        'its sandbox lock' => [SandboxCapacity::sandboxLockName(...)],
        'the copy of its parent' => [SandboxCapacity::childStartLockName(...)],
    ]);

    test('it waits for a server that does not answer', function (Closure $lose): void {
        $lose();
        $job = (new DeleteUnnamedSandboxJob('runner-1', 'yak-thread-5'))->withFakeQueueInteractions();

        app()->call([$job, 'handle']);

        $job->assertReleased(300);
        expect($this->commands)->toBe([]);
    })->with([
        'no reading' => [fn () => test()->travel(31)->seconds()],
        'paused' => [fn () => app(SandboxServers::class)->pause('runner-1')],
    ]);
});

describe('a warm sandbox', function (): void {
    beforeEach(function (): void {
        $this->person = User::factory()->create();
    });

    test('it goes to the server that a new thread would get', function (): void {
        $warmup = app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1');

        expect($warmup->sandbox_host)->toBe('runner-1');

        app(WarmSandboxes::class)->prepare($warmup->id);

        $name = "runner-1:{$warmup->container}";
        expect($warmup->fresh()->state)->toBe(SandboxWarmupState::Ready)
            ->and($warmup->fresh()->template_source)->toBe('runner-1:' . copyName() . '/ready')
            ->and(array_slice($this->commands, 0, 5))->toBe([
                'incus copy runner-1:' . copyName() . "/ready {$name}",
                "incus config set {$name} limits.cpu=4 limits.memory=8GB",
                "incus config device set {$name} root size=30GB",
                "incus start {$name}",
                "incus exec {$name} -- true",
            ])
            ->and(commandsWith('ssh-keygen -A')[0])->toEndWith(" sh {$warmup->container}")
            ->and(commandsWith("incus exec {$name}"))->toHaveCount(3)
            ->and(commandsWith('fetch --quiet'))->toHaveCount(1);
    });

    test('unclaimed ones count toward the limit of their server, and one place stays free', function (?string $holder, string $expected): void {
        SandboxServer::query()->where('name', 'runner-1')->update(['awake_cap' => 2]);
        warmupOn($holder);

        expect(app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1')->sandbox_host)->toBe($expected);
    })->with([['runner-1', 'local'], [null, 'runner-1']]);

    test('none starts when no server has room', function (): void {
        config(['yak.threads.awake_cap' => 1]);

        expect(app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1'))->toBeNull();
    });

    test('a runner short of memory gets none', function (): void {
        threadServerAnswers('runner-1', availableGb: 4);
        SandboxServer::query()->where('name', 'runner-1')->update(['awake_cap' => 100]);

        expect(app(WarmSandboxes::class)->request($this->person, $this->repository, 'tab-1')->sandbox_host)->toBe('local');
    });

    test('a repository that becomes public during the clone leaves nothing', function (): void {
        $warmup = warmupOn('runner-1', ['state' => SandboxWarmupState::Starting]);
        incusAnswers(['incus copy' => function () {
            Repository::query()->update(['github_visibility' => GitHubVisibility::Public]);

            return null;
        }]);

        app(WarmSandboxes::class)->prepare($warmup->id);

        expect($warmup->fresh()->state)->toBe(SandboxWarmupState::Failed)
            ->and(commandsWith('incus start'))->toBe([])
            ->and(commandsWith("incus delete runner-1:{$warmup->container} --force"))->not->toBe([])
            ->and(app(SandboxServers::class)->isPaused('runner-1'))->toBeFalse();
    });

    test('only a runner that refuses is paused, not one that is slow or a template that does not boot', function (string $part, Closure $failure, bool $isPaused): void {
        $warmup = warmupOn('runner-1', ['state' => SandboxWarmupState::Starting]);
        incusAnswers([$part => $failure]);

        app(WarmSandboxes::class)->prepare($warmup->id);

        expect($warmup->fresh()->state)->toBe(SandboxWarmupState::Failed)
            ->and(app(SandboxServers::class)->isPaused('runner-1'))->toBe($isPaused);
    })->with([
        'the copy takes too long' => ['incus copy', hangsForever(), false],
        'the start takes too long' => ['incus start', hangsForever(), false],
        'it does not boot' => ['-- true', failsWith(), false],
        'the copy is refused' => ['incus copy', failsWith(), true],
        'the start is refused' => ['incus start', failsWith(), true],
    ]);

    test('the thread that claimed it gets its place on that server and adopts it', function (?string $server, string $expected): void {
        $thread = sandboxThread();
        $warmup = warmupOn($server, ['thread_id' => $thread->id]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and($thread->fresh()->only('sandbox_host', 'sandbox_container'))->toBe(['sandbox_host' => $expected, 'sandbox_container' => $warmup->container])
            ->and(commandsWith('incus copy'))->toBe([]);
    })->with(['on the runner' => ['runner-1', 'runner-1'], 'on the fuller main server' => [null, 'local']]);

    test('the thread makes its own when the warm one cannot be used', function (Closure $change, string $expected): void {
        $thread = sandboxThread();
        $warmup = warmupOn('runner-1', ['thread_id' => $thread->id]);
        $change();

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and($thread->fresh()->only('sandbox_host', 'sandbox_container'))->toBe(['sandbox_host' => $expected, 'sandbox_container' => "yak-thread-{$thread->id}"])
            ->and(SandboxWarmup::query()->count())->toBe(0);
        Queue::assertPushed(DeleteWarmSandboxJob::class, fn (DeleteWarmSandboxJob $job): bool => $job->container === $warmup->container && $job->server === 'runner-1');
    })->with([
        'draining' => [fn () => SandboxServer::query()->where('name', 'runner-1')->update(['state' => 'draining']), 'local'],
        'takes no threads' => [fn () => SandboxServer::query()->where('name', 'runner-1')->update(['accepts_threads' => false]), 'local'],
        'paused' => [fn () => app(SandboxServers::class)->pause('runner-1'), 'local'],
        'does not answer' => [fn () => test()->travel(31)->seconds(), 'local'],
        'no place there' => [fn () => SandboxServer::query()->where('name', 'runner-1')->update(['awake_cap' => 0]), 'local'],
        'another copy' => [function () {
            Repository::query()->where('slug', 'widgets')->update(['sandbox_snapshot' => 'yak-tpl-widgets/ready-v4']);
            SandboxTemplateCopy::query()->update(['source' => 'yak-tpl-widgets/ready-v4', 'container' => copyName('4')]);
        }, 'runner-1'],
    ]);

    test('a server that stops taking threads after the place was taken gives no warm sandbox', function (Closure $lose): void {
        $thread = sandboxThread(['sandbox_host' => 'runner-1', 'place_taken_at' => now()]);
        warmupOn('runner-1', ['thread_id' => $thread->id]);
        $lose();

        expect(app(WarmSandboxes::class)->adopt($thread))->toBeFalse()->and(SandboxWarmup::query()->count())->toBe(0);
    })->with([
        'draining' => [fn () => SandboxServer::query()->where('name', 'runner-1')->update(['state' => 'draining'])],
        'paused' => [fn () => app(SandboxServers::class)->pause('runner-1')],
        'public by now' => [fn () => Repository::query()->update(['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => true])],
    ]);

    test('a runner that hangs during the adoption loses the thread to the main server', function (): void {
        $thread = sandboxThread();
        $warmup = warmupOn('runner-1', ['thread_id' => $thread->id]);
        incusAnswers(["runner-1:{$warmup->container}" => hangsForever()]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and($thread->fresh()->sandbox_host)->toBe('local')
            ->and(commandsWith('incus copy runner-1'))->toBe([]);
    });

    test('its delete job names the server, and a job of the previous release means the main server', function (): void {
        // A value that equals its default is not serialized, so this is what the previous release queued.
        $old = serialize(new DeleteWarmSandboxJob('yak-warm-old'));
        expect($old)->not->toContain('server');

        app()->call([unserialize($old), 'handle']);
        app()->call([unserialize(serialize(new DeleteWarmSandboxJob('yak-warm-new', 'runner-1'))), 'handle']);

        expect($this->commands)->toBe(['incus delete yak-warm-old --force', 'incus delete runner-1:yak-warm-new --force']);
    });

    test('the sweep looks at each server by itself', function (): void {
        startRunner('runner-2');
        startRunner('runner-3');
        app(SandboxServers::class)->pause('runner-3');
        $kept = warmupOn('runner-1', ['container' => 'yak-warm-kept']);
        sandboxThread(['sandbox_container' => 'yak-warm-used', 'sandbox_host' => 'runner-1', 'sandbox_state' => ThreadSandboxState::Running]);
        // The main server has one of the same name, and somebody works in that one.
        sandboxThread(['sandbox_container' => 'yak-warm-gone', 'sandbox_host' => 'local', 'sandbox_state' => ThreadSandboxState::Running]);
        $silent = warmupOn('runner-3', ['holders' => [], 'lease_expires_at' => now()->subMinute()]);
        incusAnswers([
            'incus list runner-1: yak-warm-' => fn () => Process::result("yak-warm-kept\nyak-warm-used\nyak-warm-gone\nyak-thread-9\nyak-warm-x;reboot\nyak-warm-a:b\n"),
            'incus list runner-2: yak-warm-' => hangsForever(),
            // The runner's containers have these names too, but nothing holds them here.
            'incus list yak-warm-' => fn () => Process::result("yak-warm-kept\n"),
        ]);

        expect(app(WarmSandboxes::class)->sweep())->toBe(2)
            ->and(commandsWith('incus delete'))->toBe(['incus delete yak-warm-kept --force', 'incus delete runner-1:yak-warm-gone --force'])
            ->and(commandsWith('runner-3'))->toBe([])
            ->and(SandboxWarmup::query()->pluck('id')->all())->toBe([$kept->id, $silent->id])
            ->and(app(SandboxServers::class)->isPaused('runner-2'))->toBeTrue();
        Queue::assertNotPushed(DeleteWarmSandboxJob::class);
    });

    test('memory is freed only on the servers that are short of it and answer', function (): void {
        $onLocal = warmupOn(null);
        $onRunner = warmupOn('runner-1');

        expect(app(WarmSandboxes::class)->evictOne(['runner-1']))->toBeTrue()
            ->and(SandboxWarmup::query()->pluck('id')->all())->toBe([$onLocal->id])
            ->and($this->commands)->toBe(["incus delete runner-1:{$onRunner->container} --force"]);

        warmupOn('runner-1');
        app(SandboxServers::class)->pause('runner-1');
        expect(app(WarmSandboxes::class)->evictOne(['runner-1']))->toBeFalse();
    });
});

test('a place on a runner forgets the name of a sandbox that is gone, so the thread is not bound there', function (): void {
    $thread = sandboxThread(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => 'yak-thread-old', 'sandbox_host' => null]);

    expect(app(SandboxCapacity::class)->takePlace($thread))->toBeTrue()
        ->and($thread->fresh()->only('sandbox_host', 'sandbox_container'))->toBe(['sandbox_host' => 'runner-1', 'sandbox_container' => null])
        ->and($thread->fresh()->isBoundToServer())->toBeFalse();
});

/** The broker of the runner stops sending readings. */
function runnerIsLost(string $name): void
{
    app('test.reachable-servers')["broker:host@{$name}"] = '';
}

test('a research sub-thread follows its parent to the server of the new sandbox', function (): void {
    $parent = sandboxThread(['sandbox_host' => null, 'sandbox_state' => ThreadSandboxState::Stopped]);
    $parent->update(['sandbox_container' => "yak-thread-{$parent->id}"]);
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'repo' => 'widgets', 'sandbox_container' => $parent->sandbox_container, 'sandbox_state' => ThreadSandboxState::Stopped]);
    $sandbox = app(ThreadSandbox::class);

    $sandbox->destroy($parent, preserveWork: false);
    expect($child->fresh()->sandbox_state)->toBe(ThreadSandboxState::Destroyed)
        ->and($sandbox->ensureAwake($parent->fresh())->ready)->toBeTrue()
        ->and($parent->fresh()->sandbox_host)->toBe('runner-1')
        ->and($child->fresh()->only('sandbox_host', 'sandbox_state'))->toBe(['sandbox_host' => 'runner-1', 'sandbox_state' => ThreadSandboxState::Running])
        ->and($child->fresh()->sharesParentSandbox())->toBeTrue();
});

describe('a runner that stops answering during the restore', function (): void {
    test('gets no command for the commit author, and the restore goes on when it answers again', function (): void {
        $thread = sandboxThread();
        app(ThreadSandbox::class)->ensureAwake($thread);
        $thread->restoreSteps()->where('step', RestoreStepName::CheckoutBranch)->update(['status' => RestoreStepStatus::Failed]);
        $this->commands = [];
        runnerIsLost('runner-1');

        expect(app(SandboxRestorer::class)->restore($thread->fresh()))->toBeFalse()
            ->and($this->commands)->toBe([])
            ->and($thread->restoreSteps()->where('step', RestoreStepName::CheckoutBranch)->sole()->only('status', 'error'))->toBe(['status' => RestoreStepStatus::Pending, 'error' => null])
            ->and($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::ServerUnreachable);

        threadServerAnswers('runner-1');
        app(LostServers::class)->continueReturned();
        expect(app(ThreadSandbox::class)->ensureAwake($thread->fresh())->ready)->toBeTrue()
            ->and(commandsWith('git config --global user.name'))->not->toBe([])
            ->and($thread->fresh()->blocked_reason)->toBeNull();
    });

    test('leaves the shared files for the next try, which puts all of them back', function (): void {
        Storage::fake('artifacts');
        $thread = sandboxThread();
        $task = YakTask::factory()->create(['thread_id' => $thread->id]);

        foreach (['one.txt', 'two.txt'] as $name) {
            Storage::disk('artifacts')->put($name, 'text');
            Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'file', 'role' => Artifact::SHARED_ROLE, 'filename' => $name, 'disk_path' => $name, 'size_bytes' => 4]);
        }

        // The runner is lost after the first file.
        incusAnswers(['/shared/' => function () {
            runnerIsLost('runner-1');

            return null;
        }]);
        $step = fn (): ThreadRestoreStep => $thread->restoreSteps()->where('step', RestoreStepName::RestoreSessionFiles)->sole();

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeFalse()
            ->and($step()->status)->toBe(RestoreStepStatus::Pending)
            ->and($step()->output)->not->toContain('Not put back')
            ->and($thread->fresh()->only('blocked_reason', 'sandbox_host'))->toBe(['blocked_reason' => ThreadBlockReason::ServerUnreachable, 'sandbox_host' => 'runner-1']);

        incusAnswers();
        threadServerAnswers('runner-1');
        expect(app(ThreadSandbox::class)->ensureAwake($thread->fresh())->ready)->toBeTrue()
            ->and($step()->output)->toContain('Put back: one.txt')->toContain('Put back: two.txt')
            ->and(commandsWith('incus copy'))->toHaveCount(1);
    });
});

describe('a thread whose sandbox runs on the runner', function (): void {
    beforeEach(function (): void {
        $this->thread = sandboxThread(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_host' => 'runner-1', 'sandbox_ip' => '10.0.0.5']);
        $this->thread->update(['sandbox_container' => "yak-thread-{$this->thread->id}"]);
        $this->row = fn (): array => $this->thread->fresh()->only('sandbox_state', 'sandbox_host', 'sandbox_container', 'sandbox_ip');
        $this->before = ($this->row)();
        // The runner keeps answering while the restore waits to see whether it went away.
        Sleep::whenFakingSleep(fn () => threadServerAnswers('runner-1'));
    });

    test('a restore that is not needed any more runs nothing', function (ThreadSandboxState $state, bool $isReady): void {
        $this->thread->update(['sandbox_state' => $state]);
        $before = ($this->row)();

        expect(app(ThreadSandbox::class)->restore($this->thread))->toBe($isReady)
            ->and($this->commands)->toBe([])
            ->and(($this->row)())->toBe($before)
            ->and($this->thread->restoreSteps()->count())->toBe(0);
    })->with([[ThreadSandboxState::Running, true], [ThreadSandboxState::Stopped, false]]);

    test('a restore that fails to make a new one leaves it alone', function (Closure $prepare, array $answers): void {
        // The step that makes the sandbox is not stored as done, although the sandbox runs.
        $this->thread->update(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()]);
        incusAnswers($answers);
        $prepare();

        expect(app(ThreadSandbox::class)->ensureAwake($this->thread)->ready)->toBeFalse()
            ->and(commandsWith('incus delete'))->toBe([])
            ->and(($this->row)())->toBe($this->before)
            ->and($this->thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed);
        Queue::assertNotPushed(DeleteUnnamedSandboxJob::class);
    })->with([
        'it is there already' => [fn () => null, ['incus copy' => failsWith('Error: Instance already exists')]],
        'no copy is ready' => [fn () => SandboxTemplateCopy::query()->delete(), []],
        'the runner is paused' => [fn () => app(SandboxServers::class)->pause('runner-1'), []],
        'the copy fails' => [fn () => null, ['incus copy' => failsWith()]],
        'the copy hangs' => [fn () => null, ['incus copy' => hangsForever()]],
        'the copy is killed' => [fn () => null, ['incus copy' => fn () => throw new RuntimeException('killed')]],
        'the start fails' => [fn () => null, ['incus start' => failsWith()]],
    ]);

    test('the text that a runner wrote goes to the log, and the person reads a fixed sentence', function (array $answers, string $sentence): void {
        $this->thread->update(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()]);
        incusAnswers($answers);
        $log = Log::spy();
        $log->shouldReceive('channel')->andReturnSelf();

        app(ThreadSandbox::class)->ensureAwake($this->thread);

        expect($this->thread->restoreSteps()->pluck('error')->filter()->values()->all())->toBe([$sentence]);
        $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => str_contains($context['error'] ?? '', 'visit evil.example'));
    })->with([
        'the copy' => [['incus copy' => failsWith('Error: visit evil.example')], 'The sandbox could not be made on runner-1.'],
        'the start' => [['incus start' => failsWith('Error: visit evil.example')], 'The server of this sandbox could not run a command. Try again in a minute.'],
        'a later step' => [['git fetch' => failsWith('Error: connection lost, visit evil.example')], 'The server of this sandbox could not run a command. Try again in a minute.'],
    ]);
});

describe('a container that is gone while its row says that it runs', function (): void {
    beforeEach(function (): void {
        $this->gone = ['incus info' => failsWith('Error: Instance not found')];
        $this->running = fn (?string $server): Thread => sandboxThread(['sandbox_container' => 'yak-thread-old', 'sandbox_host' => $server, 'sandbox_state' => ThreadSandboxState::Running]);
    });

    test('a delete that ends with an error counts when the container is gone', function (?string $server, Closure $failure): void {
        $thread = ($this->running)($server);
        incusAnswers(['incus delete' => $failure, ...$this->gone]);

        app(ThreadSandbox::class)->destroy($thread, preserveWork: false);

        expect($thread->fresh()->only('sandbox_state', 'sandbox_host'))->toBe(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_host' => null]);
    })->with([[null], ['runner-1']])->with(['it hangs' => [hangsForever()], 'it fails' => [failsWith()]]);

    test('a delete that failed leaves the row when the container is there, or when nobody can say', function (?string $server, Closure $info): void {
        $thread = ($this->running)($server);
        incusAnswers(['incus delete' => failsWith('Error: boom'), 'incus info' => $info]);

        expect(fn () => app(ThreadSandbox::class)->destroy($thread, preserveWork: false))->toThrow(SandboxCommandFailed::class, 'boom')
            ->and($thread->fresh()->only('sandbox_state', 'sandbox_host'))->toBe(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_host' => $server]);
    })->with([[null], ['runner-1']])->with([
        'it is there' => [fn () => Process::result("Name: x\nStatus: RUNNING\n")],
        'Incus is away' => [failsWith('Error: Get "http://unix.socket/1.0": connect: connection refused')],
        'something else is not found' => [failsWith('Error: Storage pool not found')],
        'Incus hangs' => [hangsForever()],
        'the server went silent' => [function () {
            app('test.reachable-servers')->offsetUnset('broker:host@runner-1');

            return Process::result(errorOutput: 'Error: connection lost', exitCode: 1);
        }],
    ]);

    test('the next wake makes a new sandbox', function (?string $server): void {
        $thread = ($this->running)($server);
        incusAnswers($this->gone);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and(commandsWith('incus copy'))->toHaveCount(1)
            ->and($thread->fresh()->only('sandbox_state', 'sandbox_container'))->toBe(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => "yak-thread-{$thread->id}"])
            ->and($thread->restoreSteps()->count())->toBeGreaterThan(0);
    })->with([[null], ['runner-1']]);

    test('a wake of a sandbox that sleeps makes a new one, and nothing offers the lost work any more', function (?string $server, ThreadSandboxState $state): void {
        $thread = ($this->running)($server);
        $thread->update(['sandbox_state' => $state, 'unpushed_commits_error' => 'The push failed', 'unpushed_commits_attempts' => 2, 'unpushed_commits_at' => now()]);
        incusAnswers([...$this->gone, 'yak-thread-old' => failsWith('Error: Instance not found')]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and(commandsWith('incus copy'))->toHaveCount(1)
            ->and($thread->fresh()->only('sandbox_state', 'sandbox_container', 'unpushed_commits_error', 'unpushed_commits_attempts'))
            ->toBe(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => "yak-thread-{$thread->id}", 'unpushed_commits_error' => null, 'unpushed_commits_attempts' => 0]);
    })->with([[null], ['runner-1']])->with([ThreadSandboxState::Paused, ThreadSandboxState::Stopped]);

    test('a wake that fails keeps a sleeping sandbox that is there, or whose server gives no answer', function (ThreadSandboxState $state, Closure $info): void {
        $thread = ($this->running)('runner-1');
        $thread->update(['sandbox_state' => $state, 'unpushed_commits_error' => 'The push failed']);
        incusAnswers(['incus info' => $info, 'yak-thread-old' => failsWith()]);

        rescue(fn () => app(ThreadSandbox::class)->ensureAwake($thread), report: false);

        expect(commandsWith('incus copy'))->toBe([])
            ->and($thread->fresh()->only('sandbox_host', 'sandbox_container', 'unpushed_commits_error'))->toBe(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-old', 'unpushed_commits_error' => 'The push failed']);
    })->with([ThreadSandboxState::Paused, ThreadSandboxState::Stopped])->with([
        'it is there' => [fn () => Process::result("Name: x\nStatus: STOPPED\n")],
        'Incus is away' => [failsWith('Error: connection refused')],
    ]);

    test('a delete that would save the work first lets go of it', function (?string $server, ThreadSandboxState $state, bool $isStrict): void {
        $thread = ($this->running)($server);
        $thread->update(['sandbox_state' => $state]);
        incusAnswers([...$this->gone, 'yak-thread-old' => failsWith('Error: Instance not found')]);

        app(ThreadSandbox::class)->destroyUnlessHeld($thread, isStrict: $isStrict);

        expect($thread->fresh()->only('sandbox_state', 'sandbox_host'))->toBe(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_host' => null]);
    })->with([[null], ['runner-1']])->with([ThreadSandboxState::Running, ThreadSandboxState::Paused, ThreadSandboxState::Stopped])->with(['the sweep' => [false], 'the drain' => [true]]);

    test('a restore that failed half way starts again with a new one', function (ThreadSandboxState $state): void {
        $thread = ($this->running)('runner-1');
        $thread->update(['sandbox_state' => $state, 'blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => now()]);
        incusAnswers([...$this->gone, 'yak-thread-old' => failsWith('Error: Instance not found')]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and(commandsWith('incus copy'))->toHaveCount(1)
            ->and($thread->fresh()->blocked_reason)->toBeNull();
    })->with([ThreadSandboxState::Running, ThreadSandboxState::Paused, ThreadSandboxState::Stopped]);

    test('a wake keeps a sandbox that is there, or whose server gives no answer', function (?string $server, Closure $info): void {
        $thread = ($this->running)($server);
        incusAnswers(['incus info' => $info]);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and(commandsWith('incus copy'))->toBe([])
            ->and($thread->fresh()->only('sandbox_state', 'sandbox_host', 'sandbox_container'))->toBe(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_host' => $server, 'sandbox_container' => 'yak-thread-old']);
    })->with([[null], ['runner-1']])->with([
        'it is there' => [fn () => Process::result("Name: x\nStatus: RUNNING\n")],
        'Incus is away' => [failsWith('Error: connection refused')],
        'Incus hangs' => [hangsForever()],
    ]);
});
