<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\DatasetUnitState;
use App\Enums\GitHubVisibility;
use App\Exceptions\DatasetCommandFailed;
use App\Models\Dataset;
use App\Models\Repository;
use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetSecrets;
use App\Services\Datasets\DatasetVolumes;
use App\Services\IncusSandboxManager;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Symfony\Component\Process\Process as SymfonyProcess;

beforeEach(function (): void {
    config([
        'yak.sandbox.incus_pool' => 'tank',
        'yak.sandbox.cpu_limit' => 4,
        'yak.sandbox.memory_limit' => '8GB',
        'yak.sandbox.disk_limit' => '30GB',
        'yak.datasets.fetch_timeout_minutes' => 720,
        'yak.datasets.s3' => ['endpoint' => 'https://storage.test', 'region' => 'us-east-1', 'bucket' => 'datasets', 'access_key' => 'AKIATESTKEY', 'secret' => 'sekrit-value', 'use_path_style_endpoint' => true],
    ]);
});

afterEach(fn () => putenv('YAK_DATASET_SECRET_DATA_TOKEN'));

function dataSetupConfig(bool $isCommand = true): DatasetConfig
{
    return DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data/geo'] + ($isCommand
        ? ['command' => 'make download', 'secrets' => ['DATA_TOKEN']]
        : ['prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT']));
}

/** Creates the data sandbox of a repository with this visibility. */
function dataSetupCreate(GitHubVisibility $visibility = GitHubVisibility::Private, bool $isCommand = true): ?string
{
    $repository = Repository::factory()->create(['slug' => 'acme-app', 'sandbox_snapshot' => 'yak-tpl-acme-app/ready-v1', 'git_url' => 'https://github.com/acme/app.git', 'default_branch' => 'main', 'github_full_name' => 'acme/app']);
    $repository->update(['github_visibility' => $visibility]);
    $dataset = new Dataset(['volume_name' => 'yak-data-acme-app', 'size_cap_gb' => 50]);

    return app(DatasetSandbox::class)->create($dataset, $repository, dataSetupConfig($isCommand));
}

/** Every command succeeds, except those that contain a key of $failing, which give that error. */
function dataSetupIncus(array $failing = []): void
{
    Process::fake(function (PendingProcess $process) use ($failing) {
        $command = implode(' ', (array) $process->command);

        foreach ($failing as $needle => $error) {
            if (str_contains($command, $needle)) {
                return Process::result('', $error, 1);
            }
        }

        return match (true) {
            str_contains($command, 'is-system-running') => Process::result("running\n"),
            str_contains($command, 'git init') => Process::result(str_repeat('a', 40) . "\n"),
            str_contains($command, 'systemctl show') => Process::result("LoadState=not-found\nActiveState=inactive\nSubState=dead\nResult=success\n"),
            default => Process::result(),
        };
    });
}

function dataSetupTimeout(): never
{
    throw new ProcessTimedOutException(new SymfonyTimedOut(new SymfonyProcess(['x']), 1), new ProcessResult(new SymfonyProcess(['x'])));
}

/** @return array<string, int> timeout in seconds by command */
function dataSetupTimeouts(): array
{
    return array_combine(ranProcessCommands(), array_map(fn (PendingProcess $process): int => $process->timeout, ranProcesses()));
}

