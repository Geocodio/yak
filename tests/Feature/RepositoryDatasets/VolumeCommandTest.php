<?php

use App\Exceptions\DatasetCommandFailed;
use App\Services\Datasets\DatasetVolumes;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['yak.sandbox.incus_pool' => 'tank', 'yak.datasets.s3.secret' => 'sekrit-value']);
    $this->volumes = app(DatasetVolumes::class);
});

it('sends each operation as an exact argument list with closed input and its time limit', function () {
    $sent = [];
    Process::fake(function ($process) use (&$sent) {
        $sent[] = [$process->command, $process->timeout, $process->input];

        return Process::result();
    });

    $this->volumes->createVolume('v', 700);
    $this->volumes->createVolume('v', null);
    $this->volumes->resizeVolume('v', 5);
    $this->volumes->snapshot('v', 's');
    $this->volumes->deleteSnapshot('v', 's');
    $this->volumes->deleteVolume('v');
    $this->volumes->deleteVolumeUnlessInUse('v');
    $this->volumes->clone('v', 's', 'c');
    $this->volumes->attach('box', 'c', '/data/geo');
    $this->volumes->detach('box');
    $this->volumes->instanceStatus('box');
    $this->volumes->giveToSandboxUser('box', '/data/volume');
    $this->volumes->claimMountForSandboxUser('box', '/data/geo');

    expect($sent)->toBe(array_map(fn (array $expected): array => [...$expected, ''], [
        [['incus', 'storage', 'volume', 'create', 'tank', 'v', 'size=700GiB'], 30],
        [['incus', 'storage', 'volume', 'create', 'tank', 'v'], 30],
        [['incus', 'storage', 'volume', 'set', 'tank', 'v', 'size=5GiB'], 120],
        [['incus', 'storage', 'volume', 'snapshot', 'create', 'tank', 'v', 's'], 120],
        [['incus', 'storage', 'volume', 'snapshot', 'delete', 'tank', 'v', 's'], 120],
        [['incus', 'storage', 'volume', 'delete', 'tank', 'v'], 120],
        [['incus', 'storage', 'volume', 'delete', 'tank', 'v'], 120],
        [['incus', 'storage', 'volume', 'copy', 'tank/v/s', 'tank/c'], 120],
        [['incus', 'config', 'device', 'add', 'box', 'data', 'disk', 'pool=tank', 'source=c', 'path=/data/geo'], 30],
        [['incus', 'config', 'device', 'remove', 'box', 'data'], 30],
        [['incus', 'info', 'box'], 30],
        [['incus', 'exec', 'box', '--', 'chown', 'yak:yak', '/data/volume'], 30],
        [['incus', 'exec', 'box', '--', 'sh', '-c', '[ "$(stat -c %U:%a "$1")" = yak:775 ] || { chown yak:yak "$1" && chmod 775 "$1"; }', 'sh', '/data/geo'], 30],
    ]));
});

it('writes the git exclude pattern as the sandbox user, once, on a line of its own', function () {
    Process::fake();

    $this->volumes->excludeFromGit('box', '/workspace', '/data');

    $command = ranProcesses()[0]->command;
    expect(array_slice($command, 0, 15))->toBe(['incus', 'exec', 'box', '--cwd', '/workspace', '--env', 'HOME=/home/yak', '--', 'setpriv', '--reuid=1001', '--regid=1001', '--init-groups', '--', 'sh', '-c'])
        ->and($command[15])->toContain('[ -d .git ] || exit 0')->toContain('grep -qxF')->toContain('tail -c1')
        ->and(array_slice($command, 16))->toBe(['sh', '/data']);

    // The script itself, in a checkout whose exclude file has no final newline.
    $folder = sys_get_temp_dir() . '/yak-exclude-' . bin2hex(random_bytes(6));
    mkdir("{$folder}/.git/info", recursive: true);
    file_put_contents("{$folder}/.git/info/exclude", '*.log');

    try {
        foreach (range(1, 2) as $run) {
            (new Symfony\Component\Process\Process(['sh', '-c', $command[15], 'sh', '/data'], $folder))->mustRun();
        }

        expect(file_get_contents("{$folder}/.git/info/exclude"))->toBe("*.log\n/data\n");
    } finally {
        (new Symfony\Component\Process\Process(['rm', '-rf', $folder]))->mustRun();
    }
});

