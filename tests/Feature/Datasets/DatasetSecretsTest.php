<?php

use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSecrets;

/** @var list<string> */
$GLOBALS['datasetLoginVariables'] = [];

/** @param array<string, string> $logins */
function setLogins(array $logins): void
{
    foreach ($logins as $name => $value) {
        // putenv() cannot hold a NUL byte, so $_ENV carries that value.
        str_contains($value, "\0") ? $_ENV["YAK_DATASET_SECRET_{$name}"] = $value : putenv("YAK_DATASET_SECRET_{$name}={$value}");
        $GLOBALS['datasetLoginVariables'][] = "YAK_DATASET_SECRET_{$name}";
    }
}

afterEach(function () {
    foreach ($GLOBALS['datasetLoginVariables'] as $variable) {
        putenv($variable);
        unset($_ENV[$variable]);
    }

    $GLOBALS['datasetLoginVariables'] = [];
});

function commandConfig(array $secrets = ['STORE_PASSWORD']): DatasetConfig
{
    return DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data/geo', 'command' => '.yak/data.sh', 'secrets' => $secrets]);
}

function s3Config(): DatasetConfig
{
    return DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data/geo', 'prefix' => 'data/acme', 'version_key' => 'data/acme/CURRENT']);
}

it('reads logins from the environment, and the config never holds them', function () {
    setLogins(['STORE_PASSWORD' => 'hunter22']);

    expect(DatasetSecrets::for(commandConfig())->environment())->toBe(['STORE_PASSWORD' => 'hunter22'])
        ->and(config('yak.datasets'))->not->toHaveKey('secrets')
        ->and(json_encode(config('yak')))->not->toContain('hunter22')
        ->and(config('yak.datasets.extra_versions'))->toBe(2);
});

it('finds the logins the repository asks for and names the others as missing', function () {
    setLogins(['STORE_PASSWORD' => 'hunter22', 'DB_PASSWORD' => 'server-only', 'EMPTY' => '']);

    $secrets = DatasetSecrets::for(commandConfig(['STORE_PASSWORD', 'API_TOKEN', 'EMPTY']));

    expect($secrets->missing())->toBe(['API_TOKEN', 'EMPTY'])
        ->and($secrets->environment())->toBe(['STORE_PASSWORD' => 'hunter22']);
});

it('hands over only the logins the repository lists', function () {
    setLogins(['DB_PASSWORD' => 'server-only']);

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
    setLogins(['STORE_PASSWORD' => 'a"b\\c`d$e%f\\n g']);

    $file = DatasetSecrets::for(commandConfig())->environmentFile(['PLAIN' => 'x y']);

    expect($file)->toBe("PLAIN=\"x y\"\nSTORE_PASSWORD=\"a\\\"b\\\\c\\`d\\\$e%f\\\\n g\"\n");

    // systemd removes a backslash before `"`, `\`, backtick and `$` and nothing else.
    preg_match('/^STORE_PASSWORD="(.*)"$/m', $file, $matches);

    expect(preg_replace('/\\\\(["\\\\`$])/', '$1', $matches[1]))->toBe('a"b\\c`d$e%f\\n g');
});

it('refuses line breaks and NUL where it hands values out, but still constructs, lists and redacts', function (string $value, string $message) {
    setLogins(['STORE_PASSWORD' => $value]);
    $secrets = DatasetSecrets::for(commandConfig());

    expect(fn () => $secrets->environment())->toThrow(RuntimeException::class, $message)
        ->and(fn () => $secrets->environmentFile([]))->toThrow(RuntimeException::class, $message)
        ->and($secrets->missing())->toBe([])
        ->and($secrets->redact("x {$value} y"))->toBe('x [redacted] y');
})->with([
    'line feed' => ["pass\nword", 'The login STORE_PASSWORD contains a line break.'],
    'carriage return' => ["pass\rword", 'The login STORE_PASSWORD contains a line break.'],
    'NUL' => ["pass\0word", 'The login STORE_PASSWORD contains a NUL byte.'],
]);

