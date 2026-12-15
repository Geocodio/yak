<?php

use App\Exceptions\DatasetCommandFailed;
use App\Services\Datasets\DatasetVolumes;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['yak.sandbox.incus_pool' => 'tank', 'yak.datasets.s3.secret' => 'sekrit-value']);
});

it('builds the exact argv for each operation', function (string $method, array $arguments, string $expected) {
    Process::fake();

    app(DatasetVolumes::class)->{$method}(...$arguments);

    Process::assertRan(fn ($process) => implode(' ', $process->command) === $expected);
})->with([
    'create sized' => ['createVolume', ['yak-data-a', 700], 'incus storage volume create tank yak-data-a size=700GiB'],
    'create unsized' => ['createVolume', ['yak-data-a', null], 'incus storage volume create tank yak-data-a'],
    'snapshot' => ['snapshot', ['yak-data-a', 'v1'], 'incus storage volume snapshot create tank yak-data-a v1'],
    'delete snapshot' => ['deleteSnapshot', ['yak-data-a', 'v1'], 'incus storage volume snapshot delete tank yak-data-a v1'],
    'delete volume' => ['deleteVolume', ['yak-data-a'], 'incus storage volume delete tank yak-data-a'],
    'clone' => ['clone', ['yak-data-a', 'v1', 'yak-clone-thread-3'], 'incus storage volume copy tank/yak-data-a/v1 tank/yak-clone-thread-3'],
    'attach' => ['attach', ['c1', 'vol', '/data/geo'], 'incus config device add c1 data disk pool=tank source=vol path=/data/geo'],
    'attach read only' => ['attach', ['c1', 'vol', '/data/geo', true], 'incus config device add c1 data disk pool=tank source=vol path=/data/geo readonly=true'],
    'detach' => ['detach', ['c1'], 'incus config device remove c1 data'],
]);

it('tolerates already exists and not found', function (string $method, array $arguments, string $stderr) {
    Process::fake(['*' => Process::result('', $stderr, 1)]);

    app(DatasetVolumes::class)->{$method}(...$arguments);

    expect(true)->toBeTrue();
})->with([
    ['deleteSnapshot', ['v', 'v1'], 'Error: Storage volume snapshot not found'],
    ['deleteVolume', ['v'], 'Error: Storage volume not found'],
    ['detach', ['c1'], 'Error: Device “data” doesn\'t exist'],
]);

it('gives an existing volume the new size, or no limit', function (?int $size, string $expected) {
    Process::fake([
        "*'create'*" => Process::result('', 'Error: Volume by that name already exists', 1),
        '*' => Process::result(),
    ]);

    app(DatasetVolumes::class)->createVolume('v', $size);

    Process::assertRan(fn ($process) => implode(' ', $process->command) === $expected);
})->with([
    'resize' => [80, 'incus storage volume set tank v size=80GiB'],
    'unlimited' => [null, 'incus storage volume unset tank v size'],
]);

it('closes stdin for every command', function () {
    Process::fake();

    app(DatasetVolumes::class)->snapshot('v', 'v1');
    app(DatasetVolumes::class)->volumeExists('v');

    foreach (ranProcesses() as $process) {
        expect($process->input)->toBe('');
    }
});

it('resizes a volume and hands a path to the sandbox user', function () {
    Process::fake();

    app(DatasetVolumes::class)->resizeVolume('v', 700);
    app(DatasetVolumes::class)->giveToSandboxUser('c1', '/data/volume');

    expect(ranProcessCommands())->toBe(['incus storage volume set tank v size=700GiB', 'incus exec c1 -- chown yak:yak /data/volume']);
});

it('reads the used bytes of a volume, or null without an answer', function () {
    Process::fake(["*'incus' 'query' '/1.0/storage-pools/tank/volumes/custom/v/state'" => Process::sequence()
        ->push('{"usage":{"total":0,"used":24576}}')
        ->push('', 1)
        ->push('not json'),
    ]);

    $volumes = app(DatasetVolumes::class);

    expect($volumes->usedBytes('v'))->toBe(24576)->and($volumes->usedBytes('v'))->toBeNull()->and($volumes->usedBytes('v'))->toBeNull();
});

it('throws on other failures', function () {
    Process::fake(['*' => Process::result('', 'Error: pool full', 1)]);

    app(DatasetVolumes::class)->snapshot('v', 'v1');
})->throws(DatasetCommandFailed::class, 'pool full');

it('reports whether a volume exists', function () {
    Process::fake([
        "*'show' 'tank' 'present'" => Process::result('name: present'),
        '*' => Process::result('', 'not found', 1),
    ]);

    expect(app(DatasetVolumes::class)->volumeExists('present'))->toBeTrue()
        ->and(app(DatasetVolumes::class)->volumeExists('absent'))->toBeFalse();
});

it('scrubs the secret from a failed clone message', function () {
    Process::fake(['*' => Process::result('', 'denied for sekrit-value', 1)]);

    try {
        app(DatasetVolumes::class)->clone('v', 'v1', 'c');
        $this->fail('expected a failure');
    } catch (DatasetCommandFailed $failure) {
        expect($failure->getMessage())->toContain('[redacted]')->not->toContain('sekrit-value');
    }
});

it('turns a timeout into a command failure, and into null for the used bytes', function () {
    Process::fake(fn () => throw new ProcessTimedOutException(
        new Symfony\Component\Process\Exception\ProcessTimedOutException(new Symfony\Component\Process\Process(['x']), 1),
        new ProcessResult(new Symfony\Component\Process\Process(['x'])),
    ));
    $volumes = app(DatasetVolumes::class);

    expect(fn () => $volumes->snapshot('v', 'v1'))->toThrow(DatasetCommandFailed::class, 'timed out')
        ->and(fn () => $volumes->createVolume('v', null))->toThrow(DatasetCommandFailed::class)
        ->and(fn () => $volumes->volumeExists('v'))->toThrow(DatasetCommandFailed::class)
        ->and($volumes->usedBytes('v'))->toBeNull();
});

it('gives quick commands 30 seconds and slow ones 120 seconds', function () {
    config(['yak.sandbox.incus_pool' => 'tank']);
    $limits = [];
    Process::fake(function ($process) use (&$limits) {
        $limits[implode(' ', (array) $process->command)] = $process->timeout;

        return Process::result();
    });
    $volumes = app(DatasetVolumes::class);

    $volumes->instanceStatus('c');
    $volumes->detach('c');
    $volumes->attach('c', 'v', '/data/geo');
    $volumes->volumeExists('v');
    $volumes->deleteVolume('v');
    $volumes->deleteVolumeUnlessInUse('v');
    $volumes->deleteSnapshot('v', 's');
    $volumes->snapshot('v', 's');
    $volumes->resizeVolume('v', 5);

    expect($limits)->toBe([
        'incus info c' => 30,
        'incus config device remove c data' => 30,
        'incus config device add c data disk pool=tank source=v path=/data/geo' => 30,
        'incus storage volume show tank v' => 30,
        'incus storage volume delete tank v' => 120,
        'incus storage volume snapshot delete tank v s' => 120,
        'incus storage volume snapshot create tank v s' => 120,
        'incus storage volume set tank v size=5GiB' => 120,
    ]);
});
