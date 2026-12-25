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
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Sleep::fake();
    config([
        'yak.sandbox.incus_pool' => 'tank',
        'yak.datasets.fetch_timeout_minutes' => 720,
        'yak.datasets.s3' => ['endpoint' => 'https://storage.test', 'region' => 'us-east-1', 'bucket' => 'datasets', 'access_key' => 'AKIATESTKEY', 'secret' => 'sekrit-value', 'use_path_style_endpoint' => true],
    ]);
    $this->repository = Repository::factory()->create(['slug' => 'acme-app', 'sandbox_snapshot' => 'yak-tpl-acme-app/ready-v1']);
    $this->dataset = Dataset::factory()->command()->create(['repository_id' => $this->repository->id, 'volume_name' => 'yak-data-acme-app', 'size_cap_gb' => 50]);
    $this->config = DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data/geo', 'command' => 'make download', 'secrets' => ['DATA_TOKEN']]);
    $this->sandbox = app(DatasetSandbox::class);
});

afterEach(function () {
    putenv('YAK_DATASET_SECRET_DATA_TOKEN');
});

/** @return list<PendingProcess> */
function sandboxProcesses(): array
{
    return ranProcesses();
}

function sandboxCommand(PendingProcess $process): string
{
    return implode(' ', (array) $process->command);
}

/** The first recorded process whose command contains the text. */
function sandboxProcess(string $needle): PendingProcess
{
    foreach (sandboxProcesses() as $process) {
        if (str_contains(sandboxCommand($process), $needle)) {
            return $process;
        }
    }

    throw new RuntimeException("No process ran with: {$needle}");
}

function fakeLostUnit(): void
{
    Process::fake(fn (PendingProcess $process) => str_contains(sandboxCommand($process), 'systemctl show')
        ? Process::result("LoadState=not-found\nActiveState=inactive\nSubState=dead\nResult=success\n")
        : Process::result());
}

/** A fake where systemd answers as ready and the checkout prints a commit. */
function fakeReadySandbox(): void
{
    Process::fake(function (PendingProcess $process) {
        $command = sandboxCommand($process);

        return match (true) {
            str_contains($command, 'is-system-running') => Process::result("running\n"),
            str_contains($command, 'git init') => Process::result(str_repeat('a', 40) . "\n"),
            default => Process::result(),
        };
    });
}

it('checks out a private repository with a token that only reads', function () {
    fakeReadySandbox();
    config(['yak.channels.github.installation_id' => 42]);
    // A new name on GitHub makes the visibility unknown.
    $this->repository->update(['github_full_name' => 'acme/app']);
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    $github = $this->mock(AppService::class);
    $github->shouldReceive('installationAccountLogin')->andReturn('acme');
    $github->shouldReceive('listInstallationRepositories')->andReturn([]);
    $github->shouldReceive('installationPermissions')->andReturn(['contents' => 'write', 'workflows' => 'write']);
    $github->shouldReceive('getAgentInstallationToken')->andReturn('ghs_agent');
    $github->shouldReceive('getScopedInstallationToken')->once()->with(42, ['app'], ['contents' => 'read', 'metadata' => 'read'])->andReturn('ghs_reads');

    app(DatasetSandbox::class)->create($this->dataset, $this->repository->refresh(), $this->config);
});

it('creates the sandbox in order and returns the commit', function () {
    fakeReadySandbox();

    $commit = $this->sandbox->create($this->dataset, $this->repository, $this->config);

    $commands = array_map(sandboxCommand(...), sandboxProcesses());
    $at = fn (string $needle): int => (int) array_key_first(array_filter($commands, fn (string $command): bool => str_contains($command, $needle)));

    expect($commit)->toBe(str_repeat('a', 40))
        ->and($at('incus delete --force yak-data-acme-app'))->toBeLessThan($at('incus copy yak-tpl-acme-app/ready-v1 yak-data-acme-app'))
        ->and($at('incus copy'))->toBeLessThan($at('limits.cpu'))
        ->and($at('limits.cpu'))->toBeLessThan($at('storage volume create tank yak-data-acme-app size=50GiB'))
        ->and($at('volume create'))->toBeLessThan($at('device add yak-data-acme-app data disk pool=tank source=yak-data-acme-app path=/data/volume'))
        ->and($at('device add'))->toBeLessThan($at('incus start'))
        ->and($at('incus start'))->toBeLessThan($at('is-system-running'))
        ->and($at('is-system-running'))->toBeLessThan($at('chown yak:yak /data/volume'))
        ->and($at('chown yak:yak /data/volume'))->toBeLessThan($at('git init'));
    expect($commands)->not->toContain(fn (string $command): bool => str_contains($command, 'unset'));
    foreach (sandboxProcesses() as $process) {
        expect($process->input)->toBe('');
    }
});

