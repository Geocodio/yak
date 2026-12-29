<?php

use App\Models\Repository;
use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSecrets;
use App\Services\Datasets\DatasetSource;
use App\Services\RepositoryConfigParser;
use Symfony\Component\Yaml\Yaml;

/**
 * @param  array<string, mixed>  $data  a null value leaves the key out
 * @return list<string>
 */
function dataSetupParseErrors(array $data): array
{
    $yaml = Yaml::dump(['version' => 1, 'data' => array_filter($data, fn (mixed $value): bool => $value !== null)], 3);

    return (new RepositoryConfigParser)->parse('config.yml', $yaml)['errors'];
}

it('accepts both forms of the data section up to their limits', function (): void {
    $command = ['name' => 'acme data', 'mount_path' => '/workspace/data/acme', 'command' => '.yak/data.sh'];
    $store = ['name' => 'acme', 'mount_path' => '/data/geo', 'prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT'];

    foreach ([
        $command,
        $command + ['version_file' => 'DATA_VERSION', 'secrets' => ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'], 'check_every_hours' => 1, 'size_gb' => 1],
        ['command' => str_repeat('a', 500), 'check_every_hours' => 168] + $command,
        $store,
        $store + ['check_every_hours' => 12, 'size_gb' => 700],
    ] as $data) {
        expect(dataSetupParseErrors($data))->toBe([], json_encode($data));
    }
});

it('rejects a malformed data section and names the field', function (): void {
    $command = ['name' => 'acme data', 'mount_path' => '/workspace/data/acme', 'command' => '.yak/data.sh'];
    $store = ['name' => 'acme', 'mount_path' => '/data/geo', 'prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT'];
    $cases = [
        'command and prefix' => ['prefix' => 'p', 'version_key' => 'p/CURRENT'] + $command,
        'prefix without version key' => ['command' => null, 'prefix' => 'p'] + $command,
        'version key without prefix' => ['version_key' => 'p/CURRENT'] + $command,
        'neither command nor prefix' => ['command' => null] + $command,
        'command too long' => ['command' => str_repeat('a', 501)] + $command,
        'version file parent' => ['version_file' => '../x'] + $command,
        'version file inner parent' => ['version_file' => 'a/../x'] + $command,
        'version file absolute' => ['version_file' => '/etc/x'] + $command,
        'version file trailing newline' => ['version_file' => "a\n"] + $command,
        'version file control character' => ['version_file' => "a\nb"] + $command,
        'check every zero' => ['check_every_hours' => 0] + $command,
        'check every too high' => ['check_every_hours' => 169] + $command,
        'secret lowercase' => ['secrets' => ['lower']] + $command,
        'secret twice' => ['secrets' => ['A_B', 'A_B']] + $command,
        'eleven secrets' => ['secrets' => ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K']] + $command,
        'secret PATH' => ['secrets' => ['PATH']] + $command,
        'secret HOME' => ['secrets' => ['HOME']] + $command,
        'secret LD_PRELOAD' => ['secrets' => ['LD_PRELOAD']] + $command,
        'secret of Yak' => ['secrets' => ['YAK_ANYTHING']] + $command,
        'secret trailing newline' => ['secrets' => ["ABC\n"]] + $command,
        'name trailing newline' => ['name' => "acme\n"] + $command,
        'name with a slash' => ['name' => 'has/slash'] + $command,
        'prefix parent' => ['prefix' => '../x'] + $store,
        'prefix inner parent' => ['prefix' => 'a/../x'] + $store,
        'prefix absolute' => ['prefix' => '/abs'] + $store,
        'prefix trailing newline' => ['prefix' => "p\n"] + $store,
        'version key absolute' => ['version_key' => '/abs'] + $store,
        'version key trailing newline' => ['version_key' => "p/CURRENT\n"] + $store,
        'version file on the S3 form' => ['version_file' => 'V'] + $store,
        'secrets on the S3 form' => ['secrets' => ['A_B']] + $store,
        'size not a number' => ['size_gb' => 'abc'] + $store,
        'unknown key' => ['bucket' => 'x'] + $store,
    ];

    foreach ($cases as $case => $data) {
        expect(dataSetupParseErrors($data)[0] ?? 'accepted')->toStartWith('data.', $case);
    }

    expect(implode("\n", dataSetupParseErrors(['mount_path' => '/data'] + $store)))
        ->toContain('data.mount_path', '/workspace, /data, /mnt or /srv', '/data/geo');
});

it('reads the data section of a repository, and nothing without one', function (): void {
    $repository = Repository::factory()->create();

    expect(DatasetConfig::fromRepository($repository))->toBeNull();

    fakeYakFiles(['config.yml' => "version: 1\n"]);
    expect(DatasetConfig::fromRepository($repository))->toBeNull();

    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: a\n  prefix: p\n  version_key: p/CURRENT\n  mount_path: /data/geo\n"]);
    expect(DatasetConfig::fromRepository($repository)?->mountPath)->toBe('/data/geo');
});

it('gives the S3 form the store keys and names the settings that are empty', function (): void {
    $config = DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data/geo', 'prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT']);
    config(['yak.datasets.s3' => ['endpoint' => '', 'region' => 'us-east-1', 'bucket' => '', 'access_key' => '', 'secret' => '', 'use_path_style_endpoint' => true]]);

    expect(DatasetSecrets::for($config)->missing())->toBe(['YAK_DATASETS_S3_ENDPOINT', 'YAK_DATASETS_S3_BUCKET', 'YAK_DATASETS_S3_ACCESS_KEY', 'YAK_DATASETS_S3_SECRET']);

    config(['yak.datasets.s3' => ['endpoint' => 'https://storage.example.com', 'region' => 'us-east-1', 'bucket' => 'datasets', 'access_key' => 'AKIAEXAMPLE', 'secret' => 'sekret/$value', 'use_path_style_endpoint' => true]]);
    $secrets = DatasetSecrets::for($config);
    $source = DatasetSource::fromConfig();

    expect($secrets->missing())->toBe([])
        ->and($secrets->environmentFile(['PLAIN' => '1']))->toBe("PLAIN=\"1\"\nAWS_ACCESS_KEY_ID=\"AKIAEXAMPLE\"\nAWS_SECRET_ACCESS_KEY=\"sekret/\\\$value\"\n")
        ->and($secrets->redact("key AKIAEXAMPLE secret sekret/\$value \xff\xfe end"))->toBe("key [redacted] secret [redacted] \xff\xfe end")
        ->and([$source->endpoint(), $source->region(), $source->bucket(), $source->usesPathStyle()])->toBe(['https://storage.example.com', 'us-east-1', 'datasets', true])
        ->and($source->secrets())->toBe(['AKIAEXAMPLE', 'sekret/$value'])
        ->and($source->credentialFile())->toContain("aws_access_key_id = AKIAEXAMPLE\naws_secret_access_key = sekret/\$value\n");
});

it('uses path style addresses unless told otherwise, and keeps logins out of the config', function (): void {
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD=hunter22-config');

    try {
        expect(config('yak.datasets.s3.use_path_style_endpoint'))->toBeTrue()
            ->and(json_encode(require config_path('yak.php')))->not->toContain('hunter22-config');
    } finally {
        putenv('YAK_DATASET_SECRET_STORE_PASSWORD');
    }
});
