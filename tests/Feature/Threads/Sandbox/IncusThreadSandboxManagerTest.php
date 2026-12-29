<?php

use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxFrozen;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\IncusThreadSandboxManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

function incusManager(array $files = []): IncusThreadSandboxManager
{
    return new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (string $path): ?string => $files[$path] ?? null);
}

test('start writes the thread values the welcome splash reads, with control characters removed', function () {
    Process::fake(['*' => Process::result()]);
    $thread = Thread::factory()->create(['title' => "Fix it\nTITLE=evil \e[31mred", 'branch' => 'yak/fix-it']);

    incusManager()->start($thread);

    Process::assertRan(fn ($p) => is_array($p->command) && in_array('cat > ~/.yak-thread.env', $p->command, true)
        && $p->input === "TITLE=Fix it TITLE=evil  [31mred\nPUBLIC_ID={$thread->public_id}\nREPO={$thread->repo}\nBRANCH=yak/fix-it\nDOCS_URL=" . config('docs.base_url') . "ssh/\n");
});

test('start gives a cloned sandbox its own ssh host key once', function () {
    Process::fake(['*' => Process::result()]);
    $thread = Thread::factory()->create();

    incusManager()->start($thread);

    Process::assertRan(fn ($p) => is_array($p->command)
        && array_slice($p->command, 0, 5) === ['incus', 'exec', "yak-thread-{$thread->id}", '--', 'sh']
        && str_contains($p->command[6], 'ssh-keygen -A')
        && str_contains($p->command[6], 'yak-host-key-owner')
        && end($p->command) === "yak-thread-{$thread->id}");
});

test('create clones the template and leaves it stopped', function () {
    Process::fake();
    Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
    $thread = Thread::factory()->create(['repo' => 'widgets']);

    incusManager()->create($thread);

    Process::assertRan(fn ($p) => implode(' ', $p->command) === "incus copy yak-tpl-widgets/v3 yak-thread-{$thread->id}");
    Process::assertNotRan(fn ($p) => str_contains(implode(' ', $p->command), 'incus start'));
    expect($thread->fresh()->sandbox_container)->toBe("yak-thread-{$thread->id}")
        ->and($thread->fresh()->sandbox_host)->toBe('local');
});

test('create replaces the container that a start cut off half way left behind', function () {
    Process::fake([
        '*copy*' => Process::sequence()
            ->push(Process::result('', 'Error: Instance "yak-warm-acme" already exists', 1))
            ->push(Process::result()),
        '*' => Process::result(),
    ]);
    Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
    $thread = Thread::factory()->create(['repo' => 'widgets', 'sandbox_container' => 'yak-warm-acme']);

    incusManager()->create($thread);

    Process::assertRan(fn ($p) => implode(' ', $p->command) === 'incus delete yak-warm-acme --force');
    Process::assertRanTimes(fn ($p) => implode(' ', $p->command) === 'incus copy yak-tpl-widgets/v3 yak-warm-acme', 2);
});

test('create never deletes a container that may hold work', function (Thread $thread) {
    Process::fake(['*' => Process::result('', 'Error: Instance "yak-thread-acme" already exists', 1)]);
    Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);

    expect(fn () => incusManager()->create($thread))->toThrow(SandboxCommandFailed::class, 'already exists');

    Process::assertNotRan(fn ($p) => str_contains(implode(' ', $p->command), 'incus delete'));
})->with([
    'a sandbox that ran before' => fn () => Thread::factory()->create(['repo' => 'widgets', 'sandbox_container' => 'yak-thread-acme', 'sandbox_state' => ThreadSandboxState::Destroyed]),
    'the sandbox of another thread' => function () {
        Thread::factory()->create(['sandbox_container' => 'yak-thread-acme', 'sandbox_state' => ThreadSandboxState::Running]);

        return Thread::factory()->create(['repo' => 'widgets', 'sandbox_container' => 'yak-thread-acme']);
    },
]);

test('pause and resume use incus pause and resume', function () {
    Process::fake();
    $thread = Thread::factory()->create();

    incusManager()->pause($thread);
    incusManager()->resume($thread);

    Process::assertRan(fn ($p) => is_array($p->command) && implode(' ', $p->command) === "incus pause yak-thread-{$thread->id}");
    Process::assertRan(fn ($p) => is_array($p->command) && implode(' ', $p->command) === "incus resume yak-thread-{$thread->id}");
});