it('removes private access of a public repository before the first start only', function (bool $isPublic) {
    fakeReadySandbox();
    $this->repository->update(['github_visibility' => $isPublic ? GitHubVisibility::Public : GitHubVisibility::Private]);

    $this->sandbox->create($this->dataset, Repository::find($this->repository->id), $this->config);

    $commands = array_map(sandboxCommand(...), sandboxProcesses());
    $removed = array_keys(array_filter($commands, fn (string $command): bool => str_contains($command, 'file delete yak-data-acme-app/home/yak/mcp-config.json')));
    $started = array_key_first(array_filter($commands, fn (string $command): bool => str_contains($command, 'incus start')));

    expect($removed !== [])->toBe($isPublic);
    if ($isPublic) {
        expect($removed[0])->toBeLessThan($started);
    }
})->with([true, false]);

it('deletes the sandbox when creating it fails', function () {
    Process::fake(fn (PendingProcess $process) => str_contains(sandboxCommand($process), 'incus start') ? Process::result('', 'boom', 1) : Process::result());

    expect(fn () => $this->sandbox->create($this->dataset, $this->repository, $this->config))->toThrow(DatasetCommandFailed::class);

    $deletes = array_filter(array_map(sandboxCommand(...), sandboxProcesses()), fn (string $command): bool => str_contains($command, 'incus delete --force yak-data-acme-app'));
    expect($deletes)->toHaveCount(2);
});

it('checks out the newest default branch commit in every kind of workspace', function (string $setup) {
    $directory = sys_get_temp_dir() . '/yak-checkout-' . bin2hex(random_bytes(4));
    $origin = "{$directory}/origin";
    $work = "{$directory}/work";
    mkdir($work, 0777, true);
    $git = fn (string $path, string $arguments): string => trim((string) shell_exec('git -c user.name=t -c user.email=t@t.test -C ' . escapeshellarg($path) . ' ' . $arguments . ' 2>&1'));

    shell_exec('git init -q -b main ' . escapeshellarg($origin));
    file_put_contents("{$origin}/data.txt", 'one');
    $git($origin, 'add -A');
    $git($origin, 'commit -q -m one');

    if ($setup === 'old checkout with local changes') {
        shell_exec('git clone -q ' . escapeshellarg($origin) . ' ' . escapeshellarg($work));
        file_put_contents("{$origin}/data.txt", 'two');
        $git($origin, 'commit -q -am two');
        file_put_contents("{$work}/data.txt", 'local');
        file_put_contents("{$work}/untracked.txt", 'x');
    } elseif ($setup === 'files but no checkout') {
        file_put_contents("{$work}/leftover.txt", 'x');
    }

    $script = (new ReflectionClassConstant(DatasetSandbox::class, 'CHECKOUT'))->getValue();
    $head = $git($origin, 'rev-parse HEAD');
    $result = Process::run(['sh', '-c', $script, 'sh', $origin, 'main', $work]);

    expect($result->output())->toContain($head)
        ->and(file_get_contents("{$work}/data.txt"))->toBe(file_get_contents("{$origin}/data.txt"))
        ->and(file_exists("{$work}/untracked.txt"))->toBeFalse();

    shell_exec('rm -rf ' . escapeshellarg($directory));
})->with(['old checkout with local changes', 'files but no checkout', 'empty folder']);

