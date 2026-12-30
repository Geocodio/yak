<?php

use App\Enums\RunnerState;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\IncusSandboxManager;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\RunnerDelivery;
use App\Services\Threads\ThreadCommands;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeSandboxManager;

/** Records pushes and answers the version and health checks as an Incus sandbox would. */
class BundleSandbox extends FakeSandboxManager
{
    public string $installedDeps = '';

    public string $installedSrc = '';

    public bool $runnerLive = false;

    public bool $pushFails = false;

    public bool $runnerIntact = true;

    public bool $isStopped = false;

    public bool $stopsAfterPush = false;

    /** @var list<bool> whether the delivery lock of the container was held at each check and push */
    public array $lockHeld = [];

    /** @var list<string> */
    public array $pushed = [];

    private function recordLock(string $containerName): void
    {
        $lock = Cache::lock("runner-delivery:{$containerName}:lock", 1);
        $acquired = $lock->get();
        $this->lockHeld[] = ! $acquired;

        if ($acquired) {
            $lock->release();
        }
    }

    public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
    {
        $isVersionCheck = str_contains($command, '.deps-version 2>/dev/null');
        $isSwap = str_contains($command, 'yak-runner.new');
        $isHealthCheck = str_contains($command, 'test -d /opt/yak-runner/node_modules') && ! $isSwap;
        $this->commands[] = $command;

        if ($this->isStopped) {
            return Process::result('', 'Error: Instance is not running', 1);
        }

        if ($isVersionCheck) {
            $this->recordLock($containerName);

            return Process::result("{$this->installedDeps}\n{$this->installedSrc}\n");
        }

        if ($isHealthCheck) {
            return Process::result('', '', $this->runnerIntact ? 0 : 1);
        }

        return Process::result('', '', $isSwap && $this->runnerLive ? 3 : 0);
    }

    public function pushFile(string $containerName, string $localPath, string $remotePath): void
    {
        if ($this->pushFails) {
            throw new RuntimeException('incus file push failed');
        }

        $this->recordLock($containerName);

        // Incus also pushes files into a stopped container, so a push never fails for that.
        $this->pushed[] = "{$containerName}:{$remotePath}";
        $this->isStopped = $this->isStopped || $this->stopsAfterPush;
    }

    public function swapScripts(): array
    {
        return $this->commandsMatching('yak-runner.new');
    }
}

beforeEach(function () {
    $this->bundle = sys_get_temp_dir() . '/yak-bundle-' . uniqid();
    mkdir($this->bundle);
    foreach (['deps' => 'dep111', 'src' => 'src111'] as $part => $version) {
        file_put_contents("{$this->bundle}/{$part}.tgz", 'tarball');
        file_put_contents("{$this->bundle}/{$part}.version", "{$version}\n");
    }
    config(['yak.sandbox.runner_bundle_path' => $this->bundle]);
    $this->sandbox = new BundleSandbox;
    app()->instance(IncusSandboxManager::class, $this->sandbox);
    $this->delivery = new RunnerDelivery($this->sandbox);
});

afterEach(fn () => File::deleteDirectory($this->bundle));

test('only the parts whose version differs are pushed and unpacked', function (string $deps, string $src, array $parts, array $contains, array $lacks) {
    $this->sandbox->installedDeps = $deps;
    $this->sandbox->installedSrc = $src;

    expect($this->delivery->ensure('yak-thread-1'))->toBeTrue()
        ->and($this->sandbox->pushed)->toBe(array_map(fn (string $part): string => "yak-thread-1:/tmp/yak-runner-{$part}.tgz", $parts))
        ->and($this->sandbox->swapScripts())->toHaveCount($parts === [] ? 0 : 1);

    foreach ($contains as $text) {
        expect($this->sandbox->swapScripts()[0])->toContain($text);
    }
    foreach ($lacks as $text) {
        expect($this->sandbox->swapScripts()[0])->not->toContain($text);
    }
})->with([
    'neither installed' => ['', '', ['deps', 'src'], ["pgrep -f '[/]opt/yak-runner/runner.mjs'", 'tar -xzf /tmp/yak-runner-deps.tgz', 'tar -xzf /tmp/yak-runner-src.tgz', 'mv /opt/yak-runner.new /opt/yak-runner'], []],
    'old source' => ['dep111', 'src000', ['src'], ['cp -al /opt/yak-runner /opt/yak-runner.new', 'tar -xzf /tmp/yak-runner-src.tgz'], ['yak-runner-deps.tgz -C']],
    'old dependencies' => ['dep000', 'src111', ['deps'], ['tar -xzf /tmp/yak-runner-deps.tgz'], ['yak-runner-src.tgz -C']],
    'both current' => ['dep111', 'src111', [], [], []],
]);

