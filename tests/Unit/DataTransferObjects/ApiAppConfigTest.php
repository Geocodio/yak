<?php

use App\DataTransferObjects\ApiAppConfig;
use App\DataTransferObjects\PreviewManifest;
use App\Services\RepositoryConfigParser;
use Tests\TestCase;

uses(TestCase::class);

const API_BLOCK = <<<'YAML'
  openapi: resources/openapi.yml
  base_path: /v2
  test_keys:
    - label: Widgets key
      command: docker compose exec -T app php artisan app:test-key
      in: query
      name: api_key
    - label: Lists key
      command: docker compose exec -T app php artisan app:test-key --lists
      in: bearer
YAML;

/** @return list<string> */
function parsePreviewApi(string $yaml): array
{
    return (new RepositoryConfigParser)->parse('preview.yml', "port: 80\nhealth_probe_path: /\n{$yaml}")['errors'];
}

function apiErrors(string $block): string
{
    return implode(';', parsePreviewApi("api:\n{$block}"));
}

it('parses the full block into the implicit default app', function () {
    $result = (new RepositoryConfigParser)->parse('preview.yml', "port: 80\nhealth_probe_path: /\napi:\n" . API_BLOCK . "\n");
    expect($result['errors'])->toBe([]);

    $manifest = PreviewManifest::fromArray($result['data']);
    $api = $manifest->app(null)->api;

    expect($api->openApiPath)->toBe('resources/openapi.yml')
        ->and($api->basePath)->toBe('/v2')
        ->and($api->testKeys)->toHaveCount(2)
        ->and($api->testKey('Widgets key')->placement)->toBe('query')
        ->and($api->testKey('Widgets key')->name)->toBe('api_key')
        ->and($api->testKey('Lists key')->name)->toBeNull()
        ->and($api->testKey('Nope'))->toBeNull()
        ->and($manifest->toArray()['api'])->toBe($result['data']['api'])
        ->and(PreviewManifest::fromArray($manifest->toArray())->app(null)->api)->toEqual($api);
});

it('puts an api block under each app and writes it back there', function () {
    $source = ['port' => 80, 'health_probe_path' => '/', 'apps' => [
        ['name' => 'web', 'default' => true],
        ['name' => 'api', 'api' => ['base_path' => '/v1', 'test_keys' => [['label' => 'Key', 'command' => 'echo k', 'in' => 'header', 'name' => 'X-Key']]]],
    ]];
    $yaml = "apps:\n  - name: web\n    default: true\n  - name: api\n    api:\n      base_path: /v1\n      test_keys:\n        - label: Key\n          command: echo k\n          in: header\n          name: X-Key\n";

    expect(parsePreviewApi($yaml))->toBe([]);

    $manifest = PreviewManifest::fromArray($source);

    expect($manifest->app('web')->api)->toBeNull()
        ->and($manifest->app('api')->api->basePath)->toBe('/v1')
        ->and($manifest->toArray()['apps'])->toBe($source['apps'])
        ->and($manifest->toArray())->not->toHaveKey('api');
});

it('accepts an empty api block and none', function () {
    expect(parsePreviewApi("api: {}\n"))->toBe([])
        ->and(PreviewManifest::fromArray(['api' => []])->app(null)->api)->toEqual(new ApiAppConfig(null, null, []))
        ->and(PreviewManifest::fromArray(['api' => []])->toArray()['api'])->toBe([])
        ->and(ApiAppConfig::fromArray(null))->toBeNull();
});

it('leaves a manifest without api exactly as it was', function () {
    expect(PreviewManifest::fromArray(['port' => 80])->app(null)->api)->toBeNull()
        ->and(PreviewManifest::fromArray(['port' => 80])->toArray())->not->toHaveKey('api');
});

it('rejects a top level api block together with apps', function () {
    expect(implode(';', parsePreviewApi("apps:\n  - name: web\napi: {}\n")))->toContain('api: put the api block under one of the apps');
});

it('reads a fixed value as the key', function () {
    $result = (new RepositoryConfigParser)->parse('preview.yml', "port: 80\nhealth_probe_path: /\napi:\n  test_keys:\n    - {label: Seeded key, value: seeded-key-123, in: query, name: api_key}\n");
    $key = PreviewManifest::fromArray($result['data'])->app(null)->api->testKey('Seeded key');

    expect($result['errors'])->toBe([])
        ->and($key->value)->toBe('seeded-key-123')
        ->and($key->command)->toBeNull()
        ->and($key->toArray())->toBe(['label' => 'Seeded key', 'in' => 'query', 'name' => 'api_key', 'value' => 'seeded-key-123']);
});

