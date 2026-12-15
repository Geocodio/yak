<?php

use App\Models\Repository;
use App\Services\Datasets\DatasetConfig;
use App\Services\RepositoryConfigParser;
use Symfony\Component\Yaml\Yaml;

function dataYaml(array $overrides = []): string
{
    $data = array_merge([
        'name' => 'acme',
        'prefix' => 'data/acme',
        'version_key' => 'data/acme/CURRENT',
        'mount_path' => '/data/geo',
        'size_gb' => 700,
    ], $overrides);

    return Yaml::dump(['version' => 1, 'data' => $data], 3);
}

/** @param array<string, mixed> $overrides A null value omits the key. */
function commandYaml(array $overrides = []): string
{
    return Yaml::dump(['version' => 1, 'data' => array_filter(array_merge([
        'name' => 'acme data',
        'mount_path' => '/workspace/data/acme',
        'command' => '.yak/data.sh',
    ], $overrides), fn ($value) => $value !== null)], 3);
}

it('parses a valid data section', function () {
    $result = (new RepositoryConfigParser)->parse('config.yml', dataYaml());

    expect($result['errors'])->toBe([]);

    $config = DatasetConfig::fromArray($result['data']['data']);
    expect($config->name)->toBe('acme')
        ->and($config->prefix)->toBe('data/acme')
        ->and($config->versionKey)->toBe('data/acme/CURRENT')
        ->and($config->mountPath)->toBe('/data/geo')
        ->and($config->sizeGb)->toBe(700)
        ->and($config->isCommand())->toBeFalse()
        ->and($config->command)->toBeNull()
        ->and($config->checkEveryHours)->toBe(24)
        ->and($config->loginNames())->toBe(['S3 store (data/acme)']);
});

it('parses the command form', function () {
    $yaml = commandYaml([
        'check_every_hours' => 6,
        'version_file' => 'LOCATEDB_VERSION',
        'secrets' => ['RELEASES_USERNAME', 'RELEASES_PASSWORD'],
        'size_gb' => 900,
    ]);
    $result = (new RepositoryConfigParser)->parse('config.yml', $yaml);

    expect($result['errors'])->toBe([]);

    $config = DatasetConfig::fromArray($result['data']['data']);
    expect($config->isCommand())->toBeTrue()
        ->and($config->name)->toBe('acme data')
        ->and($config->command)->toBe('.yak/data.sh')
        ->and($config->prefix)->toBeNull()
        ->and($config->versionKey)->toBeNull()
        ->and($config->versionFile)->toBe('LOCATEDB_VERSION')
        ->and($config->checkEveryHours)->toBe(6)
        ->and($config->sizeGb)->toBe(900)
        ->and($config->loginNames())->toBe(['RELEASES_USERNAME', 'RELEASES_PASSWORD']);
});

it('defaults the minimal command form', function () {
    $result = (new RepositoryConfigParser)->parse('config.yml', commandYaml());

    expect($result['errors'])->toBe([]);

    $config = DatasetConfig::fromArray($result['data']['data']);
    expect($config->checkEveryHours)->toBe(24)
        ->and($config->secrets)->toBe([])
        ->and($config->versionFile)->toBeNull()
        ->and($config->sizeGb)->toBeNull()
        ->and($config->loginNames())->toBe([]);
});