test('resume accepts a container that is already running', function () {
    Process::fake(['*' => Process::result('', 'Error: The container is already running', 1)]);

    incusManager()->resume(Thread::factory()->create());
})->throwsNoExceptions();

test('resume surfaces other failures', function () {
    Process::fake(['*' => Process::result('', "Error: The instance isn't running", 1)]);

    incusManager()->resume(Thread::factory()->create());
})->throws(SandboxCommandFailed::class);

test('start finishes the setup of a container that an earlier failed start left running', function () {
    Process::fake([
        "'incus' 'start' *" => Process::sequence()
            ->push(Process::result())
            ->push(Process::result('', 'Error: The instance is already running', 1)),
        '*ssh-keygen*' => Process::sequence()
            ->push(Process::result('', 'Error: Failed to retrieve PID of executing child process', 1))
            ->push(Process::result()),
        '*' => Process::result(),
    ]);
    $thread = Thread::factory()->create();

    expect(fn () => incusManager()->start($thread))->toThrow(SandboxCommandFailed::class, 'Sandbox host key failed');
    Process::assertNotRan(fn ($p) => is_array($p->command) && in_array('cat > ~/.yak-thread.env', $p->command, true));

    incusManager()->start($thread);

    Process::assertRan(fn ($p) => is_array($p->command) && in_array('cat > ~/.yak-thread.env', $p->command, true));
});

test('start waits until the container answers an exec', function () {
    Sleep::fake();
    Process::fake([
        '*start*' => Process::result(),
        '*exec*' => Process::sequence()->push(Process::result('', 'not ready', 1))->push(Process::result())->dontFailWhenEmpty(),
    ]);
    $thread = Thread::factory()->create();

    incusManager()->start($thread);

    Sleep::assertSleptTimes(1);
});

test('start prepares a container that is already running, as after a restart outside Yak', function () {
    Process::fake(fn ($p) => is_array($p->command) && array_slice($p->command, 0, 2) === ['incus', 'start']
        ? Process::result('', 'Error: The instance is already running', 1)
        : Process::result());
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Stopped]);

    incusManager()->start($thread);

    Process::assertRan(fn ($p) => is_array($p->command) && in_array('cat > ~/.yak-thread.env', $p->command, true));
});

test('start surfaces other failures', function () {
    Process::fake(['*' => Process::result('', 'Error: Failed to run: forkstart', 1)]);

    incusManager()->start(Thread::factory()->create());
})->throws(SandboxCommandFailed::class, 'Sandbox start failed');

test('start polls every 200 milliseconds and gives up after the timeout in seconds', function () {
    Sleep::fake(syncWithCarbon: true);
    config(['yak.sandbox.ready_timeout_seconds' => 2]);
    Process::fake([
        '*start*' => Process::result(),
        '*exec*' => Process::result('', 'not ready', 1),
    ]);

    expect(fn () => incusManager()->start(Thread::factory()->create()))->toThrow(SandboxCommandFailed::class);

    Sleep::assertSleptTimes(10);
    Sleep::assertSequence(array_fill(0, 10, Sleep::for(200)->milliseconds()));
});

test('stop passes the timeout', function () {
    Process::fake();
    $thread = Thread::factory()->create();

    incusManager()->stop($thread, 45);

    Process::assertRan(fn ($p) => implode(' ', $p->command) === "incus stop yak-thread-{$thread->id} --timeout 45");
});

test('stop forces the container down when the graceful stop fails', function () {
    Process::fake([
        '*--timeout*' => Process::result('', 'timeout', 1),
        '*' => Process::result(),
    ]);
    $thread = Thread::factory()->create();

    incusManager()->stop($thread, 5);

    Process::assertRan(fn ($p) => implode(' ', $p->command) === "incus stop yak-thread-{$thread->id} --force");
});

test('destroy is idempotent when the container is gone', function () {
    Process::fake(['*' => Process::result('', 'Error: Instance not found', 1)]);
    $thread = Thread::factory()->create();

    incusManager()->destroy($thread);

    Process::assertRanTimes(fn ($p) => str_contains(implode(' ', $p->command), 'incus delete'), 1);
});

test('destroy surfaces other failures', function () {
    Process::fake(['*' => Process::result('', 'Error: storage busy', 1)]);

    expect(fn () => incusManager()->destroy(Thread::factory()->create()))->toThrow(SandboxCommandFailed::class);
});

