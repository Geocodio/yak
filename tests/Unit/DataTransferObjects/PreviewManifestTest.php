<?php

use App\DataTransferObjects\ApiAppConfig;
use App\DataTransferObjects\PreviewManifest;

const PREVIEW_MANIFEST_FIELDS = [
    'port' => 80, 'health_probe_path' => '/', 'cold_start' => '', 'checkout_refresh' => '',
    'wake_timeout_seconds' => 1, 'cold_start_timeout_seconds' => 1,
    'checkout_refresh_timeout_seconds' => 1, 'health_probe_timeout_seconds' => 1,
];

/** Every field is given, so no config default is read. */
function previewManifest(array $fields = []): PreviewManifest
{
    return PreviewManifest::fromArray([...PREVIEW_MANIFEST_FIELDS, ...$fields]);
}

it('reads every field and writes the same array back', function () {
    $source = [
        'port' => 3000, 'health_probe_path' => '/up', 'cold_start' => 'docker compose up -d', 'checkout_refresh' => 'docker compose restart web',
        'wake_timeout_seconds' => 90, 'cold_start_timeout_seconds' => 45, 'checkout_refresh_timeout_seconds' => 30, 'health_probe_timeout_seconds' => 15,
    ];
    $manifest = PreviewManifest::fromArray($source);

    expect([
        $manifest->port, $manifest->healthProbePath, $manifest->coldStart, $manifest->checkoutRefresh,
        $manifest->wakeTimeoutSeconds, $manifest->coldStartTimeoutSeconds, $manifest->checkoutRefreshTimeoutSeconds, $manifest->healthProbeTimeoutSeconds,
    ])->toBe(array_values($source))
        ->and($manifest->toArray())->toBe($source);
});

it('has one implicit default app without apps', function () {
    $manifest = previewManifest(['port' => 8080]);

    expect($manifest->apps)->toHaveCount(1)
        ->and($manifest->apps[0]->name)->toBe('default')
        ->and($manifest->apps[0]->isDefault)->toBeTrue()
        ->and($manifest->apps[0]->port)->toBeNull()
        ->and($manifest->apps[0]->path)->toBe('/')
        ->and($manifest->apps[0]->api)->toBeNull()
        ->and($manifest->portFor($manifest->apps[0]))->toBe(8080)
        ->and($manifest->defaultPort())->toBe(8080)
        ->and($manifest->hasDeclaredApps())->toBeFalse()
        ->and($manifest->longestAppSuffixLength())->toBe(0)
        ->and($manifest->app(null))->toBe($manifest->apps[0])
        ->and($manifest->app('api'))->toBeNull()
        ->and($manifest->appForHostSuffix('default'))->toBeNull()
        ->and($manifest->toArray())->not->toHaveKey('api');
});

it('picks the app marked default, else the first', function () {
    $marked = previewManifest(['apps' => [['name' => 'api'], ['name' => 'web', 'default' => true]]]);
    $unmarked = previewManifest(['apps' => [['name' => 'api'], ['name' => 'web']]]);

    expect($marked->app(null)->name)->toBe('web')
        ->and($unmarked->app(null)->name)->toBe('api')
        ->and($marked->appForHostSuffix('api')->name)->toBe('api')
        ->and($marked->appForHostSuffix('web'))->toBeNull();
});

it('uses an app port, falls back to the manifest port, and sizes the hostname suffix', function () {
    $manifest = previewManifest(['apps' => [
        ['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 5173, 'path' => '/v1'], ['name' => 'worker'],
    ]]);

    expect($manifest->portFor($manifest->app('api')))->toBe(5173)
        ->and($manifest->portFor($manifest->app('web')))->toBe(80)
        ->and($manifest->app('api')->path)->toBe('/v1')
        ->and($manifest->hasDeclaredApps())->toBeTrue()
        ->and($manifest->longestAppSuffixLength())->toBe(8);
});

it('round-trips apps through toArray', function () {
    $source = [...PREVIEW_MANIFEST_FIELDS, 'apps' => [['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 3000, 'path' => '/v1']]];
    $manifest = PreviewManifest::fromArray($source);

    expect($manifest->toArray())->toBe($source)
        ->and(PreviewManifest::fromArray($manifest->toArray())->apps)->toEqual($manifest->apps);
});

it('puts an api block under each app and writes it back there', function () {
    $apps = [
        ['name' => 'web', 'default' => true],
        ['name' => 'api', 'api' => ['base_path' => '/v1', 'test_keys' => [['label' => 'Key', 'command' => 'echo k', 'in' => 'header', 'name' => 'X-Key']]]],
    ];
    $manifest = previewManifest(['apps' => $apps]);

    expect($manifest->app('web')->api)->toBeNull()
        ->and($manifest->app('api')->api->basePath)->toBe('/v1')
        ->and($manifest->app('api')->api->testKey('Other'))->toBeNull()
        ->and($manifest->hasTestKeys())->toBeTrue()
        ->and($manifest->toArray()['apps'])->toBe($apps)
        ->and($manifest->toArray())->not->toHaveKey('api');
});

it('tells an empty api block from none', function () {
    $empty = previewManifest(['api' => []]);

    expect($empty->app(null)->api)->toEqual(new ApiAppConfig(null, null, []))
        ->and($empty->toArray()['api'])->toBe([])
        ->and($empty->hasTestKeys())->toBeFalse()
        ->and(ApiAppConfig::fromArray(null))->toBeNull();
});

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