it('rejects invalid api blocks at the top level and under an app', function (string $block, string $expected) {
    expect(apiErrors($block))->toContain("api.{$expected}");

    $indented = implode("\n", array_map(fn (string $line): string => "    {$line}", explode("\n", $block)));
    expect(implode(';', parsePreviewApi("apps:\n  - name: web\n    api:\n{$indented}\n")))->toContain("apps.0.api.{$expected}");
})->with([
    'parent path' => ['  openapi: ../x.yml', 'openapi: must be a path inside the repository'],
    'trailing line break' => ['  openapi: "x.yml\\n"', 'openapi: must be a path inside the repository'],
    'empty openapi' => ["  openapi: ''", 'openapi'],
    'empty base path' => ["  base_path: ''", 'base_path'],
    'empty label' => ["  test_keys:\n    - {label: '', command: c, in: bearer}", 'test_keys.0.label'],
    'blank label' => ["  test_keys:\n    - {label: '  ', command: c, in: bearer}", 'test_keys.0.label'],
    'empty command' => ["  test_keys:\n    - {label: A, command: '', in: bearer}", 'test_keys.0.command'],
    'blank command' => ["  test_keys:\n    - {label: A, command: '  ', in: bearer}", 'test_keys.0.command'],
    'base path without slash' => ['  base_path: v2', 'base_path: must start with /'],
    'cookie placement' => ["  test_keys:\n    - {label: A, command: c, in: cookie, name: n}", 'test_keys.0.in'],
    'query without name' => ["  test_keys:\n    - {label: A, command: c, in: query}", 'test_keys.0.name: is required when in is query or header'],
    'header without name' => ["  test_keys:\n    - {label: A, command: c, in: header}", 'test_keys.0.name: is required'],
    'name with a line break' => ["  test_keys:\n    - {label: A, command: c, in: query, name: \"k\\n\"}", 'test_keys.0.name'],
    'name with a space' => ["  test_keys:\n    - {label: A, command: c, in: query, name: 'a b'}", 'test_keys.0.name'],
    'name too long' => ["  test_keys:\n    - {label: A, command: c, in: query, name: " . str_repeat('a', 65) . '}', 'test_keys.0.name'],
    'no label' => ["  test_keys:\n    - {command: c, in: bearer}", 'test_keys.0.label'],
    'no command or value' => ["  test_keys:\n    - {label: A, in: bearer}", 'test_keys.0.command: or value is required'],
    'command and value' => ["  test_keys:\n    - {label: A, command: c, value: abcd, in: bearer}", 'test_keys.0.command: and value cannot both be set'],
    'short value' => ["  test_keys:\n    - {label: A, value: abc, in: bearer}", 'test_keys.0.value'],
    'value with a line break' => ["  test_keys:\n    - {label: A, value: \"abcd\\nefgh\", in: bearer}", 'test_keys.0.value: must be plain ASCII without spaces'],
    'value with a trailing line break' => ["  test_keys:\n    - {label: A, value: \"abcd\\n\", in: bearer}", 'test_keys.0.value: must be plain ASCII without spaces'],
    'value with a space' => ["  test_keys:\n    - {label: A, value: 'ab cd', in: bearer}", 'test_keys.0.value: must be plain ASCII without spaces'],
    'value outside ascii' => ["  test_keys:\n    - {label: A, value: héllo, in: bearer}", 'test_keys.0.value: must be plain ASCII without spaces'],
    'duplicate label' => ["  test_keys:\n    - {label: A, command: c, in: bearer}\n    - {label: A, command: c, in: bearer}", 'test_keys.0.label'],
    'long label' => ["  test_keys:\n    - {label: " . str_repeat('a', 41) . ', command: c, in: bearer}', 'test_keys.0.label'],
    'label none' => ["  test_keys:\n    - {label: none, command: c, in: bearer}", 'test_keys.0.label: must not be none'],
    'label None' => ["  test_keys:\n    - {label: None, command: c, in: bearer}", 'test_keys.0.label: must not be none'],
    'six keys' => ["  test_keys:\n" . implode("\n", array_map(fn (int $number): string => "    - {label: K{$number}, command: c, in: bearer}", range(1, 6))), 'test_keys'],
    'unknown key' => ['  foo: 1', 'foo: unknown key'],
    'unknown key in a test key' => ["  test_keys:\n    - {label: A, command: c, in: bearer, extra: 1}", 'test_keys.0.extra: unknown key'],
]);

it('rejects an api block that is not a mapping, null like the other blocks', function (string $yaml, string $expected) {
    expect(implode(';', parsePreviewApi($yaml)))->toContain($expected);
})->with([
    'scalar under an app' => ["apps:\n  - name: web\n    api: 5\n", 'apps.0.api'],
    'null under an app' => ["apps:\n  - name: web\n    api:\n", 'apps.0.api'],
    'null at the top level' => ["api:\n", 'api: '],
]);

it('keeps the schema as strict as the parser about empty strings', function () {
    $schema = json_decode(file_get_contents(dirname(__DIR__, 3) . '/schemas/preview.schema.json'), true);
    $api = $schema['$defs']['api']['properties'];
    $key = $api['test_keys']['items']['properties'];
    $matches = fn (string $pattern, string $value): bool => preg_match('#' . str_replace('#', '\\#', $pattern) . '#D', $value) === 1;

    expect($matches($api['openapi']['pattern'], ''))->toBeFalse()
        ->and($matches($api['base_path']['pattern'], ''))->toBeFalse()
        ->and($matches($key['label']['pattern'], '  '))->toBeFalse()
        ->and($matches($key['command']['pattern'], ''))->toBeFalse()
        ->and($matches($key['command']['pattern'], 'echo k'))->toBeTrue()
        ->and($schema['$defs']['api']['type'])->toBe('object');
});

it('accepts a basic key without a name', function () {
    $result = (new RepositoryConfigParser)->parse('preview.yml', "port: 80\nhealth_probe_path: /\napi:\n  test_keys:\n    - {label: Basic key, value: 'sk_test_123:', in: basic}\n");

    expect($result['errors'])->toBe([])
        ->and(PreviewManifest::fromArray($result['data'])->app(null)->api->testKeys[0]->placement)->toBe('basic');
});
