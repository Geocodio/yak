<?php

use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxFrozen;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\Repository;
use App\Models\SandboxTemplateCopy;
use App\Models\Thread;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\IncusThreadSandboxManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Sleep::fake(syncWithCarbon: true);
});

function incusCommands(array $files = []): IncusThreadSandboxManager
{
    return new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (string $path): ?string => $files[$path] ?? null);
}

/** Every command so far, each as one line. */
function incusLog(): ArrayObject
{
    $log = new ArrayObject;
    Process::fake(function ($process) use ($log) {
        $log[] = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        return Process::result();
    });

    return $log;
}

test('start gives the sandbox its own host key and writes the splash values without control characters', function () {
    Process::fake();
    $thread = Thread::factory()->create(['title' => "Fix it\nTITLE=evil \e[31mred", 'branch' => 'yak/fix-it']);

    incusCommands()->start($thread);

    Process::assertRan(fn ($p) => is_array($p->command) && in_array('cat > ~/.yak-thread.env', $p->command, true)
        && $p->input === "TITLE=Fix it TITLE=evil  [31mred\nPUBLIC_ID={$thread->public_id}\nREPO={$thread->repo}\nBRANCH=yak/fix-it\nDOCS_URL=" . config('docs.base_url') . "ssh/\n");
    Process::assertRan(fn ($p) => is_array($p->command)
        && array_slice($p->command, 0, 5) === ['incus', 'exec', "yak-thread-{$thread->id}", '--', 'sh']
        && str_contains($p->command[6], 'ssh-keygen -A')
        && str_contains($p->command[6], 'yak-host-key-owner')
        && end($p->command) === "yak-thread-{$thread->id}");
});

test('a thread with public repository limits gets no private access, and others get the MCP config', function (bool $isLimited, string $way) {
    $mcpConfig = tempnam(sys_get_temp_dir(), 'mcp');
    file_put_contents($mcpConfig, '{"mcpServers":{}}');
    config(['yak.mcp_config_path' => $mcpConfig]);
    $log = incusLog();
    $thread = Thread::factory()->create(['sandbox_container' => null]);
    // A new thread takes this from its repository, so it is set afterwards.
    Thread::query()->whereKey($thread->id)->toBase()->update(['has_public_repo_limits' => $isLimited]);
    $thread->refresh();

    try {
        $way === 'start' ? incusCommands()->start($thread) : incusCommands()->adoptWarm($thread, 'yak-warm-1');
    } finally {
        unlink($mcpConfig);
    }

    $commands = collect($log->getArrayCopy());
    $pushed = $commands->contains(fn (string $command): bool => str_contains($command, 'incus file push') && str_contains($command, 'mcp-config.json'));
    expect($pushed)->toBe(! $isLimited);

    if ($way === 'start') {
        $removed = $commands->search(fn (string $command): bool => str_starts_with($command, 'incus file delete') && str_ends_with($command, '/home/yak/mcp-config.json'));
        $started = $commands->search("incus start yak-thread-{$thread->id}");
        expect($removed !== false && $removed < $started)->toBe($isLimited);
    }
})->with([[true, 'start'], [false, 'start'], [true, 'adopt'], [false, 'adopt']]);

test('create clones the template, records the container and leaves it stopped', function (?string $host, string $expected) {
    Process::fake();
    reachableServer('runner-1');
    $repository = Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/ready-v3']);
    SandboxTemplateCopy::factory()->ready()->create(['repository_id' => $repository->id, 'source' => 'yak-tpl-widgets/ready-v3', 'container' => "yak-tpl-widgets-r{$repository->id}-v3"]);
    $thread = Thread::factory()->create(['repo' => 'widgets', 'sandbox_host' => $host, 'sandbox_container' => null]);

    incusCommands()->create($thread);

    $target = ($expected === 'local' ? '' : "{$expected}:") . "yak-thread-{$thread->id}";
    Process::assertRan(fn ($p) => str_starts_with(implode(' ', $p->command), 'incus copy ') && str_ends_with(implode(' ', $p->command), " {$target}"));
    Process::assertNotRan(fn ($p) => str_contains(implode(' ', $p->command), 'incus start'));
    expect($thread->fresh()->sandbox_container)->toBe("yak-thread-{$thread->id}")
        ->and($thread->fresh()->sandbox_host)->toBe($expected);
})->with([['runner-1', 'runner-1'], [null, 'local'], ['', 'local']]);

