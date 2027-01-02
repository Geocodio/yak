<?php

use App\DataTransferObjects\PreviewManifest;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Services\Threads\Api\OpenApiEndpoints;
use App\Services\Threads\Api\TimeLimit;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\LocalGitSandboxManager;

beforeEach(function (): void {
    $this->tempDir = sys_get_temp_dir() . '/yak-openapi-' . uniqid();
    $this->git = new LocalGitSandboxManager;
    $this->git->workspace = "{$this->tempDir}/workspace";
    mkdir($this->git->workspace, 0777, true);
    app()->instance(SandboxManager::class, $this->git);
    config(['yak.sandbox.workspace_path' => $this->git->workspace]);
    // Not saved: only the tests with a merge base need a row.
    $this->thread = (new Thread)->forceFill(['id' => 1, 'sandbox_state' => ThreadSandboxState::Running]);
    $this->manifest = fn (array $data) => app(ThreadPreviewDevServer::class)->cacheManifest($this->thread, PreviewManifest::fromArray(['port' => 3000, ...$data]));
    $this->write = function (string $path, string $content): void {
        File::ensureDirectoryExists(dirname("{$this->git->workspace}/{$path}"));
        file_put_contents("{$this->git->workspace}/{$path}", $content);
    };
    $this->commit = function (): string {
        $git = ['git', '-c', 'user.name=T', '-c', 'user.email=t@example.com', '-c', 'maintenance.auto=false'];
        $run = fn (string ...$command): string => trim(Process::path($this->git->workspace)->run([...$git, ...$command])->throw()->output());
        is_dir("{$this->git->workspace}/.git") || $run('init', '-q');
        $run('add', '-A');
        $run('commit', '-q', '--allow-empty', '-m', 'spec');

        return $run('rev-parse', 'HEAD');
    };
    $this->mergeBase = function (string $sha): void {
        if (! $this->thread->exists) {
            $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
        }
        ThreadDiff::query()->where('thread_id', $this->thread->id)->delete();
        ThreadDiff::factory()->create(['thread_id' => $this->thread->id, 'base_sha' => $sha]);
    };
    $this->endpoints = fn (?string $app = null): array => app(OpenApiEndpoints::class)->for($this->thread, $app);
    $this->sandboxAnswers = function (mixed ...$results): FakeSandboxManager {
        $fake = new FakeSandboxManager;
        array_map($fake->queueExecResult(...), $results);
        app()->instance(SandboxManager::class, $fake);

        return $fake;
    };
});

afterEach(fn () => File::deleteDirectory($this->tempDir));

const OPENAPI_WIDGETS = <<<'YAML'
openapi: 3.0.3
servers:
  - url: https://api.example.com/{version}/
    variables:
      version: { default: v2 }
paths:
  /widgets:
    parameters:
      - $ref: '#/components/parameters/Trace'
      - { name: format, in: query, description: replaced by the operation, schema: { type: string } }
    get:
      summary: List widgets
      parameters:
        - name: q
          in: query
          required: true
          description: The search text.
          schema: { type: string, minLength: 3, maxLength: 9, example: red }
        - name: fields
          in: query
          explode: false
          schema: { type: array, items: { $ref: '#/components/schemas/Field' } }
        - name: tags
          in: query
          schema: { type: array, items: { type: string, enum: [a, b] } }
        - { name: format, in: query, schema: { type: string, enum: [json, xml], default: json } }
        - { name: flag, in: query, schema: { type: boolean, default: false } }
        - { name: at, in: query, schema: { type: [integer, 'null'], format: int64, minimum: 1, maximum: 5 } }
        - { name: cookie_thing, in: cookie, schema: { type: string } }
        - { in: query }
        - { $ref: 'https://example.com/other.yml#/Parameter' }
  /widgets/{id}:
    parameters:
      - { name: id, in: path, schema: { type: integer } }
    put:
      requestBody:
        $ref: '#/components/requestBodies/Widget'
    head: {}
    trace: {}
  /uploads:
    post:
      requestBody:
        content:
          multipart/form-data; boundary=x: { schema: { type: object } }
  /mixed:
    post:
      requestBody:
        content:
          multipart/form-data: { schema: { type: object } }
          application/json:
            schema: { type: object }
            examples:
              second: { value: { b: 2 } }
              no_value: { summary: x }
              first: { value: '{"a":1}' }
  /single:
    patch:
      requestBody:
        content:
          application/json: { example: { one: 1 } }
    delete:
      requestBody:
        content:
          text/plain: { schema: { type: string } }