it('creates the sandbox from the template, step by step, and returns the commit', function (): void {
    dataSetupIncus();

    expect(dataSetupCreate())->toBe(str_repeat('a', 40));

    $sandbox = 'yak-data-acme-app';
    $asYak = "incus exec {$sandbox} --env HOME=/home/yak -- setpriv --reuid=yak --regid=yak --init-groups -- sh -c ";
    $checkout = (new ReflectionClassConstant(DatasetSandbox::class, 'CHECKOUT'))->getValue();

    expect(dataSetupTimeouts())->toBe([
        "incus delete --force {$sandbox}" => 300,
        "incus copy yak-tpl-acme-app/ready-v1 {$sandbox}" => 600,
        "incus config set {$sandbox} limits.cpu=4 limits.memory=8GB" => 60,
        "incus config device set {$sandbox} root size=30GB" => 60,
        "incus storage volume create tank {$sandbox} size=50GiB" => 30,
        "incus config device add {$sandbox} data disk pool=tank source={$sandbox} path=/data/volume" => 30,
        "incus start {$sandbox}" => 120,
        "incus exec {$sandbox} -- systemctl is-system-running" => 10,
        "incus exec {$sandbox} -- chown yak:yak /data/volume" => 30,
        "incus exec {$sandbox} -- chown -R yak:yak /workspace" => 120,
        "{$asYak}{$checkout} sh https://github.com/acme/app.git main /workspace" => 600,
        $asYak . IncusSandboxManager::CLEAR_CREDENTIALS => 60,
    ])->and(array_filter(array_column(ranProcesses(), 'input')))->toBe([]);
});

it('gives a private repository a token that only reads for the checkout', function (): void {
    dataSetupIncus();
    config(['yak.channels.github.installation_id' => 42]);
    $github = $this->mock(AppService::class);
    $github->shouldReceive('installationAccountLogin')->andReturn('acme');
    $github->shouldReceive('listInstallationRepositories')->andReturn([]);
    $github->shouldReceive('installationPermissions')->andReturn(['contents' => 'write', 'workflows' => 'write']);
    $github->shouldReceive('getAgentInstallationToken')->andReturn('ghs_agent');
    $github->shouldReceive('getScopedInstallationToken')->once()->with(42, ['app'], ['contents' => 'read', 'metadata' => 'read'])->andReturn('ghs_reads');

    dataSetupCreate();
});

it('takes private access away from a public repository before the first start and gives it no token', function (): void {
    dataSetupIncus();
    config(['yak.channels.github.installation_id' => 42]);
    $this->mock(AppService::class)->shouldNotReceive('getScopedInstallationToken');

    dataSetupCreate(GitHubVisibility::Public);

    $commands = ranProcessCommands();
    $position = fn (string $needle): int|false => array_search($needle, $commands, true);

    expect($position('incus file delete yak-data-acme-app/home/yak/mcp-config.json'))->toBeInt()->toBeLessThan($position('incus start yak-data-acme-app'))
        ->and(implode("\n", $commands))->toContain('rm -f /home/yak/.config/yak/gh-token');
});

it('keeps private access on a private repository', function (): void {
    dataSetupIncus();

    dataSetupCreate();

    expect(implode("\n", ranProcessCommands()))->not->toContain('file delete')->not->toContain('config unset');
});

it('runs the S3 form in the base template, with no checkout, credentials or login shell', function (): void {
    config(['yak.sandbox.base_template' => 'yak-base', 'yak.sandbox.snapshot_name' => 'ready']);
    dataSetupIncus();

    expect(dataSetupCreate(isCommand: false))->toBeNull()
        ->and(ranProcessCommands())->toContain('incus copy yak-base yak-data-acme-app')
        ->and(implode("\n", ranProcessCommands()))->not->toContain('yak-tpl-acme-app')->not->toContain('git init')->not->toContain('gh-token')->not->toContain('credential');

    app(DatasetSandbox::class)->start(new Dataset(['volume_name' => 'yak-data-acme-app']), dataSetupConfig(false), DatasetSecrets::for(dataSetupConfig(false)), []);

    $inputs = array_combine(ranProcessCommands(), array_column(ranProcesses(), 'input'));
    $input = fn (string $file): string => collect($inputs)->first(fn (mixed $value, string $command): bool => str_contains($command, "cat > /run/yak-data/{$file}"));

    expect($input('command'))->toBe(file_get_contents(resource_path('scripts/dataset-s3.sh')))
        ->and($input('environment'))->toContain('YAK_DATA_S3_BUCKET="datasets"', 'YAK_DATA_S3_ENDPOINT="https://storage.test"', 'YAK_DATA_S3_REGION="us-east-1"', 'YAK_DATA_S3_PATH_STYLE="1"', 'YAK_DATA_S3_PREFIX="data/acme"', 'YAK_DATA_S3_VERSION_KEY="data/acme/CURRENT"', 'AWS_SECRET_ACCESS_KEY="sekrit-value"')
        ->and(collect(ranProcessCommands())->last())->toContain('-p WorkingDirectory=/tmp ')->toEndWith('StandardError=append:/var/log/yak-data.log bash /run/yak-data/command')
        ->and(implode("\n", ranProcessCommands()))->not->toContain('sekrit-value');
});