test('create replaces the container that a start cut off half way left behind', function () {
    Process::fake([
        '*copy*' => Process::sequence()
            ->push(Process::result('', 'Error: Instance "yak-warm-acme" already exists', 1))
            ->push(Process::result()),
        '*' => Process::result(),
    ]);
    Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
    $thread = Thread::factory()->create(['repo' => 'widgets', 'sandbox_container' => 'yak-warm-acme']);

    incusCommands()->create($thread);

    Process::assertRan(fn ($p) => implode(' ', $p->command) === 'incus delete yak-warm-acme --force');
    Process::assertRanTimes(fn ($p) => implode(' ', $p->command) === 'incus copy yak-tpl-widgets/v3 yak-warm-acme', 2);
});

test('create never deletes a container that may hold work', function (Closure $arrange) {
    Process::fake(['*' => Process::result('', 'Error: Instance "yak-thread-acme" already exists', 1)]);
    Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
    $thread = $arrange();

    expect(fn () => incusCommands()->create($thread))->toThrow(SandboxCommandFailed::class, 'already exists');

    Process::assertNotRan(fn ($p) => str_contains(implode(' ', $p->command), 'incus delete'));
})->with([
    'a sandbox that ran before' => [fn () => Thread::factory()->create(['repo' => 'widgets', 'sandbox_container' => 'yak-thread-acme', 'sandbox_state' => ThreadSandboxState::Destroyed])],
    'the sandbox of another thread' => [function () {
        Thread::factory()->create(['sandbox_container' => 'yak-thread-acme', 'sandbox_state' => ThreadSandboxState::Running]);

        return Thread::factory()->create(['repo' => 'widgets', 'sandbox_container' => 'yak-thread-acme', 'sandbox_state' => ThreadSandboxState::None]);
    }],
]);

test('each operation addresses the sandbox on its server', function (string $method, string $command) {
    $log = incusLog();
    reachableServer('runner-1');
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5']);

    incusCommands()->{$method}($thread, 45);

    expect($log->getArrayCopy())->toContain($command);
})->with([
    ['pause', 'incus pause runner-1:yak-thread-5'],
    ['resume', 'incus resume runner-1:yak-thread-5'],
    ['stop', 'incus stop runner-1:yak-thread-5 --timeout 45'],
    ['destroy', 'incus delete runner-1:yak-thread-5 --force'],
]);

test('a sandbox copy lands on the server of the parent and its host key script gets the plain name', function () {
    $log = incusLog();
    reachableServer('runner-1');
    $parent = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5']);
    $child = Thread::factory()->create(['sandbox_container' => null]);

    incusCommands()->copyFrom($parent, $child);
    incusCommands()->start($child);

    expect($log->getArrayCopy())->toContain("incus copy runner-1:yak-thread-5 runner-1:yak-thread-{$child->id} --stateless")
        ->and($child->fresh()->sandbox_host)->toBe('runner-1')
        ->and($child->fresh()->sandbox_container)->toBe("yak-thread-{$child->id}");
    Process::assertRan(fn ($p) => is_array($p->command) && str_contains($p->command[6] ?? '', 'ssh-keygen -A') && end($p->command) === "yak-thread-{$child->id}");
});

test('a warm container is adopted on the server that has it', function (string $container, string $server) {
    Process::fake(['*' => Process::result()]);
    reachableServer('runner-1');
    $thread = Thread::factory()->create(['sandbox_host' => null, 'sandbox_container' => null]);

    incusCommands()->adoptWarm($thread, $container);

    expect($thread->fresh()->sandbox_host)->toBe($server)
        ->and($thread->fresh()->sandbox_container)->toBe('yak-warm-1');
    Process::assertRan(fn ($p) => is_array($p->command) && in_array('cat > ~/.yak-thread.env', $p->command, true) && in_array($container, $p->command, true));
})->with([['yak-warm-1', 'local'], ['runner-1:yak-warm-1', 'runner-1']]);