it('keeps a login value out of the stack trace of the exception it throws', function () {
    $value = "unique-hunter22\nsecond";
    setLogins(['STORE_PASSWORD' => $value]);
    $previous = ini_set('zend.exception_ignore_args', '0');

    try {
        DatasetSecrets::for(commandConfig())->environmentFile([]);
        $trace = [];
    } catch (RuntimeException $exception) {
        $trace = $exception->getTrace();
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }

    $leaks = function (mixed $node) use (&$leaks): bool {
        return match (true) {
            is_string($node) => str_contains($node, 'unique-hunter22'),
            is_array($node) => array_filter($node, fn (mixed $item): bool => $leaks($item)) !== [],
            default => false,
        };
    };

    expect($trace)->not->toBeEmpty()
        ->and($leaks($trace))->toBeFalse();
});

it('writes the S3 credentials of the S3 form into the environment file', function () {
    config(['yak.datasets.s3' => ['endpoint' => 'https://s3.example.test', 'region' => 'r', 'bucket' => 'b', 'access_key' => 'AKIAEXAMPLE', 'secret' => 'sekret/$value', 'use_path_style_endpoint' => true]]);

    expect(DatasetSecrets::for(s3Config())->environmentFile(['PLAIN' => '1']))
        ->toBe("PLAIN=\"1\"\nAWS_ACCESS_KEY_ID=\"AKIAEXAMPLE\"\nAWS_SECRET_ACCESS_KEY=\"sekret/\\\$value\"\n");
});

it('refuses a plain variable with a bad name', function () {
    setLogins([]);

    expect(fn () => DatasetSecrets::for(commandConfig())->environmentFile(["BAD NAME\nX" => '1']))
        ->toThrow(RuntimeException::class, 'is not a valid environment variable name');
});

it('redacts every form of a login, longer values first', function () {
    setLogins(['STORE_PASSWORD' => 'p@ss/w ord"', 'SHORT' => 'ab', 'SYMBOLS' => '!?', 'LONG' => 'p@ss/w ord"-and-more']);

    $secrets = DatasetSecrets::for(commandConfig(['STORE_PASSWORD', 'SHORT', 'SYMBOLS', 'LONG']));
    $text = implode("\n", [
        'raw p@ss/w ord"-and-more end',
        'plain p@ss/w ord" end',
        'raw-url ' . rawurlencode('p@ss/w ord"'),
        'form-url ' . urlencode('p@ss/w ord"'),
        'json ' . substr(json_encode('p@ss/w ord"'), 1, -1),
        'url postgres://dbuser:secret@db.example.test/acme',
        'short ab and about',
        'json-plain ' . str_replace('\\/', '/', substr(json_encode('p@ss/w ord"'), 1, -1)),
        'lower ' . strtolower(rawurlencode('p@ss/w ord"')),
        'symbols x!?y and !?',
    ]);

    $redacted = $secrets->redact($text);

    expect($redacted)->not->toContain('and-more')
        ->not->toContain('ss/w')
        ->not->toContain('dbuser')
        ->toContain('postgres://[redacted]@db.example.test/acme')
        ->toContain('short [redacted] and about')
        ->toContain('symbols x[redacted]y and [redacted]')
        ->not->toContain('%2f')
        ->not->toContain('ord"');
});

it('redacts the S3 key and secret and survives invalid UTF-8', function () {
    config(['yak.datasets.s3' => ['endpoint' => 'https://s3.example.test', 'region' => 'r', 'bucket' => 'b', 'access_key' => 'AKIAEXAMPLE', 'secret' => 'sekret/value', 'use_path_style_endpoint' => true]]);

    $redacted = DatasetSecrets::for(s3Config())->redact("key AKIAEXAMPLE secret sekret/value \xff\xfe end");

    expect($redacted)->toBe("key [redacted] secret [redacted] \xff\xfe end");
});

it('shows no value when printed or serialized', function () {
    setLogins(['STORE_PASSWORD' => 'hunter22']);
    $secrets = DatasetSecrets::for(commandConfig());

    expect(print_r($secrets, true))->not->toContain('hunter22')
        ->and(fn () => serialize($secrets))->toThrow(LogicException::class);
});