test('exec passes env as arguments and stdin', function () {
    Process::fake();
    $thread = Thread::factory()->create();

    incusManager()->exec($thread, ['git', 'status'], 'payload', ['TOKEN' => 'abc']);

    Process::assertRan(fn ($p) => $p->command === ['incus', 'exec', "yak-thread-{$thread->id}", '--cwd', '/workspace', '--env', 'HOME=/home/yak', '--env', 'TOKEN=abc', '--', 'setpriv', '--reuid=1001', '--regid=1001', '--init-groups', '--', 'git', 'status']
        && $p->input === 'payload');
});

test('exec returns non-zero results but throws on transport failure without env values', function () {
    $thread = Thread::factory()->create();

    Process::fake(['*' => Process::result('', 'fatal: nope', 128)]);
    expect(incusManager()->exec($thread, ['git', 'x'])->exitCode())->toBe(128);

    Process::fake(['*' => Process::result('', 'Error: Instance is not running', 1)]);
    try {
        incusManager()->exec($thread, ['true'], null, ['TOKEN' => 'super-secret']);
        $this->fail('expected SandboxCommandFailed');
    } catch (SandboxCommandFailed $exception) {
        expect($exception->getMessage())->not->toContain('super-secret');
    }
});

test('exec treats a frozen instance as a failed transport', function () {
    $thread = Thread::factory()->create();
    Process::fake(['*' => Process::result('', 'Error: Instance is frozen', 1)]);

    expect(fn () => incusManager()->exec($thread, ['true']))->toThrow(SandboxCommandFailed::class)
        ->and(fn () => incusManager()->exec($thread, ['true']))->toThrow(SandboxFrozen::class, 'Sandbox exec failed (exit 1): Error: Instance is frozen');
});

test('exec tries again when incus could not attach to the container', function () {
    Sleep::fake();
    $thread = Thread::factory()->create();
    Process::fake(['*' => Process::sequence()
        ->push(Process::result('', 'Error: Failed to retrieve PID of executing child process', 255))
        ->push(Process::result('abc123'))]);

    expect(incusManager()->exec($thread, ['git', 'rev-parse', 'HEAD'])->output())->toContain('abc123');
    Process::assertRanTimes(fn ($process) => in_array('rev-parse', $process->command, true), 2);
});

test('exec fails as a transport failure when incus keeps failing to attach', function () {
    Sleep::fake();
    $thread = Thread::factory()->create();
    Process::fake(['*' => Process::result('', 'Error: Failed to retrieve PID of executing child process', 255)]);

    expect(fn () => incusManager()->exec($thread, ['true']))->toThrow(SandboxCommandFailed::class, 'Failed to retrieve PID');
    Process::assertRanTimes(fn ($process) => in_array('true', $process->command, true), 3);
});

test('exec names the reason when a retry finds the container paused or stopped', function (string $secondError, string $exception) {
    Sleep::fake();
    $thread = Thread::factory()->create();

    Process::fake(['*' => Process::sequence()
        ->push(Process::result('', 'Error: Failed to retrieve PID of executing child process', 255))
        ->push(Process::result('', $secondError, 1))]);

    expect(fn () => incusManager()->exec($thread, ['true']))->toThrow(fn (SandboxCommandFailed $thrown) => expect($thrown::class)->toBe($exception)
        ->and($thrown->getMessage())->toContain($secondError));
})->with([
    'paused' => ['Error: Instance is frozen', SandboxFrozen::class],
    'stopped' => ['Error: Instance is not running', SandboxCommandFailed::class],
]);

test('available memory counts arc above minimum as free', function () {
    $meminfo = "MemTotal: 100 kB\nMemAvailable:   2048 kB\n";
    $arc = "size 4 5000\nc_min 4 3000\n";

    expect(incusManager(['/proc/meminfo' => $meminfo, '/proc/spl/kstat/zfs/arcstats' => $arc])->availableMemoryBytes())->toBe(2048 * 1024 + 2000);
    expect(incusManager(['/proc/meminfo' => $meminfo, '/proc/spl/kstat/zfs/arcstats' => "size 4 100\nc_min 4 3000\n"])->availableMemoryBytes())->toBe(2048 * 1024);
    expect(incusManager(['/proc/meminfo' => $meminfo])->availableMemoryBytes())->toBe(2048 * 1024);
});