it('writes the command and environment through stdin and starts the unit', function () {
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=pa$$"w\\ord`x');
    fakeLostUnit();
    $command = "echo \$HOME \$\$ \"quoted\" 'single'\nmake download \\\n  --verbose %n\n";
    $config = DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data/geo', 'command' => $command, 'secrets' => ['DATA_TOKEN']]);

    $this->sandbox->start($this->dataset, $config, ['1436', '1442']);

    $commandWrite = sandboxProcess('cat > /run/yak-data/command');
    $environmentWrite = sandboxProcess('cat > /run/yak-data/environment');
    $unit = sandboxProcess('systemd-run');

    expect($commandWrite->input)->toBe($command)
        ->and(sandboxCommand($commandWrite))->toContain('chmod 644 /run/yak-data/command')
        ->and(sandboxCommand($environmentWrite))->toContain('umask 077')->toContain('chmod 600 /run/yak-data/environment')
        ->and($environmentWrite->input)->toContain('YAK_DATA_DIR="/data/volume"')->toContain('YAK_DATA_VERSIONS="1436 1442"')->toContain('DATA_TOKEN="pa\$\$\"w\\\\ord\`x"')
        ->and(sandboxCommand($unit))->toBe('incus exec yak-data-acme-app -- systemd-run --unit=yak-data --remain-after-exit -p User=yak -p WorkingDirectory=/workspace -p EnvironmentFile=/run/yak-data/environment -p RuntimeMaxSec=43200 -p StandardOutput=append:/var/log/yak-data.log -p StandardError=append:/var/log/yak-data.log bash -l /run/yak-data/command');

    foreach (sandboxProcesses() as $process) {
        expect(sandboxCommand($process))->not->toContain('pa$$')->not->toContain('make download');
    }
});

it('sends the S3 script through stdin with the store settings and no secret in an argument', function () {
    fakeLostUnit();
    $s3 = DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data/geo', 'prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT']);

    $this->sandbox->start($this->dataset, $s3, []);

    expect(sandboxProcess('cat > /run/yak-data/command')->input)->toBe(file_get_contents(resource_path('scripts/dataset-s3.sh')));
    $environment = sandboxProcess('cat > /run/yak-data/environment')->input;
    expect($environment)->toContain('YAK_DATA_S3_BUCKET="datasets"')->toContain('YAK_DATA_S3_VERSION_KEY="data/acme/CURRENT"')->toContain('AWS_SECRET_ACCESS_KEY="sekrit-value"');
    foreach (sandboxProcesses() as $process) {
        expect(sandboxCommand($process))->not->toContain('sekrit-value');
    }
});

it('reads the unit state by property name', function (string $output, DatasetUnitState $expected) {
    Process::fake(['*' => Process::result($output)]);

    expect($this->sandbox->state('yak-data-acme-app'))->toBe($expected);
    Process::assertRan(fn ($process) => implode(' ', $process->command) === 'incus exec yak-data-acme-app -- systemctl show yak-data --property=LoadState,ActiveState,SubState,Result');
})->with([
    'running' => ["Result=success\nSubState=running\nActiveState=active\nLoadState=loaded\n", DatasetUnitState::Running],
    'exited' => ["LoadState=loaded\nActiveState=active\nSubState=exited\nResult=success\n", DatasetUnitState::Succeeded],
    'exit code' => ["LoadState=loaded\nActiveState=failed\nSubState=failed\nResult=exit-code\n", DatasetUnitState::Failed],
    'killed by a signal' => ["LoadState=loaded\nActiveState=failed\nSubState=failed\nResult=signal\n", DatasetUnitState::Failed],
    'out of memory' => ["LoadState=loaded\nActiveState=failed\nSubState=failed\nResult=oom-kill\n", DatasetUnitState::Failed],
    'timeout' => ["LoadState=loaded\nActiveState=failed\nSubState=failed\nResult=timeout\n", DatasetUnitState::TimedOut],
    'unit unknown' => ["LoadState=not-found\nActiveState=inactive\nSubState=dead\nResult=success\n", DatasetUnitState::Lost],
]);

it('is lost only on a real answer and asks again on any other failure', function (string $stderr, bool $isLost) {
    Process::fake(['*' => Process::result('', $stderr, 1)]);

    if ($isLost) {
        expect($this->sandbox->state('c'))->toBe(DatasetUnitState::Lost);

        return;
    }

    expect(fn () => $this->sandbox->state('c'))->toThrow(DatasetCommandFailed::class);
})->with([
    'stopped' => ['Error: Instance is not running', true],
    'missing' => ['Error: Failed to fetch instance "c" in project "default": Instance not found', true],
    'no bus' => ['Failed to connect to bus: No such file or directory', false],
    'daemon down' => ['Error: Get "http://unix.socket/1.0": dial unix /var/lib/incus/unix.socket: connect: connection refused', false],
]);