test('a delivery is remembered until the bundle changes or it is forgotten', function () {
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5']);
    $checks = fn (): int => count($this->sandbox->commandsMatching('.deps-version 2>/dev/null'));

    $this->delivery->ensure('runner-1:yak-thread-5');
    $this->delivery->ensure('runner-1:yak-thread-5');
    expect($checks())->toBe(1);

    $this->sandbox->installedDeps = 'dep111';
    $this->sandbox->installedSrc = 'src111';
    $this->sandbox->pushed = [];
    file_put_contents("{$this->bundle}/src.version", 'src222');
    $this->delivery->ensure('runner-1:yak-thread-5');
    expect($this->sandbox->pushed)->toBe(['runner-1:yak-thread-5:/tmp/yak-runner-src.tgz']);

    RunnerDelivery::forget($thread);
    $this->delivery->ensure('runner-1:yak-thread-5');
    expect($checks())->toBe(3);
});

test('a live runner is never swapped, and the next start tries again', function () {
    $this->sandbox->runnerLive = true;
    $this->delivery->ensure('yak-thread-1');

    $this->sandbox->runnerLive = false;
    $this->delivery->ensure('yak-thread-1');

    expect($this->sandbox->swapScripts())->toHaveCount(2)
        ->and($this->sandbox->pushed)->toHaveCount(4);
});

test('the container lock is held while the bundle is checked and pushed, and then released', function () {
    $this->delivery->ensure('yak-thread-1');

    expect($this->sandbox->lockHeld)->toBe([true, true, true])
        ->and(Cache::lock('runner-delivery:yak-thread-1:lock', 1)->get())->toBeTrue();
});

test('a failed push is reported, and only a whole runner is still good to start', function (bool $intact) {
    Exceptions::fake();
    $this->sandbox->pushFails = true;
    $this->sandbox->runnerIntact = $intact;

    expect($this->delivery->ensure('yak-thread-1'))->toBe($intact);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'incus file push failed');

    $this->sandbox->pushFails = false;
    $this->delivery->ensure('yak-thread-1');
    expect($this->sandbox->pushed)->toHaveCount(2);
})->with(['the runner is whole' => true, 'the runner is broken' => false]);

test('a stopped sandbox is left to recovery without a report, and gets the bundle once it runs', function (bool $stopsAfterPush, int $pushes) {
    Exceptions::fake();
    $this->sandbox->isStopped = ! $stopsAfterPush;
    $this->sandbox->stopsAfterPush = $stopsAfterPush;

    expect($this->delivery->ensure('yak-thread-1'))->toBeFalse()
        ->and($this->sandbox->pushed)->toHaveCount($pushes);
    Exceptions::assertNothingReported();

    $this->sandbox->isStopped = $this->sandbox->stopsAfterPush = false;

    expect($this->delivery->ensure('yak-thread-1'))->toBeTrue()
        ->and($this->sandbox->swapScripts())->not->toBe([]);
})->with(['stopped before the check' => [false, 0], 'stopped before the unpack' => [true, 2]]);

test('an image without a bundle delivers nothing', function () {
    config(['yak.sandbox.runner_bundle_path' => $this->bundle . '/missing']);

    expect($this->delivery->ensure('yak-thread-1'))->toBeTrue()
        ->and($this->sandbox->commands)->toBe([]);
});

test('a thread starts the runner that is whole, and leaves a broken one to recovery', function (bool $intact) {
    $thread = Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running', 'runner_state' => RunnerState::None]);
    $this->sandbox->pushFails = true;
    $this->sandbox->runnerIntact = $intact;
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $this->mock(AuthProxyPlaceholders::class)->shouldReceive('issue')->andReturn('yakph-test');
    Exceptions::fake();

    (new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), app(AuthProxyPlaceholders::class), app(ClaudeModelCatalog::class), $this->delivery))
        ->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');

    expect(array_column(app(BrokerStreams::class)->commands('threads:' . $thread->id), 'type'))->toBe($intact ? ['start_runner'] : [])
        ->and($thread->refresh()->runner_state)->toBe($intact ? RunnerState::Starting : RunnerState::None)
        ->and($thread->runner_restart_at !== null)->toBe(! $intact);
})->with(['whole' => true, 'broken' => false]);