test('no command goes to a server that does not answer, and the row stays', function () {
    Process::fake();
    Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
    $thread = Thread::factory()->paused()->create(['repo' => 'widgets', 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5', 'sandbox_ip' => '10.0.0.5']);
    $child = Thread::factory()->create(['sandbox_container' => null]);
    $manager = incusCommands();

    foreach ([
        fn () => $manager->pause($thread),
        fn () => $manager->resume($thread),
        fn () => $manager->exec($thread, ['true']),
        fn () => $manager->start($thread),
        fn () => $manager->stop($thread, 30),
        fn () => $manager->destroy($thread),
        fn () => $manager->setMemoryLimit($thread, '4GB'),
        fn () => $manager->pushRecorder($thread),
        fn () => $manager->copyFrom($thread, $child),
        fn () => $manager->create($thread),
    ] as $call) {
        expect($call)->toThrow(SandboxServerUnreachable::class);
    }

    expect($manager->reconcile($thread))->toBe(ThreadSandboxState::Paused)
        ->and($thread->fresh()->sandbox_ip)->toBe('10.0.0.5')
        ->and($thread->fresh()->sandbox_container)->toBe('yak-thread-5');
    Process::assertNothingRan();
});

test('resume accepts a container that already runs', function () {
    Process::fake([
        '*resume*' => Process::result('', 'Error: The container is already running', 1),
        '*' => Process::result(),
    ]);

    $thread = Thread::factory()->create();

    incusCommands()->resume($thread);

    Process::assertRan(fn ($p) => in_array('cat > ~/.yak-thread.env', (array) $p->command, true));
});

test('a failed resume, pause, start or destroy is an error', function (string $method, string $message) {
    Process::fake(['*' => Process::result('', 'Error: storage busy', 1)]);

    expect(fn () => incusCommands()->{$method}(Thread::factory()->create()))->toThrow(SandboxCommandFailed::class, $message);
})->with([['resume', 'resume'], ['pause', 'pause'], ['start', 'Sandbox start failed'], ['destroy', 'destroy']]);

test('start waits until the container answers, also one that already runs', function () {
    Process::fake([
        "*'incus' 'start' *" => Process::result('', 'Error: The instance is already running', 1),
        "*'--' 'true'" => Process::sequence()->push(Process::result('', 'not ready', 1))->push(Process::result()),
        '*' => Process::result(),
    ]);

    incusCommands()->start(Thread::factory()->create());

    Sleep::assertSequence([Sleep::for(200)->milliseconds()]);
    Process::assertRan(fn ($p) => is_array($p->command) && in_array('cat > ~/.yak-thread.env', $p->command, true));
});

test('start gives up after the ready timeout', function () {
    config(['yak.sandbox.ready_timeout_seconds' => 2]);
    Process::fake([
        '*incus*start*' => Process::result(),
        '*exec*' => Process::result('', 'not ready', 1),
        '*' => Process::result(),
    ]);
    $thread = Thread::factory()->create();

    expect(fn () => incusCommands()->start($thread))->toThrow(SandboxCommandFailed::class, 'not ready within 2s');

    Sleep::assertSequence(array_fill(0, 10, Sleep::for(200)->milliseconds()));
});

test('a stop that does not end in time forces the container down, and both forms forget the address', function (int $exitCode) {
    Process::fake([
        '*--timeout*' => Process::result('', 'timeout', $exitCode),
        '*' => Process::result(),
    ]);
    $thread = Thread::factory()->create(['sandbox_ip' => '10.0.0.9']);

    incusCommands()->stop($thread, 5);

    Process::assertRanTimes(fn ($p) => implode(' ', $p->command) === "incus stop yak-thread-{$thread->id} --force", $exitCode);
    expect($thread->fresh()->sandbox_ip)->toBeNull();
})->with(['graceful' => 0, 'forced' => 1]);

test('start and resume record the address, a missed lookup and a destroy clear it', function () {
    $thread = Thread::factory()->create();
    Process::fake([
        '*incus*list*' => Process::sequence()
            ->push(Process::result("yak-thread-{$thread->id},10.0.0.9 (eth0)\n172.17.0.1 (docker0)\n"))
            ->push(Process::result("yak-thread-{$thread->id},10.0.0.11 (eth0)\n"))
            ->whenEmpty(Process::result('')),
        '*' => Process::result(),
    ]);

    incusCommands()->start($thread);
    expect($thread->fresh()->sandbox_ip)->toBe('10.0.0.9');
    incusCommands()->resume($thread);
    expect($thread->fresh()->sandbox_ip)->toBe('10.0.0.11');
    $thread->update(['sandbox_ip' => '10.0.0.12']);
    incusCommands()->destroy($thread);
    expect($thread->fresh()->sandbox_ip)->toBeNull();
});

test('a resume with a missed address lookup clears the old address', function () {
    Process::fake(['*' => Process::result()]);
    $thread = Thread::factory()->create(['sandbox_ip' => '10.0.0.9']);

    incusCommands()->resume($thread);

    expect($thread->fresh()->sandbox_ip)->toBeNull();
});

test('destroy accepts a container that is gone already', function () {
    Process::fake(['*' => Process::result('', 'Error: Instance not found', 1)]);

    incusCommands()->destroy(Thread::factory()->create());

    Process::assertRanTimes(fn ($p) => str_contains(implode(' ', $p->command), 'incus delete'), 1);
});

test('exec runs as the sandbox user with env as arguments and stdin, and returns a failed command', function () {
    Process::fake(['*' => Process::result('', 'fatal: nope', 128)]);
    $thread = Thread::factory()->create();

    $result = incusCommands()->exec($thread, ['git', 'status'], 'payload', ['TOKEN' => 'abc']);

    expect($result->exitCode())->toBe(128);
    Process::assertRan(fn ($p) => $p->command === ['incus', 'exec', "yak-thread-{$thread->id}", '--cwd', '/workspace', '--env', 'HOME=/home/yak', '--env', 'TOKEN=abc', '--', 'setpriv', '--reuid=1001', '--regid=1001', '--init-groups', '--', 'git', 'status']
        && $p->input === 'payload');
});

test('exec throws when Incus could not run the command, without the env values', function (string $error, string $class) {
    Process::fake(['*' => Process::result('', $error, 1)]);

    try {
        incusCommands()->exec(Thread::factory()->create(), ['true'], null, ['TOKEN' => 'super-secret']);
        $this->fail('Expected a SandboxCommandFailed.');
    } catch (SandboxCommandFailed $exception) {
        expect($exception::class)->toBe($class)
            ->and($exception->getMessage())->toContain($error)
            ->not->toContain('super-secret');
    }
})->with([
    'stopped' => ['Error: Instance is not running', SandboxCommandFailed::class],
    'frozen' => ['Error: Instance is frozen', SandboxFrozen::class],
]);

test('exec tries three times when Incus cannot attach, and stops at the first answer', function (array $errors, int $tries, ?string $failure) {
    $sequence = Process::sequence();
    foreach ($errors as $error) {
        $sequence->push($error === '' ? Process::result('abc123') : Process::result('', $error, $error === 'attach' ? 255 : 1));
    }
    Process::fake(['*' => $sequence]);
    $thread = Thread::factory()->create();

    if ($failure === null) {
        expect(incusCommands()->exec($thread, ['true'])->output())->toContain('abc123');
    } else {
        expect(fn () => incusCommands()->exec($thread, ['true']))->toThrow($failure);
    }

    Process::assertRanTimes(fn ($p) => in_array('true', $p->command, true), $tries);
})->with([
    'the second try works' => [['Error: Failed to retrieve PID of executing child process', ''], 2, null],
    'it never attaches' => [array_fill(0, 3, 'Error: Failed to retrieve PID of executing child process'), 3, SandboxCommandFailed::class],
    'the retry finds it frozen' => [['Error: Failed to retrieve PID of executing child process', 'Error: Instance is frozen'], 2, SandboxFrozen::class],
]);

test('available memory counts the ZFS cache above its minimum as free', function (?string $arc, int $extra) {
    $files = ['/proc/meminfo' => "MemTotal: 4096 kB\nMemAvailable:   2048 kB\n", '/proc/spl/kstat/zfs/arcstats' => $arc];

    expect(incusCommands($files)->availableMemoryBytes())->toBe(2048 * 1024 + $extra)
        ->and(incusCommands($files)->totalMemoryBytes())->toBe(4096 * 1024);
})->with([
    'above the minimum' => ["size 4 5000\nc_min 4 3000\n", 2000],
    'below the minimum' => ["size 4 100\nc_min 4 3000\n", 0],
    'no ZFS' => [null, 0],
]);

test('the pool use is read once in fifteen seconds', function () {
    Cache::flush();
    Process::fake(['*storage*info*default*--bytes*' => Process::result("info:\n  space used: \"1099511627776\"\n  total space: \"4398046511104\"\n")]);

    expect(incusCommands()->poolUsedPercent())->toBe(25.0);
    $this->travel(14)->seconds();
    incusCommands()->poolUsedPercent();
    Process::assertRanTimes(fn () => true, 1);

    $this->travel(2)->seconds();
    incusCommands()->poolUsedPercent();
    Process::assertRanTimes(fn () => true, 2);
});

test('state reads the row and reconcile reads Incus', function (string $output, string $error, ThreadSandboxState $expected) {
    Process::fake(['*' => Process::result($output, $error, $error === '' ? 0 : 1)]);
    $thread = Thread::factory()->paused()->create();

    expect(incusCommands()->state($thread))->toBe(ThreadSandboxState::Paused);
    Process::assertNothingRan();
    expect(incusCommands()->reconcile($thread))->toBe($expected);
})->with([
    ["Name: x\nStatus: RUNNING\n", '', ThreadSandboxState::Running],
    ["Name: x\nStatus: FROZEN\n", '', ThreadSandboxState::Paused],
    ["Name: x\nStatus: STOPPED\n", '', ThreadSandboxState::Stopped],
    ['', 'Error: Instance not found', ThreadSandboxState::Destroyed],
    // An error that does not say the sandbox is gone leaves the state of the row.
    ['', 'Error: no answer', ThreadSandboxState::Paused],
]);

test('the recorder is copied into the sandbox only when it differs', function (bool $isSame, int $pushes) {
    $bundle = base_path('sandbox-tools/yak-browser/dist/yak-browser.js');
    @mkdir(dirname($bundle), 0755, true);
    $original = file_exists($bundle) ? file_get_contents($bundle) : null;
    file_put_contents($bundle, "#!/usr/bin/env node\n");
    $hash = $isSame ? hash_file('sha256', $bundle) : 'other';
    Process::fake(['*sha256sum*' => Process::result("{$hash}  /usr/local/bin/yak-browser\n"), '*' => Process::result()]);
    $thread = Thread::factory()->create();

    try {
        incusCommands()->start($thread);
        incusCommands()->resume($thread);
        incusCommands()->pushRecorder($thread);
    } finally {
        $original === null ? unlink($bundle) : file_put_contents($bundle, $original);
    }

    Process::assertRanTimes(fn ($p) => is_string($p->command) && str_contains($p->command, 'incus file push') && str_contains($p->command, "yak-thread-{$thread->id}/usr/local/bin/yak-browser"), $pushes);
})->with(['differs' => [false, 3], 'the same' => [true, 0]]);

test('a failed Incus step is an error and not a success', function (string $command, Closure $call) {
    Cache::flush();
    Sleep::fake(syncWithCarbon: true);
    config(['yak.sandbox.ready_timeout_seconds' => 1]);
    Process::fake([$command => Process::result('', 'Error: storage busy', 1), '*' => Process::result()]);
    Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
    $thread = Thread::factory()->create(['repo' => 'widgets', 'sandbox_container' => null]);

    expect(fn () => $call(incusCommands(), $thread))->toThrow(SandboxCommandFailed::class);
})->with([
    'the limits of a new container' => ['*limits.cpu*', fn ($manager, $thread) => $manager->create($thread)],
    'the host key' => ['*ssh-keygen*', fn ($manager, $thread) => $manager->start($thread)],
    'the forced stop' => ['*incus*stop*', fn ($manager, $thread) => $manager->stop($thread, 1)],
    'the copy of a parent' => ['*copy*', fn ($manager, $thread) => $manager->copyFrom(Thread::factory()->create(), $thread)],
    'the warm copy' => ['*copy*', fn ($manager) => $manager->warm('tpl', 'yak-warm-1', false)],
    'the warm start' => ['*incus*start*', fn ($manager) => $manager->warm('tpl', 'yak-warm-1', false)],
    'a warm container that never answers' => ["*'--' 'true'", fn ($manager) => $manager->warm('tpl', 'yak-warm-1', false)],
    'the delete of a warm container' => ['*delete*', fn ($manager) => $manager->deleteContainer('yak-warm-1')],
    'the list of warm containers' => ['*list*', fn ($manager) => $manager->warmContainers()],
    'the pool reading' => ['*storage*', fn ($manager) => $manager->poolUsedPercent()],
]);

test('create fails when the second copy fails too', function () {
    Process::fake(['*copy*' => Process::result('', 'Error: Instance "yak-warm-acme" already exists', 1), '*' => Process::result()]);
    Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3']);
    $thread = Thread::factory()->create(['repo' => 'widgets', 'sandbox_container' => 'yak-warm-acme']);

    expect(fn () => incusCommands()->create($thread))->toThrow(SandboxCommandFailed::class, 'already exists');
});

test('a sandbox starts also when the splash values cannot be written', function () {
    Process::fake(['*yak-thread.env*' => Process::result('', 'Error: Instance is not running', 1), '*' => Process::result()]);

    incusCommands()->start(Thread::factory()->create());

    Process::assertRan(fn ($p) => in_array('cat > ~/.yak-thread.env', (array) $p->command, true));
});