test('pool used percent is cached for fifteen seconds', function () {
    Cache::flush();
    Process::fake(['*' => Process::result("info:\n  driver: zfs\n  name: default\n  space used: \"1099511627776\"\n  total space: \"4398046511104\"\n")]);

    expect(incusManager()->poolUsedPercent())->toBe(25.0);
    expect(incusManager()->poolUsedPercent())->toBe(25.0);
    Process::assertRanTimes(fn ($p) => str_contains(implode(' ', $p->command), 'storage info default --bytes'), 1);

    $this->travel(16)->seconds();
    incusManager()->poolUsedPercent();
    Process::assertRanTimes(fn ($p) => str_contains(implode(' ', $p->command), 'storage info'), 2);
});

test('state reads the row and never calls incus', function () {
    Process::fake();
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Paused]);

    expect(incusManager()->state($thread))->toBe(ThreadSandboxState::Paused);
    Process::assertNothingRan();
});

test('reconcile maps incus status to state', function (string $status, ThreadSandboxState $expected) {
    Process::fake(['*' => Process::result("Name: x\nStatus: {$status}\n")]);

    expect(incusManager()->reconcile(Thread::factory()->create()))->toBe($expected);
})->with([
    ['RUNNING', ThreadSandboxState::Running],
    ['FROZEN', ThreadSandboxState::Paused],
    ['STOPPED', ThreadSandboxState::Stopped],
]);

test('start records the sandbox address and destroy clears it', function () {
    Sleep::fake();
    Process::fake([
        '*incus list*' => Process::result("yak-thread-1,10.0.0.9 (eth0)\n172.17.0.1 (docker0)\n"),
        '*' => Process::result(),
    ]);
    $thread = Thread::factory()->create();

    incusManager()->start($thread);
    expect($thread->fresh()->sandbox_ip)->toBe('10.0.0.9');

    incusManager()->destroy($thread);
    expect($thread->fresh()->sandbox_ip)->toBeNull();
});

test('resume records the sandbox address', function () {
    Process::fake([
        '*incus list*' => Process::result("yak-thread-1,10.0.0.11 (eth0)\n"),
        '*' => Process::result(),
    ]);
    $thread = Thread::factory()->create();

    incusManager()->resume($thread);

    expect($thread->fresh()->sandbox_ip)->toBe('10.0.0.11');
});

test('stop clears the recorded sandbox address', function () {
    Process::fake();
    $thread = Thread::factory()->create(['sandbox_ip' => '10.0.0.9']);

    incusManager()->stop($thread, 30);

    expect($thread->fresh()->sandbox_ip)->toBeNull();
});

test('a missed address lookup clears the previous address', function () {
    Process::fake([
        '*incus list*' => Process::result(''),
        '*' => Process::result(),
    ]);
    $thread = Thread::factory()->create(['sandbox_ip' => '10.0.0.9']);

    incusManager()->resume($thread);

    expect($thread->fresh()->sandbox_ip)->toBeNull();
});

test('start, resume and pushRecorder copy the current recorder into the sandbox when it differs', function () {
    $bundlePath = base_path('sandbox-tools/yak-browser/dist/yak-browser.js');
    @mkdir(dirname($bundlePath), 0755, true);
    $original = file_exists($bundlePath) ? file_get_contents($bundlePath) : null;
    file_put_contents($bundlePath, "#!/usr/bin/env node\n");
    Process::fake(['*' => Process::result()]);
    $thread = Thread::factory()->create();

    try {
        incusManager()->start($thread);
        incusManager()->resume($thread);
        incusManager()->pushRecorder($thread);
    } finally {
        $original === null ? unlink($bundlePath) : file_put_contents($bundlePath, $original);
    }

    Process::assertRanTimes(fn ($p) => is_string($p->command) && str_contains($p->command, 'incus file push') && str_contains($p->command, "yak-thread-{$thread->id}/usr/local/bin/yak-browser"), 3);
});

test('the recorder is not copied again when the sandbox already has the same file', function () {
    $bundlePath = base_path('sandbox-tools/yak-browser/dist/yak-browser.js');
    @mkdir(dirname($bundlePath), 0755, true);
    $original = file_exists($bundlePath) ? file_get_contents($bundlePath) : null;
    file_put_contents($bundlePath, "#!/usr/bin/env node\n");
    $hash = hash_file('sha256', $bundlePath);
    Process::fake(['*sha256sum*' => Process::result("{$hash}  /usr/local/bin/yak-browser\n"), '*' => Process::result()]);

    try {
        incusManager()->pushRecorder(Thread::factory()->create());
    } finally {
        $original === null ? unlink($bundlePath) : file_put_contents($bundlePath, $original);
    }

    Process::assertNotRan(fn ($p) => is_string($p->command) && str_contains($p->command, 'incus file push'));
});