it('rejects a malformed command form', function (array $override) {
    $errors = (new RepositoryConfigParser)->parse('config.yml', commandYaml($override))['errors'];

    expect($errors)->not->toBe([])
        ->and($errors[0])->toStartWith('data.');
})->with([
    'command and prefix' => [['prefix' => 'p', 'version_key' => 'p/CURRENT']],
    'prefix without version key' => [['command' => null, 'prefix' => 'p']],
    'version key without prefix' => [['version_key' => 'p/CURRENT']],
    'neither command nor prefix' => [['command' => null]],
    'command too long' => [['command' => str_repeat('a', 501)]],
    'version file parent' => [['version_file' => '../x']],
    'version file embedded parent' => [['version_file' => 'a/../x']],
    'version file absolute' => [['version_file' => '/etc/x']],
    'version file trailing newline' => [['version_file' => "a\n"]],
    'version file control character' => [['version_file' => "a\nb"]],
    'check every zero' => [['check_every_hours' => 0]],
    'check every too high' => [['check_every_hours' => 169]],
    'secret lowercase' => [['secrets' => ['lower']]],
    'secret duplicate' => [['secrets' => ['A_B', 'A_B']]],
    'eleven secrets' => [['secrets' => ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K']]],
    'secret PATH' => [['secrets' => ['PATH']]],
    'secret HOME' => [['secrets' => ['HOME']]],
    'secret LD_PRELOAD' => [['secrets' => ['LD_PRELOAD']]],
    'secret YAK prefix' => [['secrets' => ['YAK_ANYTHING']]],
    'secret trailing newline' => [['secrets' => ["ABC\n"]]],
    'name trailing newline' => [['name' => "acme\n"]],
    'mount path trailing newline' => [['mount_path' => "/data/geo\n"]],
]);

it('rejects an invalid S3 form', function (array $override) {
    $errors = (new RepositoryConfigParser)->parse('config.yml', dataYaml($override))['errors'];

    expect($errors)->not->toBe([])
        ->and($errors[0])->toStartWith('data.');
})->with([
    'prefix trailing newline' => [['prefix' => "p\n"]],
    'version key trailing newline' => [['version_key' => "p/CURRENT\n"]],
    'version file' => [['version_file' => 'V']],
    'secrets' => [['secrets' => ['A_B']]],
]);

it('accepts a schedule on the S3 form', function () {
    $result = (new RepositoryConfigParser)->parse('config.yml', dataYaml(['check_every_hours' => 12]));

    expect($result['errors'])->toBe([])
        ->and(DatasetConfig::fromArray($result['data']['data'])->checkEveryHours)->toBe(12);
});

it('accepts a data section without a size hint', function () {
    $yaml = "version: 1\ndata:\n  name: a\n  prefix: p\n  version_key: p/CURRENT\n  mount_path: /data/geo\n";
    $result = (new RepositoryConfigParser)->parse('config.yml', $yaml);

    expect($result['errors'])->toBe([])
        ->and(DatasetConfig::fromArray($result['data']['data'])->sizeGb)->toBeNull();
});

it('rejects a malformed data section', function (array $override) {
    $errors = (new RepositoryConfigParser)->parse('config.yml', dataYaml($override))['errors'];

    expect($errors)->not->toBe([])
        ->and($errors[0])->toStartWith('data.');
})->with([
    'prefix traversal' => [['prefix' => '../x']],
    'prefix embedded traversal' => [['prefix' => 'a/../x']],
    'prefix absolute' => [['prefix' => '/abs']],
    'mount path relative' => [['mount_path' => 'relative']],
    'mount path traversal' => [['mount_path' => '/data/../etc']],
    'mount path double slash' => [['mount_path' => '/data//x']],
    'mount path dot segment' => [['mount_path' => '/data/./x']],
    'mount path ends in a dot segment' => [['mount_path' => '/data/.']],
    'mount path root' => [['mount_path' => '/']],
    'mount path workspace' => [['mount_path' => '/workspace']],
    'name with a slash' => [['name' => 'has/slash']],
    'version key absolute' => [['version_key' => '/abs']],
    'size not an integer' => [['size_gb' => 'abc']],
    'unknown key' => [['bucket' => 'x']],
]);

it('returns null from a repository without a data section', function () {
    $repository = Repository::factory()->create();

    expect(DatasetConfig::fromRepository($repository))->toBeNull();
});

it('reads the data section of a repository config', function () {
    fakeYakFiles(['config.yml' => dataYaml()]);

    expect(DatasetConfig::fromRepository(Repository::factory()->create())?->mountPath)->toBe('/data/geo');
});

it('accepts only mount paths strictly inside /workspace, /data, /mnt or /srv', function (string $path, bool $isAccepted) {
    $errors = (new RepositoryConfigParser)->parse('config.yml', dataYaml(['mount_path' => $path]))['errors'];

    expect($errors === [])->toBe($isAccepted);

    if (! $isAccepted) {
        expect(implode("\n", $errors))->toContain('data.mount_path')->toContain('/workspace, /data, /mnt or /srv')->toContain('/data/geo');
    }
})->with([
    'data folder' => ['/data/geo', true],
    'mnt folder' => ['/mnt/geo-1/x_y', true],
    'srv folder' => ['/srv/a', true],
    'workspace folder' => ['/workspace/data', true],
    'inner dot in a segment' => ['/data/v1.2', true],
    'the place itself' => ['/data', false],
    'workspace itself' => ['/workspace', false],
    'trailing slash' => ['/data/geo/', false],
    'workspace trailing slash' => ['/workspace/', false],
    'root' => ['/', false],
    'results' => ['/results', false],
    'opt' => ['/opt/yak-runner', false],
    'etc' => ['/etc/data', false],
    'home' => ['/home/yak/data', false],
    'tmp' => ['/tmp/x', false],
    'git folder' => ['/workspace/.git', false],
    'hidden folder' => ['/data/.yak', false],
    'nested hidden' => ['/data/a/.hidden', false],
    'similar prefix' => ['/database/x', false],
    'relative' => ['data/x', false],
    'dot dot' => ['/data/../etc', false],
    'double slash' => ['/data//x', false],
    'too long' => ['/data/' . str_repeat('a', 200), false],
    'space' => ['/data/a b', false],
]);
