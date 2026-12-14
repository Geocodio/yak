<?php

use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSecrets;

function commandConfig(array $secrets = ['STORE_PASSWORD']): DatasetConfig
{
    return DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data', 'command' => '.yak/data.sh', 'secrets' => $secrets]);
}

function s3Config(): DatasetConfig
{
    return DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data', 'prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT']);
}

it('reads prefixed server variables from the environment, config cached or not', function () {
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD=hunter22');

    try {
        $configFile = require base_path('config/yak.php');
    } finally {
        putenv('YAK_DATASET_SECRET_STORE_PASSWORD');
    }

    expect($configFile['datasets']['secrets'])->toMatchArray(['STORE_PASSWORD' => 'hunter22'])
        ->and(config('yak.datasets.extra_versions'))->toBe(2);
});

it('finds the logins the repository asks for and names the others as missing', function () {
    config(['yak.datasets.secrets' => ['STORE_PASSWORD' => 'hunter22', 'DB_PASSWORD' => 'server-only', 'EMPTY' => '']]);

    $secrets = DatasetSecrets::for(commandConfig(['STORE_PASSWORD', 'API_TOKEN', 'EMPTY']));

    expect($secrets->missing())->toBe(['API_TOKEN', 'EMPTY'])
        ->and($secrets->environment())->toBe(['STORE_PASSWORD' => 'hunter22']);
});

it('never hands over a server value the repository did not list', function () {
    config(['yak.datasets.secrets' => ['DB_PASSWORD' => 'server-only']]);

    $secrets = DatasetSecrets::for(commandConfig(['DB_PASSWORD']));
    $other = DatasetSecrets::for(commandConfig(['OTHER']));

    expect($other->missing())->toBe(['OTHER'])
        ->and($other->environment())->toBe([])
        ->and($other->environmentFile([]))->not->toContain('server-only')
        ->and($secrets->environment())->toBe(['DB_PASSWORD' => 'server-only']);
});

it('gives the aws variables for the S3 form and names empty S3 settings', function () {
    config(['yak.datasets.s3' => ['endpoint' => '', 'region' => 'us-east-1', 'bucket' => 'b', 'access_key' => 'AKIAEXAMPLE', 'secret' => '', 'use_path_style_endpoint' => true]]);

    $secrets = DatasetSecrets::for(s3Config());

    expect($secrets->missing())->toBe(['YAK_DATASETS_S3_ENDPOINT', 'YAK_DATASETS_S3_SECRET']);

    config(['yak.datasets.s3.endpoint' => 'https://s3.example.test', 'yak.datasets.s3.secret' => 'sekret/value']);

    $complete = DatasetSecrets::for(s3Config());

    expect($complete->missing())->toBe([])
        ->and($complete->environment())->toBe(['AWS_ACCESS_KEY_ID' => 'AKIAEXAMPLE', 'AWS_SECRET_ACCESS_KEY' => 'sekret/value']);
});

it('writes an environment file whose quoting systemd removes again', function () {
    config(['yak.datasets.secrets' => ['STORE_PASSWORD' => 'a"b\\c`d$e%f\\n g']]);

    $file = DatasetSecrets::for(commandConfig())->environmentFile(['PLAIN' => 'x y']);

    expect($file)->toBe("PLAIN=\"x y\"\nSTORE_PASSWORD=\"a\\\"b\\\\c\\`d\\\$e%f\\\\n g\"\n");

    // systemd removes a backslash before `"`, `\`, backtick and `$` and nothing else.
    preg_match('/^STORE_PASSWORD="(.*)"$/m', $file, $matches);

    expect(preg_replace('/\\\\(["\\\\`$])/', '$1', $matches[1]))->toBe('a"b\\c`d$e%f\\n g');
});

it('refuses line breaks, NUL and bad names, naming the login and never the value', function (string $value, string $message) {
    config(['yak.datasets.secrets' => ['STORE_PASSWORD' => $value]]);

    expect(fn () => DatasetSecrets::for(commandConfig())->environmentFile([]))
        ->toThrow(RuntimeException::class, $message);
})->with([
    'line feed' => ["pass\nword", 'The login STORE_PASSWORD contains a line break.'],
    'carriage return' => ["pass\rword", 'The login STORE_PASSWORD contains a line break.'],
    'NUL' => ["pass\0word", 'The login STORE_PASSWORD contains a NUL byte.'],
]);

it('refuses a plain variable with a bad name', function () {
    config(['yak.datasets.secrets' => []]);

    expect(fn () => DatasetSecrets::for(commandConfig())->environmentFile(["BAD NAME\nX" => '1']))
        ->toThrow(RuntimeException::class, 'is not a valid environment variable name');
});

it('redacts every form of a login, longer values first', function () {
    config(['yak.datasets.secrets' => ['STORE_PASSWORD' => 'p@ss/w ord"', 'SHORT' => 'ab', 'LONG' => 'p@ss/w ord"-and-more']]);

    $secrets = DatasetSecrets::for(commandConfig(['STORE_PASSWORD', 'SHORT', 'LONG']));
    $text = implode("\n", [
        'raw p@ss/w ord"-and-more end',
        'plain p@ss/w ord" end',
        'raw-url ' . rawurlencode('p@ss/w ord"'),
        'form-url ' . urlencode('p@ss/w ord"'),
        'json ' . substr(json_encode('p@ss/w ord"'), 1, -1),
        'url postgres://dbuser:secret@db.example.test/acme',
        'short ab and about',
    ]);

    $redacted = $secrets->redact($text);

    expect($redacted)->not->toContain('and-more')
        ->not->toContain('ss/w')
        ->not->toContain('dbuser')
        ->toContain('postgres://[redacted]@db.example.test/acme')
        ->toContain('short [redacted] and about');
});

it('redacts the S3 key and secret and survives invalid UTF-8', function () {
    config(['yak.datasets.s3' => ['endpoint' => 'https://s3.example.test', 'region' => 'r', 'bucket' => 'b', 'access_key' => 'AKIAEXAMPLE', 'secret' => 'sekret/value', 'use_path_style_endpoint' => true]]);

    $redacted = DatasetSecrets::for(s3Config())->redact("key AKIAEXAMPLE secret sekret/value \xff\xfe end");

    expect($redacted)->toBe("key [redacted] secret [redacted] \xff\xfe end");
});

it('shows no value when printed or serialized', function () {
    config(['yak.datasets.secrets' => ['STORE_PASSWORD' => 'hunter22']]);
    $secrets = DatasetSecrets::for(commandConfig());

    expect(print_r($secrets, true))->not->toContain('hunter22')
        ->and(fn () => serialize($secrets))->toThrow(LogicException::class);
});
