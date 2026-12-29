<?php

use App\Services\Datasets\DatasetConfig;

it('reads the S3 form with a daily check by default and logs in to the store', function (): void {
    $config = DatasetConfig::fromArray(['name' => 'acme', 'prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT', 'mount_path' => '/data/geo']);

    expect([$config->name, $config->prefix, $config->versionKey, $config->mountPath, $config->command, $config->versionFile, $config->sizeGb, $config->checkEveryHours, $config->secrets])
        ->toBe(['acme', 'data/acme', 'data/acme/CURRENT', '/data/geo', null, null, null, 24, []])
        ->and($config->isCommand())->toBeFalse()
        ->and($config->loginNames())->toBe(['S3 store (data/acme)']);
});

it('reads the command form, whose logins are its secrets as a list', function (): void {
    $config = DatasetConfig::fromArray([
        'name' => 'acme data', 'mount_path' => '/workspace/data/acme', 'command' => '.yak/data.sh', 'version_file' => 'DATA_VERSION',
        'secrets' => [3 => 'STORE_USERNAME', 7 => 'STORE_PASSWORD'], 'check_every_hours' => '6', 'size_gb' => '900',
    ]);

    expect([$config->command, $config->prefix, $config->versionKey, $config->versionFile, $config->checkEveryHours, $config->sizeGb])
        ->toBe(['.yak/data.sh', null, null, 'DATA_VERSION', 6, 900])
        ->and($config->isCommand())->toBeTrue()
        ->and($config->loginNames())->toBe(['STORE_USERNAME', 'STORE_PASSWORD'])
        ->and(DatasetConfig::fromArray(['name' => 'a', 'mount_path' => '/data/a', 'command' => 'x'])->loginNames())->toBe([]);
});

it('allows only mount paths strictly inside /workspace, /data, /mnt or /srv', function (string $path, bool $isAllowed): void {
    expect(DatasetConfig::isAllowedMountPath($path))->toBe($isAllowed);
})->with([
    'data folder' => ['/data/geo', true],
    'mnt folder' => ['/mnt/geo-1/x_y', true],
    'srv folder' => ['/srv/a', true],
    'workspace folder' => ['/workspace/data', true],
    'inner dot' => ['/data/v1.2', true],
    '200 characters' => ['/data/' . str_repeat('a', 194), true],
    '201 characters' => ['/data/' . str_repeat('a', 195), false],
    'data itself' => ['/data', false],
    'workspace itself' => ['/workspace', false],
    'trailing slash' => ['/data/geo/', false],
    'workspace with a slash' => ['/workspace/', false],
    'root' => ['/', false],
    'results' => ['/results', false],
    'opt' => ['/opt/yak-runner', false],
    'etc' => ['/etc/data', false],
    'home' => ['/home/yak/data', false],
    'tmp' => ['/tmp/x', false],
    'git folder' => ['/workspace/.git', false],
    'hidden folder' => ['/data/.yak', false],
    'nested hidden folder' => ['/data/a/.hidden', false],
    'similar prefix' => ['/database/x', false],
    'relative' => ['data/x', false],
    'relative with two folders' => ['xdata/x', false],
    'parent folder' => ['/data/../etc', false],
    'dot folder' => ['/data/./x', false],
    'ends in a dot' => ['/data/.', false],
    'double slash' => ['/data//x', false],
    'space' => ['/data/a b', false],
    'trailing newline' => ["/data/geo\n", false],
]);
