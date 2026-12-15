<?php

use App\Services\RepositoryConfigParser;
use App\Services\RepositoryConfigSchemas;

dataset('yak schema files', ['config.yml', 'preview.yml', 'risk-profile.yml']);

function yakSchemaPath(string $file): string
{
    return dirname(__DIR__, 2) . '/schemas/' . basename($file, '.yml') . '.schema.json';
}

/**
 * Replaces every local `$ref` with the definition it points to.
 *
 * @param  array<string, mixed>  $node
 * @param  array<string, mixed>  $root
 * @return array<string, mixed>
 */
function yakInlineRefs(array $node, array $root): array
{
    if (isset($node['$ref'])) {
        $target = $root;
        foreach (explode('/', ltrim($node['$ref'], '#/')) as $segment) {
            $target = $target[$segment];
        }
        unset($node['$ref']);
        $node = [...$target, ...$node];
    }
    foreach ($node as $key => $child) {
        if (is_array($child) && $key !== 'enum') {
            $node[$key] = yakInlineRefs($child, $root);
        }
    }

    return $node;
}

/**
 * @param  array<string, mixed>  $schema
 * @return array<string, mixed>
 */
function yakSchemaKeyTree(array $schema): array
{
    $tree = [];
    foreach ($schema['properties'] ?? [] as $key => $child) {
        $tree[$key] = yakSchemaKeyTree($child);
    }
    if (isset($schema['items']['properties'])) {
        $tree['*'] = yakSchemaKeyTree($schema['items']);
    }

    return $tree;
}

it('has a schema whose id is its published url', function (string $file) {
    $schema = json_decode(file_get_contents(yakSchemaPath($file)), true, flags: JSON_THROW_ON_ERROR);

    expect($schema['$id'])->toBe(RepositoryConfigSchemas::url($file))
        ->and($schema['$schema'])->toBe('https://json-schema.org/draft/2020-12/schema')
        ->and($schema['additionalProperties'])->toBeFalse();
})->with('yak schema files');

it('allows exactly the keys the parser allows, at every level', function (string $file) {
    $schema = json_decode(file_get_contents(yakSchemaPath($file)), true, flags: JSON_THROW_ON_ERROR);

    expect(yakSchemaKeyTree(yakInlineRefs($schema, $schema)))->toEqual(RepositoryConfigParser::keyTree($file));
})->with('yak schema files');

it('matches the parser limits for every bounded value', function () {
    $schema = json_decode(file_get_contents(yakSchemaPath('config.yml')), true, flags: JSON_THROW_ON_ERROR);
    $approval = $schema['properties']['review']['properties']['approval']['properties'];

    expect($approval['max_files'])->toMatchArray(['minimum' => 1, 'maximum' => 100])
        ->and($approval['max_lines'])->toMatchArray(['minimum' => 1, 'maximum' => 5000])
        ->and($approval['max_risk_score'])->toMatchArray(['minimum' => 0, 'maximum' => 30])
        ->and($approval['min_confidence'])->toMatchArray(['minimum' => 80, 'maximum' => 100])
        ->and($approval['mode']['enum'])->toBe(['off', 'shadow', 'enforce'])
        ->and($schema['properties']['review']['properties']['comment_style']['enum'])->toBe(['labels', 'plain'])
        ->and($schema['properties']['ci']['enum'])->toBe(['github_actions', 'drone', 'none'])
        ->and($schema['properties']['co_owner_gate']['properties']['mode']['enum'])->toBe(['off', 'enforce']);

    $risk = json_decode(file_get_contents(yakSchemaPath('risk-profile.yml')), true, flags: JSON_THROW_ON_ERROR);

    expect($risk['properties']['version'])->toMatchArray(['const' => 2])
        ->and($risk['properties']['concerns']['maxItems'])->toBe(10)
        ->and($risk['properties']['concerns']['items']['properties']['approval']['enum'])->toBe(['always_human', 'when_tested']);
});

/**
 * @param  array<string, mixed>  $schema
 * @return list<string>
 */
function yakOpenObjectPaths(array $schema, string $path = '#'): array
{
    $open = [];
    if (isset($schema['properties']) && ($schema['additionalProperties'] ?? null) !== false) {
        $open[] = $path;
    }
    foreach ($schema['properties'] ?? [] as $key => $child) {
        array_push($open, ...yakOpenObjectPaths($child, "{$path}/{$key}"));
    }
    if (isset($schema['items'])) {
        array_push($open, ...yakOpenObjectPaths($schema['items'], "{$path}/items"));
    }

    return $open;
}

it('closes every object at every depth', function (string $file) {
    $schema = json_decode(file_get_contents(yakSchemaPath($file)), true, flags: JSON_THROW_ON_ERROR);

    expect(yakOpenObjectPaths(yakInlineRefs($schema, $schema)))->toBe([]);
})->with('yak schema files');

it('requires exactly the keys the parser requires', function () {
    $load = fn (string $file): array => json_decode(file_get_contents(yakSchemaPath($file)), true, flags: JSON_THROW_ON_ERROR);

    $config = $load('config.yml');
    $risk = $load('risk-profile.yml');

    expect($config['required'])->toBe(['version'])
        ->and($config['properties']['review']['properties']['approval']['required'])->toBe(['mode'])
        ->and($load('preview.yml')['required'])->toBe(['port', 'health_probe_path'])
        ->and($risk['required'])->toBe(['version', 'concerns'])
        ->and($risk['properties']['concerns']['items']['required'])->toBe(['name', 'approval', 'description']);
});

it('describes both forms of the data block with the parser limits', function () {
    $data = json_decode(file_get_contents(yakSchemaPath('config.yml')), true, flags: JSON_THROW_ON_ERROR)['properties']['data'];
    $properties = $data['properties'];

    expect($data['oneOf'])->toHaveCount(2)
        ->and($properties['command']['maxLength'])->toBe(500)
        ->and($properties['check_every_hours'])->toMatchArray(['minimum' => 1, 'maximum' => 168, 'default' => 24])
        ->and($properties['secrets'])->toMatchArray(['maxItems' => 10, 'uniqueItems' => true])
        ->and($properties['name']['maxLength'])->toBe(40)
        ->and($properties['version_file']['maxLength'])->toBe(200);
});

it('accepts only a folder strictly inside the allowed roots as a dataset mount path', function (string $path, bool $isValid) {
    $schema = json_decode(file_get_contents(yakSchemaPath('config.yml')), true, flags: JSON_THROW_ON_ERROR);
    $pattern = $schema['properties']['data']['properties']['mount_path']['pattern'];

    expect(preg_match('~' . str_replace('~', '\~', $pattern) . '~', $path) === 1)->toBe($isValid);
})->with([
    ['/opt/x', false],
    ['/workspace/', false],
    ['/data', false],
    ['/data/geo', true],
]);