it('throws when systemd answers without the four properties', function () {
    Process::fake(['*' => Process::result("LoadState=loaded\n")]);

    $this->sandbox->state('c');
})->throws(DatasetCommandFailed::class);

it('returns the redacted end of the output, cutting after redaction', function () {
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=hunter2hunter2');
    $secrets = DatasetSecrets::for($this->config);
    $log = str_repeat('x', 5000) . "\xC3\x28 bad bytes \e[31mred\e[0m\x07 hunter2hunter2 user:pw https://bob:hunter2hunter2@host/x";
    Process::fake(['*' => Process::result($log)]);

    $tail = $this->sandbox->outputTail('c', $secrets);

    expect(mb_strlen($tail))->toBeLessThanOrEqual(4000)
        ->and($tail)->not->toContain('hunter2')->toContain('[redacted]')->not->toContain("\e")->not->toContain("\x07")
        ->and(mb_check_encoding($tail, 'UTF-8'))->toBeTrue();
    Process::assertRan(fn ($process) => implode(' ', $process->command) === 'incus exec c -- tail -c 65536 /var/log/yak-data.log');
});

it('redacts a login that sits on the cut', function () {
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=abcdefghij');
    Process::fake(['*' => Process::result(str_repeat('y', 3995) . 'abcdefghij' . 'zzzzz')]);

    expect($this->sandbox->outputTail('c', DatasetSecrets::for($this->config)))->not->toContain('abcde')->not->toContain('fghij');
});

it('returns an empty output when no log exists yet', function () {
    Process::fake(['*' => Process::result('', 'tail: cannot open ‘/var/log/yak-data.log’ for reading: No such file or directory', 1)]);

    expect($this->sandbox->outputTail('c', DatasetSecrets::for($this->config)))->toBe('');
});

it('fingerprints the volume with NUL separated records and null for an empty one', function () {
    Process::fake(['*' => Process::result(str_repeat('ab', 32) . "  -\n")]);

    expect($this->sandbox->fingerprint('c'))->toBe(str_repeat('ab', 32));
    $command = sandboxCommand(sandboxProcess('find'));
    expect($command)->toContain('set -o pipefail')->toContain('-printf')->toContain('sort -z')->toContain('sha256sum');

    Process::fake(['*' => Process::result(hash('sha256', '') . "  -\n")]);
    expect($this->sandbox->fingerprint('c'))->toBeNull();
});

it('fails the fingerprint when find fails', function () {
    Process::fake(['*' => Process::result('', 'find: permission denied', 1)]);

    $this->sandbox->fingerprint('c');
})->throws(DatasetCommandFailed::class);

it('lists the real fingerprint pipeline the same way for names with line breaks', function () {
    if (! str_contains((string) shell_exec('find --version 2>&1'), 'GNU')) {
        $this->markTestSkipped('Needs GNU find.');
    }

    $directory = sys_get_temp_dir() . '/yak-fingerprint-' . bin2hex(random_bytes(4));
    mkdir($directory);
    touch("{$directory}/a\nb", 1000000000);
    touch("{$directory}/a\tb", 1000000000);
    touch("{$directory}/a", 1000000000);
    $pipeline = 'set -o pipefail; find ' . $directory . " -mindepth 1 ! -type d -printf '%P\\t%s\\t%T@\\0' | LC_ALL=C sort -z | sha256sum";

    $first = Process::run(['bash', '-c', $pipeline])->output();
    unlink("{$directory}/a\nb");
    touch("{$directory}/b", 1000000000);
    $second = Process::run(['bash', '-c', $pipeline])->output();

    expect($first)->not->toBe($second)->and($first)->toMatch('/^[0-9a-f]{64}  -\n$/');
    shell_exec('rm -rf ' . escapeshellarg($directory));
});

it('removes a sandbox that does not exist without failing, and fails on other errors', function () {
    Process::fake(['*' => Process::result('', 'Error: Failed to fetch instance "c" in project "default": Instance not found', 1)]);
    $this->sandbox->remove('c');

    Process::fake(['*' => Process::result('', 'Error: connection refused', 1)]);
    expect(fn () => $this->sandbox->remove('c'))->toThrow(DatasetCommandFailed::class);
});