components:
  parameters:
    Trace: { name: X-Trace, in: header, schema: { type: string } }
  schemas:
    Field: { type: string, enum: [name, size] }
    'A/B': { type: string, default: slash }
    Widget:
      type: object
      properties:
        name: { type: string }
        size: { type: integer }
        price: { type: number }
        active: { type: boolean }
        given: { type: string, example: given }
        kind: { type: string, enum: [round, square] }
        linked: { $ref: '#/components/schemas/A~1B' }
        either: { oneOf: [{ type: integer }, { type: string }] }
        any: { anyOf: [{ type: boolean }] }
        merged: { allOf: [{ type: object, properties: { x: { type: string } } }, { properties: { y: { type: integer } } }] }
        list: { type: array, items: { type: string } }
        nothing: { type: 'null' }
        owner:
          type: object
          properties:
            contact:
              type: object
              properties:
                label: { type: string }
                place: { type: object, properties: { width: { type: number } } }
                others: { type: array, items: { type: string } }
        child: { $ref: '#/components/schemas/Widget' }
  requestBodies:
    Widget:
      content:
        application/json: { schema: { $ref: '#/components/schemas/Widget' } }
YAML;

function openApiEndpoint(array $answer, string $method, string $path): array
{
    return collect($answer['endpoints'])->first(fn (array $endpoint): bool => $endpoint['method'] === $method && $endpoint['path'] === $path) ?? [];
}

it('reads the endpoints of a YAML file with references, merged parameters and hints', function () {
    ($this->write)('openapi.yml', OPENAPI_WIDGETS);

    $answer = ($this->endpoints)();
    $widgets = openApiEndpoint($answer, 'GET', '/v2/widgets');
    $parameters = collect($widgets['parameters'])->keyBy('name');

    expect($answer)->toMatchArray(['state' => 'ready', 'file' => 'openapi.yml', 'error' => null, 'isCut' => false])
        ->and(array_map(fn (array $endpoint): string => "{$endpoint['method']} {$endpoint['path']}", $answer['endpoints']))
        ->toBe(['GET /v2/widgets', 'PUT /v2/widgets/{id}', 'POST /v2/uploads', 'POST /v2/mixed', 'PATCH /v2/single', 'DELETE /v2/single'])
        ->and($widgets)->toMatchArray(['summary' => 'List widgets', 'isCut' => false, 'isChanged' => false])
        ->and($parameters->keys()->all())->toBe(['X-Trace', 'format', 'q', 'fields', 'tags', 'flag', 'at'])
        ->and($parameters['X-Trace'])->toMatchArray(['in' => 'header', 'isRequired' => false])
        ->and($parameters['q'])->toMatchArray(['isRequired' => true, 'description' => 'The search text.', 'isList' => false, 'isRepeated' => false, 'options' => [], 'hint' => 'string, shortest 3, longest 9, example red', 'isChanged' => false])
        ->and($parameters['format'])->toMatchArray(['description' => '', 'options' => ['json', 'xml'], 'isOptionsCut' => false, 'isRequired' => false, 'hint' => 'string, default json'])
        ->and($parameters['fields'])->toMatchArray(['isList' => true, 'isRepeated' => false, 'options' => ['name', 'size'], 'hint' => 'list of string'])
        ->and($parameters['tags'])->toMatchArray(['isList' => false, 'isRepeated' => true, 'options' => ['a', 'b']])
        ->and($parameters['flag']['hint'])->toBe('boolean, default false')
        ->and($parameters['at']['hint'])->toBe('integer/null (int64), minimum 1, maximum 5')
        ->and(openApiEndpoint($answer, 'PUT', '/v2/widgets/{id}')['parameters'])->toHaveCount(1)
        ->and(openApiEndpoint($answer, 'PUT', '/v2/widgets/{id}')['parameters'][0])->toMatchArray(['name' => 'id', 'in' => 'path', 'isRequired' => true]);
});

