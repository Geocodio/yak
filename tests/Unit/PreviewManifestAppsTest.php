<?php

use App\DataTransferObjects\PreviewManifest;
use App\Services\RepositoryConfigParser;
use Tests\TestCase;

uses(TestCase::class);

function parseApps(string $apps): array
{
    return (new RepositoryConfigParser)->parse('preview.yml', "port: 80\nhealth_probe_path: /\n{$apps}")['errors'];
}

it('has one implicit default app without apps', function () {
    $manifest = PreviewManifest::fromArray(['port' => 8080]);

    expect($manifest->apps)->toHaveCount(1)
        ->and($manifest->apps[0]->name)->toBe('default')
        ->and($manifest->apps[0]->isDefault)->toBeTrue()
        ->and($manifest->apps[0]->port)->toBeNull()
        ->and($manifest->apps[0]->path)->toBe('/')
        ->and($manifest->portFor($manifest->apps[0]))->toBe(8080)
        ->and($manifest->hasDeclaredApps())->toBeFalse()
        ->and($manifest->longestAppSuffixLength())->toBe(0)
        ->and($manifest->app(null))->toBe($manifest->apps[0])
        ->and($manifest->app('api'))->toBeNull();
});

it('picks the app marked default, else the first', function () {
    $marked = PreviewManifest::fromArray(['port' => 80, 'apps' => [['name' => 'api'], ['name' => 'web', 'default' => true]]]);
    $unmarked = PreviewManifest::fromArray(['port' => 80, 'apps' => [['name' => 'api'], ['name' => 'web']]]);

    expect($marked->app(null)->name)->toBe('web')
        ->and($unmarked->app(null)->name)->toBe('api');
});

it('uses an app port, falls back to the manifest port, and sizes the hostname suffix', function () {
    $manifest = PreviewManifest::fromArray(['port' => 80, 'apps' => [
        ['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 5173, 'path' => '/v1'], ['name' => 'worker'],
    ]]);

    expect($manifest->portFor($manifest->app('api')))->toBe(5173)
        ->and($manifest->portFor($manifest->app('web')))->toBe(80)
        ->and($manifest->app('api')->path)->toBe('/v1')
        ->and($manifest->hasDeclaredApps())->toBeTrue()
        ->and($manifest->longestAppSuffixLength())->toBe(8);
});

it('round-trips apps through toArray', function () {
    $source = [
        'port' => 80, 'health_probe_path' => '/', 'cold_start' => '', 'checkout_refresh' => '',
        'wake_timeout_seconds' => 1, 'cold_start_timeout_seconds' => 1,
        'checkout_refresh_timeout_seconds' => 1, 'health_probe_timeout_seconds' => 1,
        'apps' => [['name' => 'web', 'default' => true], ['name' => 'api', 'port' => 3000, 'path' => '/v1']],
    ];

    expect(PreviewManifest::fromArray($source)->toArray())->toBe($source)
        ->and(PreviewManifest::fromArray(PreviewManifest::fromArray($source)->toArray())->apps)->toEqual(PreviewManifest::fromArray($source)->apps);
});

it('accepts valid apps and rejects bad ones, naming the field', function () {
    expect(parseApps("apps:\n  - name: web\n    default: true\n  - name: my-api\n    port: 3000\n    path: /v1\n"))->toBe([])
        ->and(parseApps("apps:\n  - name: web\n  - name: web\n"))->toContain('apps.0.name: The apps.0.name field has a duplicate value.')
        ->and(implode(';', parseApps("apps:\n  - name: web\n    default: true\n  - name: api\n    default: true\n")))->toContain('apps: at most one app')
        ->and(implode(';', parseApps("apps:\n  - name: Api\n")))->toContain('apps.0.name')
        ->and(implode(';', parseApps("apps:\n  - name: -api\n")))->toContain('apps.0.name')
        ->and(implode(';', parseApps('apps:' . "\n  - name: " . str_repeat('a', 21) . "\n")))->toContain('apps.0.name');
});

it('accepts an OpenAPI file in the repository or a path the app serves, never one with ..', function () {
    expect(parseApps("api:\n  openapi: docs/openapi.yml\n"))->toBe([])
        ->and(parseApps("api:\n  openapi: /openapi.json\n"))->toBe([])
        ->and(implode(';', parseApps("api:\n  openapi: ../secret.yml\n")))->toContain('or a path the app serves')
        ->and(implode(';', parseApps("api:\n  openapi: /docs/../secret\n")))->toContain('or a path the app serves');
});