it('accepts a stopped sandbox when stopping', function () {
    Process::fake(['*' => Process::result('', 'Error: The instance is already stopped', 1)]);
    $this->sandbox->stop('c');
    Process::assertRanTimes(fn ($process) => true, 1);
});

it('forces the stop when the clean stop fails', function () {
    Process::fake([
        "*'--force'*" => Process::result(),
        '*' => Process::result('', 'Error: timeout', 1),
    ]);
    $this->sandbox->stop('c');
    Process::assertRan(fn ($process) => implode(' ', $process->command) === 'incus stop c --timeout 60');
    Process::assertRan(fn ($process) => implode(' ', $process->command) === 'incus stop c --force');
});

it('names a sandbox from the volume name and keeps long names apart', function () {
    $short = Dataset::factory()->make(['volume_name' => 'yak-data-acme-app']);
    $one = Dataset::factory()->make(['volume_name' => 'yak-data-' . str_repeat('a', 80) . '-one']);
    $two = Dataset::factory()->make(['volume_name' => 'yak-data-' . str_repeat('a', 80) . '-two']);

    expect($this->sandbox->name($short))->toBe('yak-data-acme-app')
        ->and(strlen($this->sandbox->name($one)))->toBeLessThanOrEqual(63)
        ->and($this->sandbox->name($one))->not->toBe($this->sandbox->name($two))
        ->and($this->sandbox->name($one))->toBe($this->sandbox->name($one))
        ->and($this->sandbox->name($one))->toMatch('/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?\z/');
});

it('keeps a login out of the failure message', function () {
    config(['yak.datasets.s3.secret' => 'sekrit-value']);
    Process::fake(['*' => Process::result('', 'denied for sekrit-value', 1)]);

    try {
        $this->sandbox->fingerprint('c');
        $this->fail('expected a failure');
    } catch (DatasetCommandFailed $failure) {
        expect($failure->getMessage())->not->toContain('sekrit-value');
    }
});

it('runs the S3 script against a fake aws command', function (string $versionKeyContent, bool $hasAws, int $exitCode, string $message) {
    $directory = sys_get_temp_dir() . '/yak-s3-' . bin2hex(random_bytes(4));
    mkdir("{$directory}/bin", 0777, true);
    $record = "{$directory}/calls";
    if ($hasAws) {
        file_put_contents("{$directory}/bin/aws", "#!/bin/sh\nif [ \"\$2\" = cp ]; then printf '%s' \"\$FAKE_VERSION\"; exit 0; fi\necho \"\$@\" >> \"\$FAKE_RECORD\"\n");
        chmod("{$directory}/bin/aws", 0755);
    }

    $result = Process::env([
        'PATH' => $hasAws ? "{$directory}/bin:/usr/bin:/bin" : '/usr/bin:/bin', 'FAKE_VERSION' => $versionKeyContent, 'FAKE_RECORD' => $record,
        'YAK_DATA_DIR' => '/data/volume', 'YAK_DATA_S3_BUCKET' => 'datasets', 'YAK_DATA_S3_ENDPOINT' => 'https://storage.test',
        'YAK_DATA_S3_REGION' => 'us-east-1', 'YAK_DATA_S3_PREFIX' => 'data/acme', 'YAK_DATA_S3_VERSION_KEY' => 'data/acme/CURRENT',
    ])->run(['/bin/bash', resource_path('scripts/dataset-s3.sh')]);

    expect($result->exitCode())->toBe($exitCode)->and($result->errorOutput())->toContain($message);
    if ($exitCode === 0) {
        expect(file_get_contents($record))->toContain('s3 sync s3://datasets/data/acme/v7/ /data/volume/ --delete');
    }
    shell_exec('rm -rf ' . escapeshellarg($directory));
})->with([
    'syncs the version' => ["v7\nignored", true, 0, ''],
    'no aws' => ['v7', false, 1, 'AWS command line tool'],
    'bad version' => ['bad version!', true, 1, '1 to 64 letters'],
    'empty version' => ['', true, 1, '1 to 64 letters'],
]);