it('waits as long as configured for the sandbox, then deletes it', function (): void {
    config(['yak.sandbox.ready_timeout_seconds' => 2]);
    Process::fake();

    expect(fn () => dataSetupCreate())->toThrow(DatasetCommandFailed::class, 'The data sandbox was not ready within 2s.');

    expect(array_count_values(ranProcessCommands()))
        ->toMatchArray(['incus exec yak-data-acme-app -- systemctl is-system-running' => 2, 'incus delete --force yak-data-acme-app' => 2]);
    Sleep::assertSleptTimes(2);
});

it('goes on without a root size limit and logs why', function (): void {
    dataSetupIncus(['root size=' => "  Error: no root device for sekrit-value\n"]);
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->with('The data sandbox has no root size limit', ['sandbox' => 'yak-data-acme-app', 'error' => 'Error: no root device for [redacted]']);
    Log::shouldIgnoreMissing();

    expect(dataSetupCreate())->toBe(str_repeat('a', 40));
});

it('deletes the sandbox and keeps the first error when create fails', function (array $failing, string $message): void {
    dataSetupIncus($failing);

    expect(fn () => dataSetupCreate())->toThrow(DatasetCommandFailed::class, $message);
    expect(array_count_values(ranProcessCommands())['incus delete --force yak-data-acme-app'])->toBe(2);
})->with([
    'start fails' => [['incus start' => 'boom'], 'boom'],
    'checkout and clean-up fail' => [['git init' => 'fetch failed', 'gh-token' => 'cleanup failed'], 'fetch failed'],
    'credentials stay behind' => [['gh-token' => 'still there'], 'clear git credentials'],
]);

it('clears the credentials when the checkout fails', function (): void {
    dataSetupIncus(['git init' => 'fetch failed']);

    expect(fn () => dataSetupCreate())->toThrow(DatasetCommandFailed::class, 'fetch failed');
    expect(array_filter(ranProcessCommands(), fn (string $command): bool => str_ends_with($command, '-- sh -c ' . IncusSandboxManager::CLEAR_CREDENTIALS)))->toHaveCount(1);
});

it('logs a failed delete and still reports why create failed', function (): void {
    $deletes = 0;
    Process::fake(function (PendingProcess $process) use (&$deletes) {
        $command = implode(' ', (array) $process->command);

        return match (true) {
            str_contains($command, 'incus delete') && ++$deletes > 1 => Process::result('', 'Error: busy', 1),
            str_contains($command, 'incus copy') => Process::result('', 'no space', 1),
            default => Process::result(),
        };
    });
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->with('Could not delete the data sandbox after a failed create', ['sandbox' => 'yak-data-acme-app', 'error' => 'Dataset delete failed (exit 1): Error: busy']);

    expect(fn () => dataSetupCreate())->toThrow(DatasetCommandFailed::class, 'no space');
});

it('turns a timeout during create into a command failure and deletes the sandbox', function (bool $isFromManager): void {
    Process::fake(fn (PendingProcess $process) => ! $isFromManager && str_contains(implode(' ', (array) $process->command), 'incus copy') ? dataSetupTimeout() : Process::result());

    if ($isFromManager) {
        $manager = $this->partialMock(IncusSandboxManager::class);
        $manager->shouldReceive('removePrivateAccess')->andReturnUsing(fn () => dataSetupTimeout());
        app()->instance(DatasetSandbox::class, new DatasetSandbox(app(DatasetVolumes::class), $manager));
    }

    expect(fn () => dataSetupCreate($isFromManager ? GitHubVisibility::Public : GitHubVisibility::Private))
        ->toThrow(DatasetCommandFailed::class, 'timed out');
    expect(array_count_values(ranProcessCommands())['incus delete --force yak-data-acme-app'])->toBe(2);
})->with(['the copy' => false, 'the sandbox manager' => true]);