it('addresses the sandbox of a thread on a runner', function (string $method, string $command) {
    Process::fake(['*' => Process::result()]);
    reachableServer('runner-1');
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5']);

    incusManager()->{$method}($thread);

    Process::assertRan(fn ($process) => is_array($process->command) && implode(' ', $process->command) === $command);
})->with([
    ['pause', 'incus pause runner-1:yak-thread-5'],
    ['resume', 'incus resume runner-1:yak-thread-5'],
    ['destroy', 'incus delete runner-1:yak-thread-5 --force'],
]);

it('start on a runner passes the plain name to the host key script', function () {
    Process::fake(['*' => Process::result()]);
    reachableServer('runner-1');
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5']);

    incusManager()->start($thread);

    Process::assertRan(fn ($p) => is_array($p->command)
        && array_slice($p->command, 0, 4) === ['incus', 'exec', 'runner-1:yak-thread-5', '--']
        && str_contains($p->command[6] ?? '', 'ssh-keygen -A')
        && end($p->command) === 'yak-thread-5');
});

it('copyFrom puts the child on the server of the parent', function () {
    Process::fake(['*' => Process::result()]);
    reachableServer('runner-1');
    $parent = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5']);
    $child = Thread::factory()->create(['sandbox_container' => null]);

    incusManager()->copyFrom($parent, $child);

    Process::assertRan(fn ($p) => implode(' ', $p->command) === "incus copy runner-1:yak-thread-5 runner-1:yak-thread-{$child->id} --stateless");
    expect($child->fresh()->sandbox_host)->toBe('runner-1')
        ->and($child->fresh()->sandbox_container)->toBe("yak-thread-{$child->id}");
});

it('create keeps a server that is set and writes local when there is none', function (?string $host, string $expected) {
    Process::fake();
    reachableServer('runner-1');
    Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
    $thread = Thread::factory()->create(['repo' => 'widgets', 'sandbox_host' => $host, 'sandbox_container' => null]);

    incusManager()->create($thread);

    expect($thread->fresh()->sandbox_host)->toBe($expected)
        ->and($thread->fresh()->sandbox_container)->toBe("yak-thread-{$thread->id}");
})->with([['runner-1', 'runner-1'], [null, 'local'], ['', 'local']]);

it('sends no command to a server that does not answer', function (string $method) {
    Process::fake();
    Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
    $thread = Thread::factory()->create(['repo' => 'widgets', 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5', 'sandbox_ip' => '10.0.0.5']);
    $child = Thread::factory()->create(['sandbox_container' => null]);
    $manager = incusManager();
    $calls = [
        'pause' => fn () => $manager->pause($thread),
        'resume' => fn () => $manager->resume($thread),
        'exec' => fn () => $manager->exec($thread, ['true']),
        'start' => fn () => $manager->start($thread),
        'stop' => fn () => $manager->stop($thread, 30),
        'destroy' => fn () => $manager->destroy($thread),
        'setMemoryLimit' => fn () => $manager->setMemoryLimit($thread, '4GB'),
        'pushRecorder' => fn () => $manager->pushRecorder($thread),
        'copyFrom' => fn () => $manager->copyFrom($thread, $child),
        'create' => fn () => $manager->create($thread),
    ];

    expect($calls[$method])->toThrow(SandboxServerUnreachable::class);
    Process::assertNothingRan();
    expect($thread->fresh()->only('sandbox_state', 'sandbox_container', 'sandbox_ip'))->toBe($thread->only('sandbox_state', 'sandbox_container', 'sandbox_ip'));
})->with(['pause', 'resume', 'exec', 'start', 'stop', 'destroy', 'setMemoryLimit', 'pushRecorder', 'copyFrom', 'create']);

it('reconcile gives the recorded state of a server that does not answer', function () {
    Process::fake();
    $thread = Thread::factory()->paused()->create(['sandbox_host' => 'runner-1']);

    expect(incusManager()->reconcile($thread))->toBe(ThreadSandboxState::Paused);
    Process::assertNothingRan();
});

it('adopts a warm container on the main server', function () {
    Process::fake(['*' => Process::result()]);
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => null]);

    incusManager()->adoptWarm($thread, 'yak-warm-1');

    expect($thread->fresh()->sandbox_host)->toBe('local')
        ->and($thread->fresh()->sandbox_container)->toBe('yak-warm-1');
});