it('accepts the error that says the wanted state is already there', function (string $method, array $arguments, string $error) {
    Process::fake(fn () => Process::result('', $error, 1));

    expect($this->volumes->{$method}(...$arguments))->toBe($method === 'deleteVolumeUnlessInUse' ? true : null);
})->with([
    'snapshot gone' => ['deleteSnapshot', ['v', 's'], 'Error: Storage volume snapshot not found'],
    'volume gone' => ['deleteVolume', ['v'], 'Error: Storage volume not found'],
    'volume gone, delete unless in use' => ['deleteVolumeUnlessInUse', ['v'], 'Error: Storage volume not found'],
    'no disk' => ['detach', ['box'], 'Error: Device "data" doesn\'t exist'],
    'snapshot of an earlier run' => ['snapshot', ['v', 's', true], 'Error: Snapshot "s" already in use'],
]);

it('throws on every other failure, with the storage login hidden', function (string $method, array $arguments, string $error) {
    Process::fake(fn () => Process::result('', "{$error} sekrit-value", 1));

    expect(fn () => $this->volumes->{$method}(...$arguments))->toThrow(function (DatasetCommandFailed $failure) use ($error) {
        expect($failure->getMessage())->toContain("(exit 1): {$error} [redacted]")->not->toContain('sekrit-value');
    });
})->with([
    'a snapshot that must not exist' => ['snapshot', ['v', 's'], 'Error: Snapshot "s" already in use'],
    'a new volume' => ['createVolume', ['v', 5], 'Error: pool full'],
    'a delete unless in use' => ['deleteVolumeUnlessInUse', ['v'], 'Error: pool full'],
]);

it('reports a volume in use instead of deleting it', function () {
    Process::fake(fn () => Process::result('', 'Error: The storage volume is still in use', 1));

    expect($this->volumes->deleteVolumeUnlessInUse('v'))->toBeFalse();
});

it('gives a volume that exists the new size, or removes its limit', function (?int $size, string $expected) {
    Process::fake(fn ($process) => in_array('create', $process->command, true) ? Process::result('', 'Error: Volume by that name already exists', 1) : Process::result());

    $this->volumes->createVolume('v', $size);

    expect(ranProcessCommands()[1])->toBe($expected);
})->with([
    'resize' => [80, 'incus storage volume set tank v size=80GiB'],
    'no limit' => [null, 'incus storage volume unset tank v size'],
]);

it('turns a timeout into a failure with exit code 124, and into no answer for a read', function () {
    Process::fake(fn () => throw new ProcessTimedOutException(
        new Symfony\Component\Process\Exception\ProcessTimedOutException(new Symfony\Component\Process\Process(['x']), 1),
        new ProcessResult(new Symfony\Component\Process\Process(['x'])),
    ));

    expect(fn () => $this->volumes->snapshot('v', 's'))->toThrow(DatasetCommandFailed::class, '(exit 124): The command timed out.')
        ->and($this->volumes->usedBytes('v'))->toBeNull()
        ->and($this->volumes->instanceState('box'))->toBeNull();
});

it('reads the used bytes of a volume, or nothing without a usable answer', function (string $output, int $exitCode, ?int $used) {
    Process::fake(fn () => Process::result($output, '', $exitCode));

    expect($this->volumes->usedBytes('v'))->toBe($used)
        ->and(ranProcessCommands())->toBe(['incus query /1.0/storage-pools/tank/volumes/custom/v/state']);
})->with([
    'an answer' => ['{"usage":{"total":0,"used":24576}}', 0, 24576],
    'a failure' => ['{"usage":{"used":1}}', 1, null],
    'no JSON' => ['not json', 0, null],
]);

it('counts the whole free gibibytes of the pool, or nothing without an answer', function (string $output, ?int $free) {
    Process::fake(fn () => Process::result($output));

    expect($this->volumes->poolFreeGigabytes())->toBe($free);
})->with([
    'rounded down' => ["space used: \"1073741824\"\ntotal space: \"4294967295\"\n", 2],
    'never below zero' => ["space used: 4294967296\ntotal space: 1073741824\n", 0],
    'no total' => ["space used: 1\n", null],
]);

it('lists the custom volumes that have a name and a creation time', function () {
    Process::fake(fn () => Process::result(json_encode([
        ['type' => 'custom', 'name' => 'a', 'created_at' => '2026-12-14T08:00:00Z'],
        ['type' => 'container', 'name' => 'b', 'created_at' => '2026-12-14T08:00:00Z'],
        ['type' => 'custom', 'name' => 'c'],
        ['type' => 'custom', 'created_at' => '2026-12-14T08:00:00Z'],
    ])));

    $volumes = $this->volumes->customVolumes();

    expect(array_column($volumes, 'name'))->toBe(['a'])
        ->and($volumes[0]['created_at']->toIso8601ZuluString())->toBe('2026-12-14T08:00:00Z');
});