it('starts the download as a unit, with the command and logins through stdin only', function (): void {
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=pa$$"word');
    dataSetupIncus();
    $command = "echo \$HOME \"quoted\" 'single'\nmake download \\\n  --verbose %n\n";
    $config = DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data/geo', 'command' => $command, 'secrets' => ['DATA_TOKEN']]);

    app(DatasetSandbox::class)->start(new Dataset(['volume_name' => 'yak-data-acme-app']), $config, DatasetSecrets::for($config), ['1436', '1442']);

    [, $commandWrite, $environmentWrite, $unit] = ranProcesses();

    expect($commandWrite->input)->toBe($command)
        ->and(implode(' ', $commandWrite->command))->toContain('cat > /run/yak-data/command', 'chmod 644 /run/yak-data/command')
        ->and(implode(' ', $environmentWrite->command))->toContain('umask 077', 'cat > /run/yak-data/environment', 'chmod 600 /run/yak-data/environment')
        ->and($environmentWrite->input)->toBe("YAK_DATA_DIR=\"/data/volume\"\nYAK_DATA_VERSIONS=\"1436 1442\"\nDATA_TOKEN=\"pa\\\$\\\$\\\"word\"\n")
        ->and(implode(' ', $unit->command))->toBe('incus exec yak-data-acme-app -- systemd-run --unit=yak-data --remain-after-exit -p User=yak -p WorkingDirectory=/workspace -p EnvironmentFile=/run/yak-data/environment -p RuntimeMaxSec=43200 -p StandardOutput=append:/var/log/yak-data.log -p StandardError=append:/var/log/yak-data.log bash -l /run/yak-data/command')
        ->and(implode("\n", ranProcessCommands()))->not->toContain('pa$$')->not->toContain('make download');
});

it('builds the environment before it touches the sandbox, and leaves a running unit alone', function (): void {
    $dataset = new Dataset(['volume_name' => 'yak-data-acme-app']);
    putenv("YAK_DATASET_SECRET_DATA_TOKEN=two\nlines");
    Process::fake(['*' => Process::result("LoadState=loaded\nActiveState=active\nSubState=running\nResult=success\n")]);

    expect(fn () => app(DatasetSandbox::class)->start($dataset, dataSetupConfig(), DatasetSecrets::for(dataSetupConfig()), []))->toThrow(RuntimeException::class, 'line break');
    Process::assertNothingRan();

    putenv('YAK_DATASET_SECRET_DATA_TOKEN=fine');
    app(DatasetSandbox::class)->start($dataset, dataSetupConfig(), DatasetSecrets::for(dataSetupConfig()), []);

    expect(ranProcessCommands())->toHaveCount(1);
});

it('keeps a login out of the message when the start fails', function (): void {
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=hunter22');
    dataSetupIncus(['systemd-run' => 'bad environment hunter22']);

    expect(fn () => app(DatasetSandbox::class)->start(new Dataset(['volume_name' => 'c']), dataSetupConfig(), DatasetSecrets::for(dataSetupConfig()), []))
        ->toThrow(DatasetCommandFailed::class, 'Dataset start download failed (exit 1): bad environment [redacted]');
});