it('fails create and deletes the sandbox when the credential clean-up fails', function () {
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    Process::fake(function (PendingProcess $process) {
        $command = sandboxCommand($process);

        return match (true) {
            str_contains($command, 'is-system-running') => Process::result("running\n"),
            str_contains($command, 'git init') => Process::result(str_repeat('a', 40) . "\n"),
            str_contains($command, 'gh-token') => Process::result('', 'still there', 1),
            default => Process::result(),
        };
    });

    expect(fn () => $this->sandbox->create($this->dataset, $this->repository, $this->config))->toThrow(DatasetCommandFailed::class, 'clear git credentials');

    expect(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, 'incus delete --force yak-data-acme-app')))->toHaveCount(2);
});

it('keeps the checkout error when the clean-up fails too, and the original error when the delete fails', function () {
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);
    $deletes = 0;
    Process::fake(function (PendingProcess $process) use (&$deletes) {
        $command = sandboxCommand($process);
        $deletes += str_contains($command, 'incus delete') ? 1 : 0;

        return match (true) {
            str_contains($command, 'is-system-running') => Process::result("running\n"),
            str_contains($command, 'git init') => Process::result('', 'fetch failed', 1),
            str_contains($command, 'gh-token') => Process::result('', 'cleanup failed', 1),
            str_contains($command, 'incus delete') && $deletes > 1 => Process::result('', 'Error: busy', 1),
            default => Process::result(),
        };
    });

    expect(fn () => $this->sandbox->create($this->dataset, $this->repository, $this->config))->toThrow(DatasetCommandFailed::class, 'fetch failed');
});

it('turns a timed out process into a command failure', function () {
    $timeout = fn () => Process::fake(fn () => throw new ProcessTimedOutException(
        new Symfony\Component\Process\Exception\ProcessTimedOutException(new Symfony\Component\Process\Process(['x']), 1),
        new ProcessResult(new Symfony\Component\Process\Process(['x'])),
    ));

    $timeout();
    expect(fn () => $this->sandbox->state('c'))->toThrow(DatasetCommandFailed::class);
    expect(fn () => $this->sandbox->remove('c'))->toThrow(DatasetCommandFailed::class);
    expect(fn () => $this->sandbox->fingerprint('c'))->toThrow(DatasetCommandFailed::class);
    expect(fn () => $this->sandbox->create($this->dataset, $this->repository, $this->config))->toThrow(DatasetCommandFailed::class);
});

it('goes on to the forced stop when the clean stop times out', function () {
    Process::fake(function (PendingProcess $process) {
        if (str_contains(sandboxCommand($process), '--timeout')) {
            throw new ProcessTimedOutException(
                new Symfony\Component\Process\Exception\ProcessTimedOutException(new Symfony\Component\Process\Process(['x']), 1),
                new ProcessResult(new Symfony\Component\Process\Process(['x'])),
            );
        }

        return Process::result();
    });

    $this->sandbox->stop('c');

    Process::assertRan(fn ($process) => implode(' ', $process->command) === 'incus stop c --force');
});

it('builds the environment before touching the sandbox and leaves a running unit alone', function () {
    putenv("YAK_DATASET_SECRET_DATA_TOKEN=two\nlines");
    Process::fake();

    expect(fn () => $this->sandbox->start($this->dataset, $this->config, []))->toThrow(RuntimeException::class);
    Process::assertNothingRan();

    putenv('YAK_DATASET_SECRET_DATA_TOKEN=fine');
    Process::fake(['*' => Process::result("LoadState=loaded\nActiveState=active\nSubState=running\nResult=success\n")]);
    $this->sandbox->start($this->dataset, $this->config, []);

    expect(ranProcessCommands())->toHaveCount(1);
});

it('runs the S3 form in the trusted base template with no checkout, no git credentials and no login shell', function () {
    config(['yak.sandbox.base_template' => 'yak-base', 'yak.sandbox.snapshot_name' => 'ready']);
    Process::fake(fn (PendingProcess $process) => match (true) {
        str_contains(sandboxCommand($process), 'snapshot list') => Process::result("ready,2026-12-01 00:00:00,\n"),
        str_contains(sandboxCommand($process), 'is-system-running') => Process::result("running\n"),
        default => Process::result(),
    });
    $s3 = DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data/geo', 'prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT']);

    $commit = $this->sandbox->create($this->dataset, $this->repository, $s3);

    $commands = array_map(sandboxCommand(...), sandboxProcesses());
    expect($commit)->toBeNull()
        ->and($commands)->toContain('incus copy yak-base/ready yak-data-acme-app');
    foreach ($commands as $command) {
        expect($command)->not->toContain('yak-tpl-acme-app')->not->toContain('git init')->not->toContain('gh-token')->not->toContain('credential');
    }

    fakeLostUnit();
    $this->sandbox->start($this->dataset, $s3, []);
    expect(sandboxCommand(sandboxProcess('systemd-run')))->toContain('WorkingDirectory=/tmp')->toEndWith('bash /run/yak-data/command')->not->toContain('/workspace')->not->toContain('-l');
});