it('offers body examples from the file or a skeleton of the schema three levels deep, never for multipart', function () {
    ($this->write)('openapi.yml', OPENAPI_WIDGETS);

    $answer = ($this->endpoints)();
    $put = openApiEndpoint($answer, 'PUT', '/v2/widgets/{id}');
    $mixed = openApiEndpoint($answer, 'POST', '/v2/mixed');
    $skeleton = json_decode($put['bodyExamples'][0]['value'], true);
    $owner = ['contact' => ['label' => '', 'place' => [], 'others' => []]];
    $level = fn (mixed $child): array => [
        'name' => '', 'size' => 0, 'price' => 0, 'active' => false, 'given' => 'given', 'kind' => 'round', 'linked' => 'slash',
        'either' => 0, 'any' => false, 'merged' => ['x' => '', 'y' => 0], 'list' => [''], 'nothing' => null,
        'owner' => $owner, 'child' => $child,
    ];

    expect($put)->toMatchArray(['bodyTypes' => ['application/json'], 'isUploadOnly' => false])
        ->and($put['bodyExamples'])->toHaveCount(1)
        ->and($put['bodyExamples'][0])->toMatchArray(['name' => 'From the schema', 'isCut' => false])
        ->and($skeleton['owner'])->toBe($owner)
        ->and($skeleton['child']['child']['child'])->toBe([])
        ->and(array_keys($skeleton))->toBe(array_keys($level(null)))
        ->and(array_diff_key($skeleton, ['child' => 1]))->toBe(array_diff_key($level(null), ['child' => 1]))
        ->and($mixed)->toMatchArray(['bodyTypes' => ['application/json'], 'isUploadOnly' => false])
        ->and(array_column($mixed['bodyExamples'], 'name'))->toBe(['second', 'first'])
        ->and($mixed['bodyExamples'][0]['value'])->toBe("{\n    \"b\": 2\n}")
        ->and($mixed['bodyExamples'][1]['value'])->toBe('{"a":1}')
        ->and(openApiEndpoint($answer, 'POST', '/v2/uploads'))->toMatchArray(['bodyTypes' => [], 'isUploadOnly' => true, 'bodyExamples' => []])
        ->and(openApiEndpoint($answer, 'PATCH', '/v2/single')['bodyExamples'])->toBe([['name' => 'Example', 'value' => "{\n    \"one\": 1\n}", 'isCut' => false]])
        ->and(openApiEndpoint($answer, 'DELETE', '/v2/single'))->toMatchArray(['bodyTypes' => ['text/plain'], 'isUploadOnly' => false, 'bodyExamples' => []]);
});

it('ends a reference that points back at itself', function () {
    ($this->write)('openapi.yml', <<<'YAML'
paths:
  /loop:
    post:
      parameters: [{ $ref: '#/components/schemas/Loop' }]
      requestBody:
        content:
          application/json: { schema: { $ref: '#/components/schemas/Loop' } }
components:
  schemas:
    Loop: { $ref: '#/components/schemas/Loop' }
YAML);

    expect(($this->endpoints)()['endpoints'][0])->toMatchArray(['parameters' => [], 'bodyExamples' => []]);
});

it('takes the base path of the preview settings before the one of the server or of a Swagger file', function () {
    ($this->write)('docs/openapi.json', '{"basePath":"/swagger/","paths":{"/ping":{"get":{}}}}');
    expect(($this->endpoints)())->toMatchArray(['file' => 'docs/openapi.json'])
        ->and(($this->endpoints)()['endpoints'][0]['path'])->toBe('/swagger/ping');

    ($this->manifest)(['api' => ['base_path' => '/v3/']]);
    expect(($this->endpoints)()['endpoints'][0]['path'])->toBe('/v3/ping');
});

it('reads servers that are not what they should be as no base path', function (string $servers) {
    ($this->write)('openapi.json', "{\"servers\":{$servers},\"paths\":{\"/a\":{\"get\":{}}}}");

    expect(($this->endpoints)()['endpoints'][0]['path'])->toBe('/a');
})->with([
    'a string' => ['"https://example.com/v1"'],
    'a list of strings' => ['["https://example.com/v1"]'],
    'a url that is a number' => ['[{"url":5}]'],
]);

it('drops a server variable that has no usable default', function (string $variables) {
    ($this->write)('openapi.json', "{\"servers\":[{\"url\":\"https://example.com/{x}/v1\",\"variables\":{$variables}}],\"paths\":{\"/a\":{\"get\":{}}}}");

    expect(($this->endpoints)()['endpoints'][0]['path'])->toBe('/v1/a');
})->with(['not a map' => ['"x"'], 'a string' => ['{"x":"y"}']]);

