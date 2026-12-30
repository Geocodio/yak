<?php

use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSecrets;

afterEach(function (): void {
    foreach (['STORE_PASSWORD', 'API_TOKEN', 'DB_PASSWORD', 'EMPTY', 'SHORT', 'SYMBOLS', 'LONG'] as $name) {
        putenv("YAK_DATASET_SECRET_{$name}");
        unset($_ENV["YAK_DATASET_SECRET_{$name}"]);
    }
});

/** @param array<string, string> $logins */
function dataSetupSecrets(array $logins, ?array $asked = null): DatasetSecrets
{
    foreach ($logins as $name => $value) {
        // putenv() cannot hold a NUL byte, so $_ENV carries that value.
        str_contains($value, "\0") ? $_ENV["YAK_DATASET_SECRET_{$name}"] = $value : putenv("YAK_DATASET_SECRET_{$name}={$value}");
    }

    return DatasetSecrets::for(DatasetConfig::fromArray(['name' => 'acme', 'mount_path' => '/data/geo', 'command' => '.yak/data.sh', 'secrets' => $asked ?? array_keys($logins)]));
}

it('hands over only the logins the repository asks for and names the missing ones', function (): void {
    $secrets = dataSetupSecrets(['STORE_PASSWORD' => 'hunter22', 'DB_PASSWORD' => 'server-only', 'EMPTY' => ''], ['STORE_PASSWORD', 'API_TOKEN', 'EMPTY']);

    expect($secrets->missing())->toBe(['API_TOKEN', 'EMPTY'])
        ->and($secrets->environment())->toBe(['STORE_PASSWORD' => 'hunter22'])
        ->and($secrets->environmentFile([]))->toBe("STORE_PASSWORD=\"hunter22\"\n")
        ->and(dataSetupSecrets([], ['API_TOKEN'])->environmentFile([]))->toBe('');
});

it('writes an environment file whose quoting systemd removes again', function (): void {
    $file = dataSetupSecrets(['STORE_PASSWORD' => 'a"b\\c`d$e%f\\n g'])->environmentFile(['PLAIN' => 'x y']);

    expect($file)->toBe("PLAIN=\"x y\"\nSTORE_PASSWORD=\"a\\\"b\\\\c\\`d\\\$e%f\\\\n g\"\n");
});

it('refuses a plain variable that a line of the file cannot hold', function (): void {
    $secrets = dataSetupSecrets([]);

    expect(fn () => $secrets->environmentFile(["BAD NAME\nX" => '1']))->toThrow(RuntimeException::class, 'is not a valid environment variable name')
        ->and(fn () => $secrets->environmentFile(['PLAIN' => "a\nb"]))->toThrow(RuntimeException::class, 'The variable PLAIN contains a line break.')
        ->and(fn () => $secrets->environmentFile(['PLAIN' => "a\0b"]))->toThrow(RuntimeException::class, 'The variable PLAIN contains a NUL byte.');
});

it('refuses line breaks and NUL only where it hands a login out', function (string $value, string $message): void {
    $secrets = dataSetupSecrets(['STORE_PASSWORD' => $value]);

    expect(fn () => $secrets->environment())->toThrow(RuntimeException::class, $message)
        ->and(fn () => $secrets->environmentFile([]))->toThrow(RuntimeException::class, $message)
        ->and($secrets->missing())->toBe([])
        ->and($secrets->redact("x {$value} y"))->toBe('x [redacted] y');
})->with([
    'line feed' => ["pass\nword", 'The login STORE_PASSWORD contains a line break.'],
    'carriage return' => ["pass\rword", 'The login STORE_PASSWORD contains a line break.'],
    'NUL' => ["pass\0word", 'The login STORE_PASSWORD contains a NUL byte.'],
]);

it('keeps a login out of the stack trace of the exception it throws', function (): void {
    $secrets = dataSetupSecrets(['STORE_PASSWORD' => "unique-hunter22\nsecond"]);
    $previous = ini_set('zend.exception_ignore_args', '0');

    try {
        $secrets->environmentFile([]);
        $trace = [];
    } catch (RuntimeException $exception) {
        $trace = $exception->getTrace();
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }

    // Only the frames of this class: the test runner's own frames hold the whole application.
    $frames = array_filter($trace, fn (array $frame): bool => ($frame['class'] ?? null) === DatasetSecrets::class);
    $arguments = print_r(array_column($frames, 'args'), true);

    expect($frames)->not->toBeEmpty()
        ->and($arguments)->not->toContain('unique-hunter22');
});

it('redacts a login in every form it takes in text, URLs and JSON', function (): void {
    $value = 'pä@ss/w Ord"';
    $secrets = dataSetupSecrets(['STORE_PASSWORD' => $value]);
    $json = fn (int $flags): string => substr((string) json_encode($value, $flags), 1, -1);
    $lowerHex = fn (string $encoded): string => (string) preg_replace_callback('/%[0-9A-F]{2}/', fn (array $match): string => strtolower($match[0]), $encoded);

    $forms = [
        $value,
        rawurlencode($value),
        urlencode($value),
        $lowerHex(rawurlencode($value)),
        $lowerHex(urlencode($value)),
        $json(0),
        $json(JSON_UNESCAPED_SLASHES),
        $json(JSON_UNESCAPED_UNICODE),
        $json(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ];

    foreach ($forms as $form) {
        expect($secrets->redact("<{$form}>"))->toBe('<[redacted]>', $form);
    }
});

it('redacts longer logins first, short words only as whole words, and the user part of any URL', function (): void {
    $secrets = dataSetupSecrets(['STORE_PASSWORD' => 'hunter22', 'LONG' => 'hunter22-and-more', 'SHORT' => 'abc', 'SYMBOLS' => '!?']);

    expect($secrets->redact('hunter22-and-more, hunter22'))->toBe('[redacted], [redacted]')
        ->and($secrets->redact('abc and abcd xabc x!?y'))->toBe('[redacted] and abcd xabc x[redacted]y')
        ->and($secrets->redact('postgres://dbuser:secret@db.example.test/acme'))->toBe('postgres://[redacted]@db.example.test/acme')
        ->and(dataSetupSecrets(['SHORT' => 'abcd'])->redact('xabcdy'))->toBe('x[redacted]y');
});

it('shows no value when printed or serialized', function (): void {
    $secrets = dataSetupSecrets(['STORE_PASSWORD' => 'hunter22']);

    expect(print_r($secrets, true))->not->toContain('hunter22')
        ->and(fn () => serialize($secrets))->toThrow(LogicException::class);
});