it('falls back to the base template itself when it has no snapshot of that name', function () {
    config(['yak.sandbox.base_template' => 'yak-base', 'yak.sandbox.snapshot_name' => 'ready']);
    Process::fake(fn (PendingProcess $process) => match (true) {
        str_contains(sandboxCommand($process), 'is-system-running') => Process::result("running\n"),
        default => Process::result(),
    });
    $s3 = DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data/geo', 'prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT']);

    $this->sandbox->create($this->dataset, $this->repository, $s3);

    expect(ranProcessCommands())->toContain('incus copy yak-base yak-data-acme-app');
});

it('clears git credentials for a public repository too', function () {
    fakeReadySandbox();
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);

    $this->sandbox->create($this->dataset, Repository::find($this->repository->id), $this->config);

    expect(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, 'gh-token')))->not->toBeEmpty();
});

it('proves the credentials are gone by the exit status of git config', function (string $setup, int $exitCode) {
    $home = sys_get_temp_dir() . '/yak-home-' . bin2hex(random_bytes(4));
    mkdir($home . '/.config/yak', 0777, true);
    file_put_contents($home . '/.config/yak/gh-token', 'token');
    $setup === 'helper' && shell_exec('HOME=' . escapeshellarg($home) . ' git config --global credential.https://github.com.helper foo');
    $setup === 'broken' && file_put_contents($home . '/.gitconfig', "[broken\n");
    $script = str_replace('/home/yak', $home, (new ReflectionClassConstant(DatasetSandbox::class, 'CLEAR_CREDENTIALS'))->getValue());

    $result = Process::env(['HOME' => $home, 'GIT_CONFIG_NOSYSTEM' => '1'])->run(['sh', '-c', $script]);

    expect($result->exitCode())->toBe($exitCode)->and(file_exists($home . '/.config/yak/gh-token'))->toBeFalse();
    shell_exec('rm -rf ' . escapeshellarg($home));
})->with([['nothing set', 0], ['helper', 0], ['broken', 1]]);

it('turns a timeout of the sandbox manager into a command failure and deletes the sandbox', function () {
    $manager = Mockery::mock(IncusSandboxManager::class);
    $manager->shouldReceive('resolveSource')->andReturn('yak-tpl-acme-app/ready-v1');
    $manager->shouldReceive('removePrivateAccess')->andThrow(new ProcessTimedOutException(
        new Symfony\Component\Process\Exception\ProcessTimedOutException(new Symfony\Component\Process\Process(['x']), 1),
        new ProcessResult(new Symfony\Component\Process\Process(['x'])),
    ));
    Process::fake();
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);

    expect(fn () => (new DatasetSandbox(app(DatasetVolumes::class), $manager))->create($this->dataset, Repository::find($this->repository->id), $this->config))
        ->toThrow(DatasetCommandFailed::class, 'timed out');

    expect(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, 'incus delete --force yak-data-acme-app')))->toHaveCount(2);
});

it('turns a timeout of the copy into a command failure and deletes the sandbox', function () {
    Process::fake(fn (PendingProcess $process) => str_contains(sandboxCommand($process), 'incus copy')
        ? throw new ProcessTimedOutException(
            new Symfony\Component\Process\Exception\ProcessTimedOutException(new Symfony\Component\Process\Process(['x']), 1),
            new ProcessResult(new Symfony\Component\Process\Process(['x'])),
        )
        : Process::result());

    expect(fn () => $this->sandbox->create($this->dataset, $this->repository, $this->config))->toThrow(DatasetCommandFailed::class, 'timed out');

    expect(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, 'incus delete --force yak-data-acme-app')))->toHaveCount(2);
});