it('keeps the base path when a server variable has no default', function (string $url, string $expected) {
    ($this->write)('openapi.json', "{\"servers\":[{\"url\":\"{$url}\"}],\"paths\":{\"/a\":{\"get\":{}}}}");

    expect(($this->endpoints)()['endpoints'][0]['path'])->toBe($expected);
})->with([
    'at the start of a path' => ['/{x}/v1', '/v1/a'],
    'the host' => ['https://{host}/v1', '/v1/a'],
    'the host before a port' => ['https://{host}:8080/v1', '/v1/a'],
    'the scheme' => ['{scheme}://example.com/v1', '/v1/a'],
    'the whole server' => ['{server}/v1', '/v1/a'],
    'none, in an address without a scheme' => ['//example.com/v1', '/v1/a'],
]);

it('looks in the root, then docs, then resources, and takes yml before yaml before json', function () {
    foreach (['resources/openapi.yml', 'docs/openapi.json', 'docs/openapi.yaml', 'docs/openapi.yml', 'openapi.json'] as $file) {
        ($this->write)($file, '{"paths":{}}');

        expect(($this->endpoints)()['file'])->toBe($file);
    }
});

it('reads the file the preview settings of the chosen app name', function () {
    ($this->write)('openapi.yml', "paths:\n  /wrong: {get: {}}\n");
    ($this->write)('specs/api.yaml', "paths:\n  /right: {get: {}}\n");
    ($this->manifest)(['api' => ['openapi' => './specs/api.yaml']]);

    expect(($this->endpoints)())->toMatchArray(['file' => 'specs/api.yaml'])
        ->and(($this->endpoints)()['endpoints'][0]['path'])->toBe('/right');

    ($this->manifest)(['apps' => [['name' => 'web', 'port' => 3000], ['name' => 'admin', 'port' => 3001, 'api' => ['openapi' => 'specs/api.yaml']]]]);

    expect(($this->endpoints)('admin')['file'])->toBe('specs/api.yaml')
        ->and(($this->endpoints)('web')['file'])->toBe('openapi.yml');
});

it('answers none without a file and says so when the settings name a missing one', function () {
    expect(($this->endpoints)())->toBe(['state' => 'none', 'file' => null, 'error' => null, 'isCut' => false, 'endpoints' => []]);

    ($this->manifest)(['api' => ['openapi' => 'api/spec.yml']]);

    expect(($this->endpoints)())->toMatchArray(['state' => 'none', 'error' => 'The preview settings name api/spec.yml, but this branch has no such file.']);
});

it('refuses a path of the settings that leaves the repository without running anything', function (string $path) {
    ($this->manifest)(['api' => ['openapi' => $path]]);

    expect(($this->endpoints)())->toMatchArray(['state' => 'invalid', 'error' => 'The OpenAPI path in the preview settings must point to a file inside the repository.', 'endpoints' => []])
        ->and($this->git->calls)->toBe([]);
})->with(['../secret.yml', 'docs/../../secret.yml', "a\nb.yml"]);

it('refuses a file that is a link or lies behind a linked folder', function (string $kind) {
    $outside = "{$this->tempDir}/outside";
    mkdir($outside);
    file_put_contents("{$outside}/openapi.yml", "paths:\n  /leak: {get: {}}\n");
    ($this->write)('real.yml', "paths:\n  /real: {get: {}}\n");
    match ($kind) {
        'a link out' => symlink("{$outside}/openapi.yml", "{$this->git->workspace}/openapi.yml"),
        'a link in' => symlink("{$this->git->workspace}/real.yml", "{$this->git->workspace}/openapi.yml"),
        'a folder out' => symlink($outside, "{$this->git->workspace}/docs"),
        'a dangling link' => symlink("{$outside}/missing.yml", "{$this->git->workspace}/openapi.yml"),
    };

    expect(($this->endpoints)())->toMatchArray(['state' => 'invalid', 'file' => null, 'error' => 'The OpenAPI file must be inside the repository, not a link to somewhere else.', 'endpoints' => []]);
})->with(['a link out', 'a link in', 'a folder out', 'a dangling link']);