it('reads the unit state from the properties systemd names', function (): void {
    $output = '';
    Process::fake(function () use (&$output) {
        return Process::result($output);
    });
    $properties = fn (string $load, string $active, string $sub, string $result): string => "Result={$result}\nSubState={$sub}\nLoadState={$load}\nActiveState={$active}\n";

    foreach ([
        [$properties('loaded', 'active', 'running', 'success'), DatasetUnitState::Running],
        [$properties('loaded', 'activating', 'start', 'success'), DatasetUnitState::Running],
        [$properties('loaded', 'deactivating', 'stop', 'success'), DatasetUnitState::Running],
        [$properties('loaded', 'active', 'exited', 'success'), DatasetUnitState::Succeeded],
        [$properties('loaded', 'failed', 'failed', 'exit-code'), DatasetUnitState::Failed],
        [$properties('loaded', 'failed', 'failed', 'oom-kill'), DatasetUnitState::Failed],
        [$properties('loaded', 'failed', 'failed', 'timeout'), DatasetUnitState::TimedOut],
        [$properties('loaded', 'inactive', 'dead', 'success'), DatasetUnitState::Lost],
        [$properties('not-found', 'active', 'running', 'success'), DatasetUnitState::Lost],
    ] as [$output, $expected]) {
        expect(app(DatasetSandbox::class)->state('c'))->toBe($expected, $output);
    }

    Process::assertRan(fn ($process) => implode(' ', $process->command) === 'incus exec c -- systemctl show yak-data --property=LoadState,ActiveState,SubState,Result');

    $output = "LoadState=loaded\n";
    expect(fn () => app(DatasetSandbox::class)->state('c'))->toThrow(DatasetCommandFailed::class, 'read download state');
});

it('calls a unit lost only on a real answer and asks again after any other failure', function (): void {
    $error = '';
    Process::fake(function () use (&$error) {
        return Process::result('', $error, 1);
    });

    foreach (['Error: Instance is not running', 'Error: Failed to fetch instance "c" in project "default": Instance not found'] as $error) {
        expect(app(DatasetSandbox::class)->state('c'))->toBe(DatasetUnitState::Lost, $error);
    }

    foreach (['Failed to connect to bus: No such file or directory', 'Error: dial unix /var/lib/incus/unix.socket: connect: connection refused'] as $error) {
        expect(fn () => app(DatasetSandbox::class)->state('c'))->toThrow(DatasetCommandFailed::class);
    }
});

it('returns the last 4,000 characters of the output, redacted before the cut', function (): void {
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=abcdefghij');
    $secrets = DatasetSecrets::for(dataSetupConfig());
    $log = str_repeat('x', 5000) . 'abcdefghij' . str_repeat('y', 3977) . "\xC3\x28 \e[31mred\e[0m\x07\tend\n";
    Process::fake(['*' => Process::result($log)]);

    $tail = app(DatasetSandbox::class)->outputTail('c', $secrets);

    expect(mb_strlen($tail))->toBe(4000)
        ->and(mb_check_encoding($tail, 'UTF-8'))->toBeTrue()
        ->and($tail)->toStartWith('cted]yyy')->toEndWith("[31mred[0m\tend\n")->not->toContain('abcde')->not->toContain('fghij')->not->toContain("\e")->not->toContain("\x07");
    Process::assertRan(fn ($process) => implode(' ', $process->command) === 'incus exec c -- tail -c 65536 /var/log/yak-data.log');
});

it('has no output before the log exists, and fails on any other error without the login', function (): void {
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=hunter22');
    $secrets = DatasetSecrets::for(dataSetupConfig());
    $error = 'tail: cannot open the log for reading: No such file or directory';
    Process::fake(function () use (&$error) {
        return Process::result('', $error, 1);
    });

    expect(app(DatasetSandbox::class)->outputTail('c', $secrets))->toBe('');

    $error = 'denied for hunter22 and sekrit-value';
    expect(fn () => app(DatasetSandbox::class)->outputTail('c', $secrets))
        ->toThrow(DatasetCommandFailed::class, 'Dataset read download output failed (exit 1): denied for [redacted] and [redacted]');
});

