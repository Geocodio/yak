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
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeSandboxManager;

/**
 * Records pushes and answers the sandbox's installed version, as an Incus sandbox would.
 */
class DeliverySandbox extends FakeSandboxManager
{
    public string $installedDeps = '';

    public string $installedSrc = '';

    public bool $runnerLive = false;

    public bool $pushFails = false;

    public bool $runnerIntact = true;

    public bool $isStopped = false;

    public bool $stopsAfterPush = false;

    /** @var list<bool> whether the container's delivery lock was held at each check and push */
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
        if ($this->isStopped) {
            $this->commands[] = $command;

            return Process::result('', 'Error: Instance is not running', 1);
        }

        if (str_contains($command, '.deps-version 2>/dev/null')) {
            $this->commands[] = $command;
            $this->recordLock($containerName);

            return Process::result("{$this->installedDeps}\n{$this->installedSrc}\n");
        }

        if (str_contains($command, 'yak-runner.new')) {
            $this->commands[] = $command;

            return Process::result('', '', $this->runnerLive ? 3 : 0);
        }

        if (str_contains($command, 'test -d /opt/yak-runner/node_modules')) {
            $this->commands[] = $command;

            return Process::result('', '', $this->runnerIntact ? 0 : 1);
        }

        return parent::run($containerName, $command, $timeout, $asRoot, $input, $output, $env);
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
}

beforeEach(function () {
    $this->bundle = sys_get_temp_dir() . '/runner-bundle-' . uniqid();
    mkdir($this->bundle);
    foreach (['deps' => 'dep111', 'src' => 'src111'] as $part => $version) {
        file_put_contents("{$this->bundle}/{$part}.tgz", 'tarball');
        file_put_contents("{$this->bundle}/{$part}.version", "{$version}\n");
    }
    config(['yak.sandbox.runner_bundle_path' => $this->bundle]);
    Cache::flush();

    $this->sandbox = new DeliverySandbox;
    app()->instance(IncusSandboxManager::class, $this->sandbox);
    $this->delivery = new RunnerDelivery($this->sandbox);
});

afterEach(function () {
    array_map('unlink', glob("{$this->bundle}/*"));
    rmdir($this->bundle);
});

it('pushes both parts to a sandbox that has neither version', function () {
    $this->delivery->ensure('yak-thread-1');

    expect($this->sandbox->pushed)->toBe(['yak-thread-1:/tmp/yak-runner-deps.tgz', 'yak-thread-1:/tmp/yak-runner-src.tgz'])
        ->and($this->sandbox->commandsMatching('yak-runner.new'))->toHaveCount(1)
        ->and($this->sandbox->commandsMatching('yak-runner.new')[0])
        ->toContain("pgrep -f '[/]opt/yak-runner/runner.mjs'")
        ->toContain('tar -xzf /tmp/yak-runner-deps.tgz')
        ->toContain('tar -xzf /tmp/yak-runner-src.tgz')
        ->toContain('mv /opt/yak-runner.new /opt/yak-runner');
});

it('pushes only the source when only the source changed', function () {
    $this->sandbox->installedDeps = 'dep111';
    $this->sandbox->installedSrc = 'src000';

    $this->delivery->ensure('yak-thread-1');

    expect($this->sandbox->pushed)->toBe(['yak-thread-1:/tmp/yak-runner-src.tgz'])
        ->and($this->sandbox->commandsMatching('yak-runner.new')[0])
        ->toContain('cp -al /opt/yak-runner /opt/yak-runner.new')
        ->toContain('tar -xzf /tmp/yak-runner-src.tgz')
        ->not->toContain('yak-runner-deps.tgz -C');
});

it('pushes only the dependencies when the lockfile version changed', function () {
    $this->sandbox->installedDeps = 'dep000';
    $this->sandbox->installedSrc = 'src111';

    $this->delivery->ensure('yak-thread-1');

    expect($this->sandbox->pushed)->toBe(['yak-thread-1:/tmp/yak-runner-deps.tgz'])
        ->and($this->sandbox->commandsMatching('yak-runner.new')[0])->not->toContain('yak-runner-src.tgz -C');
});

it('does not push when the sandbox already runs both versions', function () {
    $this->sandbox->installedDeps = 'dep111';
    $this->sandbox->installedSrc = 'src111';

    $this->delivery->ensure('yak-thread-1');

    expect($this->sandbox->pushed)->toBe([])
        ->and($this->sandbox->commandsMatching('yak-runner.new'))->toBe([]);
});

it('remembers a delivered sandbox so the next start does not shell out', function () {
    $this->delivery->ensure('yak-thread-1');
    $this->delivery->ensure('yak-thread-1');

    expect($this->sandbox->pushed)->toHaveCount(2)
        ->and($this->sandbox->commandsMatching('.deps-version 2>/dev/null'))->toHaveCount(1);
});