it('answers invalid with a sentence for a file it cannot use', function (string $file, string $content, string $error) {
    ($this->write)($file, $content);

    $answer = ($this->endpoints)();

    expect($answer)->toMatchArray(['state' => 'invalid', 'file' => $file, 'endpoints' => []])
        ->and($answer['error'])->toMatch($error);
})->with([
    'broken YAML' => ['openapi.yml', "openapi: 3.0.0\npaths:\n  /a:\n    get: [unclosed\n", '/\AThe OpenAPI file is not valid YAML on line \d+\.\z/'],
    'broken JSON' => ['openapi.json', '{"paths": ', '/\AThe OpenAPI file is not valid JSON\.\z/'],
    'JSON too deep' => ['openapi.json', str_repeat('[', 600) . str_repeat(']', 600), '/\AThe OpenAPI file is nested deeper than 512 levels\.\z/'],
    'no paths' => ['openapi.yml', "openapi: 3.0.0\ninfo: {title: x}\n", '/\AThe OpenAPI file has no paths\.\z/'],
    'not a map' => ['openapi.yml', 'text', '/\AThe OpenAPI file has no paths\.\z/'],
    // The parser refuses a document whose aliases expand to more nodes than its length allows.
    'an alias bomb' => ['openapi.yml', 'a0: &a0 [x, x, x, x, x, x, x, x, x, x]' . "\n" . implode("\n", array_map(fn (int $level): string => "a{$level}: &a{$level} [" . implode(', ', array_fill(0, 10, '*a' . ($level - 1))) . ']', range(1, 9))) . "\npaths: {}\n", '/\AThe OpenAPI file is not valid YAML/'],
]);

it('says why the sandbox could not read the file', function (int|string $result, string $error) {
    ($this->manifest)([]);
    ($this->sandboxAnswers)($result === 'throws' ? new RuntimeException('gone') : Process::result(exitCode: $result));

    expect(($this->endpoints)())->toMatchArray(['state' => 'invalid', 'error' => $error]);
})->with([
    'the time limit' => [TimeLimit::TIMED_OUT, 'Reading the OpenAPI file took too long.'],
    'a failed script' => [1, 'Yak could not read the OpenAPI file.'],
    'a sandbox error' => ['throws', 'Yak could not read the OpenAPI file.'],
]);

it('never wakes a sandbox that is not running or belongs to a device', function (array $attributes) {
    $this->thread->forceFill($attributes);
    ($this->write)('openapi.yml', OPENAPI_WIDGETS);

    expect(($this->endpoints)())->toBe(['state' => 'asleep', 'file' => null, 'error' => null, 'isCut' => false, 'endpoints' => []])
        ->and($this->git->calls)->toBe([]);
})->with([
    'stopped' => [['sandbox_state' => ThreadSandboxState::Stopped]],
    'paused' => [['sandbox_state' => ThreadSandboxState::Paused]],
    'destroyed' => [['sandbox_state' => ThreadSandboxState::Destroyed]],
    'on a device' => [['owner_side' => ThreadOwnerSide::Device]],
]);

it('runs the settings, the file and the merge base reads in the sandbox under a time limit', function () {
    ($this->write)('openapi.yml', "paths:\n  /a: {get: {}}\n");
    ($this->mergeBase)(($this->commit)());

    ($this->endpoints)();
    $calls = array_column($this->git->calls, 'arguments');

    expect($calls)->toHaveCount(3)
        ->and($calls[0]['command'][5])->toBe('cat');

    foreach ($calls as $call) {
        expect($call['command'][2])->toBe(TimeLimit::SCRIPT)
            ->and($call['command'][4])->toBe('20')
            ->and($call['timeout'])->toBe(TimeLimit::hostSeconds(20));
    }
});

it('marks what differs from the file at the merge base, references resolved', function () {
    $spec = <<<'YAML'
paths:
  /widgets:
    get:
      parameters:
        - { name: q, in: query, schema: { type: string } }
    put:
      requestBody:
        content:
          application/json: { schema: { $ref: '#/components/schemas/Size' } }
  /kept:
    parameters:
      - { name: id, in: query, schema: { type: string } }
    get: { summary: Kept }
  /last:
    get: { summary: Last }
components:
  schemas:
    Size: { type: integer }
YAML;
    ($this->write)('openapi.yml', $spec);
    ($this->mergeBase)(($this->commit)());

    $flags = fn (): array => collect(($this->endpoints)()['endpoints'])->mapWithKeys(fn (array $endpoint): array => ["{$endpoint['method']} {$endpoint['path']}" => $endpoint['isChanged']])->all();
    expect(array_values($flags()))->toBe([false, false, false, false]);

    // Text that moved without changing its content.
    [$head, $components] = explode('components:', $spec);
    ($this->write)('openapi.yml', "# A comment\ncomponents:{$components}\n{$head}");
    expect(array_values($flags()))->toBe([false, false, false, false]);

    $changed = str_replace('Size: { type: integer }', 'Size: { type: string }', $spec);
    $changed = str_replace("      parameters:\n", "      parameters:\n        - { name: extra, in: query }\n", $changed);
    $changed = str_replace("  /last:\n", "  /fresh:\n    get: {}\n  /last:\n", $changed);
    ($this->write)('openapi.yml', $changed);

    expect($flags())->toBe(['GET /widgets' => true, 'PUT /widgets' => true, 'GET /kept' => false, 'GET /fresh' => true, 'GET /last' => false])
        ->and(collect(($this->endpoints)()['endpoints'][0]['parameters'])->pluck('isChanged', 'name')->all())->toBe(['extra' => true, 'q' => false]);

    ($this->write)('openapi.yml', str_replace('{ name: id, in: query, schema: { type: string } }', '{ name: id, in: query, schema: { type: integer } }', $spec));

    expect($flags())->toMatchArray(['GET /kept' => true, 'GET /last' => false])
        ->and(($this->endpoints)()['endpoints'][2]['parameters'][0]['isChanged'])->toBeTrue();
});