it('fingerprints every file by path, size and time, also with line breaks in a name', function (): void {
    Process::fake(['*' => Process::result(str_repeat('ab', 32) . "  -\n")]);

    expect(app(DatasetSandbox::class)->fingerprint('c'))->toBe(str_repeat('ab', 32));
    [$process] = ranProcesses();
    $listing = $process->command[6];
    expect(array_slice($process->command, 0, 6))->toBe(['incus', 'exec', 'c', '--', 'bash', '-c'])
        ->and($process->timeout)->toBe(700)
        ->and($listing)->toContain(' find /data/volume -mindepth 1 ');

    $folder = sys_get_temp_dir() . '/yak-fingerprint-' . bin2hex(random_bytes(6));
    mkdir($folder . '/sub', recursive: true);
    $write = function (string $name, int $time) use ($folder): void {
        file_put_contents("{$folder}/{$name}", 'x');
        touch("{$folder}/{$name}", $time);
    };
    $run = function () use ($listing, $folder): string {
        $command = new SymfonyProcess(['bash', '-c', str_replace('/data/volume', $folder, $listing)]);
        $command->mustRun();

        return $command->getOutput();
    };

    try {
        $write("a\nb", 1000000000);
        $write('a', 1000000000);
        $first = $run();
        rename("{$folder}/a\nb", "{$folder}/a\tb");
        $renamed = $run();
        touch("{$folder}/a", 1000000001);

        expect($first)->toMatch('/^[0-9a-f]{64}  -\n$/')
            ->and($renamed)->not->toBe($first)
            ->and($run())->not->toBe($renamed);
    } finally {
        (new SymfonyProcess(['rm', '-rf', $folder]))->mustRun();
    }
});

it('has no fingerprint for an empty volume and fails when there is no hash', function (): void {
    $result = Process::result(hash('sha256', '') . "  -\n");
    Process::fake(function () use (&$result) {
        return $result;
    });

    expect(app(DatasetSandbox::class)->fingerprint('c'))->toBeNull();

    foreach ([Process::result("not a hash\n"), Process::result(str_repeat('a', 64), 'find: permission denied for sekrit-value', 1)] as $result) {
        expect(fn () => app(DatasetSandbox::class)->fingerprint('c'))
            ->toThrow(fn (DatasetCommandFailed $failure) => expect($failure->getMessage())->toContain('fingerprint')->not->toContain('sekrit-value'));
    }
});

it('stops cleanly, and forces the stop only when the clean stop fails', function (string $cleanStop, array $expected): void {
    Process::fake(fn (PendingProcess $process) => match (true) {
        in_array('--force', $process->command, true) => Process::result(),
        default => Process::result('', $cleanStop, $cleanStop === '' ? 0 : 1),
    });

    app(DatasetSandbox::class)->stop('c');

    expect(dataSetupTimeouts())->toBe($expected);
})->with([
    'stops' => ['', ['incus stop c --timeout 60' => 90]],
    'already stopped' => ['Error: The instance is already stopped', ['incus stop c --timeout 60' => 90]],
    'gone' => ['Error: Instance not found', ['incus stop c --timeout 60' => 90]],
    'fails' => ['Error: timeout', ['incus stop c --timeout 60' => 90, 'incus stop c --force' => 60]],
]);

it('forces the stop after a hanging clean stop', function (): void {
    $commands = [];
    Process::fake(function (PendingProcess $process) use (&$commands) {
        $commands[] = implode(' ', $process->command);

        return in_array('--force', $process->command, true) ? Process::result() : dataSetupTimeout();
    });

    app(DatasetSandbox::class)->stop('c');

    expect($commands)->toBe(['incus stop c --timeout 60', 'incus stop c --force']);
});

it('fails when a sandbox cannot be stopped or deleted, but not when it is gone', function (): void {
    $error = 'Error: Failed to fetch instance "c" in project "default": Instance not found';
    Process::fake(function () use (&$error) {
        return Process::result('', $error, 1);
    });

    app(DatasetSandbox::class)->remove('c');

    $error = 'Error: connection refused';
    expect(fn () => app(DatasetSandbox::class)->remove('c'))->toThrow(DatasetCommandFailed::class, 'delete')
        ->and(fn () => app(DatasetSandbox::class)->stop('c'))->toThrow(DatasetCommandFailed::class, 'stop');
});

it('turns a timed out command into a command failure with exit code 124', function (string $method): void {
    Process::fake(fn () => dataSetupTimeout());

    expect(fn () => app(DatasetSandbox::class)->{$method}('c'))
        ->toThrow(fn (DatasetCommandFailed $failure) => expect($failure->getCode())->toBe(124));
})->with(['state', 'remove', 'fingerprint']);