it('delivers again when a part of the bundle changes', function () {
    $this->delivery->ensure('yak-thread-1');
    file_put_contents("{$this->bundle}/src.version", 'src222');
    $this->sandbox->installedDeps = 'dep111';
    $this->sandbox->installedSrc = 'src111';
    $this->sandbox->pushed = [];

    $this->delivery->ensure('yak-thread-1');

    expect($this->sandbox->pushed)->toBe(['yak-thread-1:/tmp/yak-runner-src.tgz']);
});

it('leaves a sandbox with a live runner untouched and retries on the next start', function () {
    $this->sandbox->runnerLive = true;

    $this->delivery->ensure('yak-thread-1');

    $this->sandbox->runnerLive = false;
    $this->delivery->ensure('yak-thread-1');

    expect($this->sandbox->commandsMatching('yak-runner.new'))->toHaveCount(2)
        ->and($this->sandbox->pushed)->toHaveCount(4)
        ->and(Cache::get('runner-delivery:yak-thread-1'))->toBe('dep111:src111');
});

it('logs and reports a failed push instead of throwing, and tries again next time', function () {
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->with(Mockery::pattern('/delivery failed/'), Mockery::on(fn (array $context): bool => $context['container'] === 'yak-thread-1'));
    $reported = [];
    $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $exception) use (&$reported) {
        $reported[] = $exception->getMessage();
    })->stop();
    $this->sandbox->pushFails = true;

    $this->delivery->ensure('yak-thread-1');

    expect($reported)->toBe(['incus file push failed'])
        ->and(Cache::get('runner-delivery:yak-thread-1'))->toBeNull();
});

it('leaves a stopped sandbox to recovery without a report, and delivers once it runs', function (bool $stopsAfterPush, int $pushes) {
    Exceptions::fake();
    $this->sandbox->isStopped = ! $stopsAfterPush;
    $this->sandbox->stopsAfterPush = $stopsAfterPush;

    expect($this->delivery->ensure('yak-thread-1'))->toBeFalse()
        ->and($this->sandbox->pushed)->toHaveCount($pushes)
        ->and($this->sandbox->commandsMatching('test -d /opt/yak-runner/node_modules'))->toBe([]);
    Exceptions::assertNothingReported();

    $this->sandbox->isStopped = $this->sandbox->stopsAfterPush = false;

    expect($this->delivery->ensure('yak-thread-1'))->toBeTrue()
        ->and(Cache::get('runner-delivery:yak-thread-1'))->toBe('dep111:src111');
})->with([
    'stopped before the check' => [false, 0],
    'stopped before the unpack' => [true, 2],
]);

it('does nothing when the image carries no bundle', function () {
    config(['yak.sandbox.runner_bundle_path' => $this->bundle . '/missing']);

    $this->delivery->ensure('yak-thread-1');

    expect($this->sandbox->commands)->toBe([]);
});

/**
 * Starts a thread runner through ThreadCommands with the delivery under test.
 */
function startThreadRunner(Thread $thread, RunnerDelivery $delivery): void
{
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph-test');

    (new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, app(ClaudeModelCatalog::class), $delivery))
        ->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.');
}

it('still starts the runner already in the sandbox when a push fails and that runner is intact', function () {
    $thread = Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running']);
    $this->sandbox->pushFails = true;

    startThreadRunner($thread, $this->delivery);

    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['type'])->toBe('start_runner')
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::Starting)
        ->and($thread->runner_started_at)->not->toBeNull();

    $this->sandbox->pushFails = false;
    startThreadRunner($thread, $this->delivery);

    expect($this->sandbox->pushed)->toBe(['thread-1:/tmp/yak-runner-deps.tgz', 'thread-1:/tmp/yak-runner-src.tgz']);
});

it('does not start a runner whose bundle is broken and hands the start to recovery', function () {
    $thread = Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running']);
    $thread->forceFill(['runner_state' => RunnerState::None])->save();
    $this->sandbox->pushFails = true;
    $this->sandbox->runnerIntact = false;

    startThreadRunner($thread, $this->delivery);

    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id))->toBe([])
        ->and($thread->refresh()->runner_state)->toBe(RunnerState::None)
        ->and($thread->runner_restart_at)->not->toBeNull()
        ->and(CarbonImmutable::parse($thread->runner_restart_at)->isFuture())->toBeFalse();
});

it('holds the container lock while it checks and pushes the bundle', function () {
    $this->delivery->ensure('yak-thread-1');

    expect($this->sandbox->lockHeld)->toBe([true, true, true])
        ->and(Cache::lock('runner-delivery:yak-thread-1:lock', 1)->get())->toBeTrue();
});

it('forgets the delivery of a sandbox on a runner server under its joined name', function () {
    $thread = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5']);
    $this->delivery->ensure('runner-1:yak-thread-5');
    expect(Cache::has('runner-delivery:runner-1:yak-thread-5'))->toBeTrue();

    RunnerDelivery::forget($thread);

    expect(Cache::has('runner-delivery:runner-1:yak-thread-5'))->toBeFalse();
});