it('marks nothing as changed when the merge base has no usable file', function (?string $base) {
    $base === null ? ($this->write)('README.md', 'x') : ($this->write)('openapi.yml', $base);
    ($this->mergeBase)(($this->commit)());
    ($this->write)('openapi.yml', "paths:\n  /a:\n    get: {parameters: [{name: q, in: query}]}\n");

    $endpoint = ($this->endpoints)()['endpoints'][0];

    expect($endpoint['isChanged'])->toBeFalse()
        ->and($endpoint['parameters'][0]['isChanged'])->toBeFalse();
})->with([
    'no file' => [null],
    'broken YAML' => ["paths:\n  /a:\n    get: [broken\n"],
    'no paths' => ['info: {}'],
    'over 5 MB' => ["paths: {}\n#" . str_repeat('x', OpenApiEndpoints::MAXIMUM_BYTES)],
]);

it('answers again from the new merge base and not from what it kept for the old one', function () {
    ($this->write)('openapi.yml', "paths:\n  /a: {get: {summary: one}}\n");
    ($this->mergeBase)(($this->commit)());
    ($this->write)('openapi.yml', "paths:\n  /a: {get: {summary: two}}\n");
    $first = ($this->endpoints)();

    expect($first['endpoints'][0]['isChanged'])->toBeTrue()
        ->and(($this->endpoints)())->toBe($first);

    ($this->mergeBase)(($this->commit)());

    expect(($this->endpoints)()['endpoints'][0]['isChanged'])->toBeFalse();
});

// JSON keeps the parse fast, so that a file of the full size fits in a test.
it('reads a file of exactly 5 MB and its merge base in bounded memory and refuses one byte more', function () {
    $schemas = implode(',', array_map(fn (int $number): string => "\"S{$number}\":{\"type\":\"object\",\"properties\":{\"a\":{\"type\":\"string\"},\"b\":{\"type\":\"integer\"}}}", range(1, 48000)));
    $spec = str_pad("{\"paths\":{\"/m\":{\"get\":{}}},\"components\":{\"schemas\":{{$schemas}}}}", OpenApiEndpoints::MAXIMUM_BYTES);
    expect(strlen($spec))->toBe(5242880);
    ($this->write)('openapi.json', $spec);
    ($this->mergeBase)(($this->commit)());
    unset($schemas);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage(true);

    $answer = ($this->endpoints)();

    expect(memory_get_peak_usage(true) - $before)->toBeLessThan(250 * 1024 * 1024)
        ->and($answer['state'])->toBe('ready')
        ->and($answer['endpoints'][0]['isChanged'])->toBeFalse();

    ($this->write)('openapi.json', "{$spec} ");

    expect(($this->endpoints)())->toMatchArray(['state' => 'invalid', 'file' => 'openapi.json', 'error' => 'The OpenAPI file is larger than 5 MB.', 'endpoints' => []]);
});

it('lists at most 5,000 options of a parameter, 20,000 of an endpoint and 100,000 of the answer', function () {
    $values = implode(',', range(100000, 105000));
    $five = implode(',', array_map(fn (int $number): string => "{name: p{$number}, in: query, schema: {\$ref: '#/components/schemas/E'}}", range(1, 5)));
    $paths = implode("\n", array_map(fn (int $number): string => "  /o{$number}: {get: {parameters: [{$five}]}}", range(1, 6)));
    ($this->write)('openapi.yml', "paths:\n{$paths}\ncomponents:\n  schemas:\n    E: {type: integer, enum: [{$values}]}\n");

    $answer = ($this->endpoints)();
    $counts = fn (int $endpoint): array => array_map(fn (array $parameter): int => count($parameter['options']), $answer['endpoints'][$endpoint]['parameters']);
    $cut = fn (int $endpoint): array => array_column($answer['endpoints'][$endpoint]['parameters'], 'isOptionsCut');

    expect($counts(0))->toBe([5000, 5000, 5000, 5000, 0])
        ->and($cut(0))->toBe([true, true, true, true, true])
        ->and($counts(4))->toBe([5000, 5000, 5000, 5000, 0])
        ->and($counts(5))->toBe([0, 0, 0, 0, 0])
        ->and($cut(5))->toBe([true, true, true, true, true]);
});

it('does not call a list of exactly 5,000 options cut', function () {
    $values = implode(',', range(1, 5000));
    ($this->write)('openapi.yml', "paths:\n  /a: {get: {parameters: [{name: n, in: query, schema: {enum: [{$values}, [nested]]}}, {name: b, in: query, schema: {enum: [true, false]}}]}}\n");

    $parameters = ($this->endpoints)()['endpoints'][0]['parameters'];

    expect($parameters[0]['options'])->toHaveCount(5000)
        ->and($parameters[0]['isOptionsCut'])->toBeFalse()
        ->and($parameters[1]['options'])->toBe(['true', 'false']);
});

it('lists at most 200 parameters of an operation', function () {
    $parameters = implode(',', array_map(fn (int $number): string => "{\"name\":\"p{$number}\",\"in\":\"query\"}", range(1, 201)));
    ($this->write)('openapi.json', "{\"paths\":{\"/a\":{\"get\":{\"parameters\":[{$parameters}]}}}}");

    $endpoint = ($this->endpoints)()['endpoints'][0];

    expect($endpoint['parameters'])->toHaveCount(200)
        ->and($endpoint['isCut'])->toBeTrue();
});

it('lists at most 2,000 endpoints', function (int $count, bool $isCut) {
    $paths = implode(',', array_map(fn (int $number): string => "\"/p{$number}\":{\"get\":{}}", range(1, $count)));
    ($this->write)('openapi.json', "{\"paths\":{{$paths}}}");

    $answer = ($this->endpoints)();

    expect($answer['endpoints'])->toHaveCount(2000)
        ->and($answer['isCut'])->toBe($isCut);
})->with([[2000, false], [2001, true]]);

it('cuts the whole answer at 2 MB', function () {
    $parameters = array_map(fn (int $number): array => ['$ref' => "#/components/parameters/P{$number}"], range(1, 200));
    $components = collect(range(1, 200))->mapWithKeys(fn (int $number): array => ["P{$number}" => ['name' => "p{$number}", 'in' => 'query', 'description' => str_repeat('d', 1000)]])->all();
    $paths = collect(range(1, 12))->mapWithKeys(fn (int $number): array => ["/o{$number}" => ['get' => ['parameters' => $parameters]]])->all();
    ($this->write)('openapi.json', (string) json_encode(['paths' => $paths, 'components' => ['parameters' => $components]]));

    $answer = ($this->endpoints)();
    $bytes = strlen((string) json_encode($answer['endpoints']));

    expect($answer['isCut'])->toBeTrue()
        ->and($bytes)->toBeLessThanOrEqual(2097152 + 20)
        ->and($bytes + $bytes / count($answer['endpoints']))->toBeGreaterThan(2097152);
});

it('cuts a body example at 100 KB', function (int $length, bool $isCut) {
    ($this->write)('openapi.yml', "paths:\n  /t: {post: {requestBody: {content: {text/plain: {example: '" . str_repeat('a', $length) . "'}}}}}\n");

    $example = ($this->endpoints)()['endpoints'][0]['bodyExamples'][0];

    expect(strlen($example['value']))->toBe(102400)
        ->and($example['isCut'])->toBe($isCut);
})->with([[102400, false], [102401, true]]);

it('cuts a skeleton that is wide through shared references', function () {
    $properties = implode(',', array_map(fn (int $number): string => "p{$number}: {\$ref: '#/components/schemas/Wide'}", range(1, 30)));
    ($this->write)('openapi.yml', "paths:\n  /w: {post: {requestBody: {content: {application/json: {schema: {\$ref: '#/components/schemas/Wide'}}}}}}\ncomponents:\n  schemas:\n    Wide: {type: object, properties: {{$properties}}}\n");

    $example = ($this->endpoints)()['endpoints'][0]['bodyExamples'][0];

    expect($example['isCut'])->toBeTrue()
        ->and(strlen($example['value']))->toBeLessThanOrEqual(102400);
});

it('lists at most 50 named body examples and marks them as cut', function (int $count, bool $isCut) {
    $examples = implode(',', array_map(fn (int $number): string => "e{$number}: {value: {$number}}", range(1, $count)));
    ($this->write)('openapi.yml', "paths:\n  /e: {post: {requestBody: {content: {application/json: {examples: {{$examples}}}}}}}\n");

    $listed = ($this->endpoints)()['endpoints'][0]['bodyExamples'];

    expect($listed)->toHaveCount(50)
        ->and(array_unique(array_column($listed, 'isCut')))->toBe([$isCut]);
})->with([[50, false], [51, true]]);

/** YAML of schemas L0 to L{levels}, each of which holds the one before twice. */
function openApiDoublingSchemas(int $levels): string
{
    $lines = array_map(fn (int $level): string => "    L{$level}: {allOf: [{\$ref: '#/components/schemas/L" . ($level - 1) . "'}, {\$ref: '#/components/schemas/L" . ($level - 1) . "'}]}", range(1, $levels));

    return "components:\n  schemas:\n    L0: {type: string}\n" . implode("\n", $lines) . "\n";
}

it('says unknown instead of unchanged for an operation that is too big to compare and goes on with the others', function () {
    ($this->write)('openapi.yml', "paths:\n  /deep: {post: {requestBody: {content: {application/json: {schema: {\$ref: '#/components/schemas/L20'}}}}}}\n  /plain: {get: {}}\n" . openApiDoublingSchemas(20));
    ($this->mergeBase)(($this->commit)());

    expect(array_column(($this->endpoints)()['endpoints'], 'isChanged', 'path'))->toBe(['/deep' => null, '/plain' => false]);
});

it('says unknown for parameters once the budget of the document is spent', function () {
    $parameters = implode(',', array_map(fn (int $number): string => "{name: p{$number}, in: query, schema: {\$ref: '#/components/schemas/L11'}}", range(1, 10)));
    $paths = implode("\n", array_map(fn (int $number): string => "  /o{$number}: {get: {parameters: [{$parameters}]}}", range(1, 6)));
    ($this->write)('openapi.yml', "paths:\n{$paths}\n" . openApiDoublingSchemas(11));
    ($this->mergeBase)(($this->commit)());

    $endpoints = ($this->endpoints)()['endpoints'];

    expect($endpoints[0]['parameters'][0]['isChanged'])->toBeFalse()
        ->and(array_unique(array_column($endpoints[5]['parameters'], 'isChanged')))->toBe([null]);
});

it('reads a document the running app serves when the path starts with a slash', function () {
    ($this->manifest)(['api' => ['openapi' => '/openapi.json', 'base_path' => 'api']]);
    $fake = ($this->sandboxAnswers)(Process::result('{"paths":{"/orders":{"get":{"summary":"List orders"}}}}'));

    $answer = ($this->endpoints)();
    $command = implode(' ', $fake->calls[0]['arguments']['command']);

    expect($answer)->toMatchArray(['state' => 'ready', 'file' => '/openapi.json'])
        ->and($answer['endpoints'][0])->toMatchArray(['method' => 'GET', 'path' => '/api/orders', 'summary' => 'List orders', 'isChanged' => false])
        ->and($command)->toContain('curl', 'yak-openapi 3000 /openapi.json')
        ->and($fake->calls)->toHaveCount(1);
});

it('says why a served document could not be read', function (int $exitCode, string $output, string $state, string $error) {
    ($this->manifest)(['api' => ['openapi' => '/openapi.json']]);
    ($this->sandboxAnswers)(Process::result($output, exitCode: $exitCode));

    expect(($this->endpoints)())->toMatchArray(['state' => $state, 'error' => $error, 'endpoints' => []]);
})->with([
    'app not running' => [7, '', 'none', 'The app is not running, so Yak cannot read /openapi.json.'],
    'not served' => [22, '', 'none', 'The app does not serve /openapi.json.'],
    'too large for curl' => [63, '', 'invalid', 'The OpenAPI file is larger than 5 MB.'],
    'too large' => [0, str_repeat(' ', OpenApiEndpoints::MAXIMUM_BYTES + 1), 'invalid', 'The OpenAPI file is larger than 5 MB.'],
    'too slow for curl' => [28, '', 'invalid', 'Reading the OpenAPI file took too long.'],
    'stopped at the limit' => [TimeLimit::TIMED_OUT, '', 'invalid', 'Reading the OpenAPI file took too long.'],
]);
