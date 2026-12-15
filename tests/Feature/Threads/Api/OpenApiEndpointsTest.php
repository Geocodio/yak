<?php

use App\DataTransferObjects\PreviewManifest;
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
    mkdir($this->tempDir, 0777, true);
    $this->git = LocalGitSandboxManager::withRepository($this->tempDir);
    app()->instance(SandboxManager::class, $this->git);
    config(['yak.sandbox.workspace_path' => $this->git->workspace]);
    $this->thread = Thread::factory()->create(['branch' => $this->git->branch, 'sandbox_state' => ThreadSandboxState::Running]);
    $this->manifest = fn (array $data = []) => app(ThreadPreviewDevServer::class)->cacheManifest($this->thread, PreviewManifest::fromArray(['port' => 3000, ...$data]));
    $this->write = function (string $path, string $content): void {
        File::ensureDirectoryExists(dirname("{$this->git->workspace}/{$path}"));
        file_put_contents("{$this->git->workspace}/{$path}", $content);
    };
    $this->commit = function (): string {
        Process::path($this->git->workspace)->run(['git', 'add', '-A'])->throw();
        Process::path($this->git->workspace)->run(['git', '-c', 'user.name=T', '-c', 'user.email=t@example.com', 'commit', '-m', 'spec'])->throw();

        return trim(Process::path($this->git->workspace)->run(['git', 'rev-parse', 'HEAD'])->output());
    };
    $this->mergeBase = fn (string $sha) => ThreadDiff::factory()->create(['thread_id' => $this->thread->id, 'base_sha' => $sha]);
    $this->endpoints = fn (?string $app = null): array => app(OpenApiEndpoints::class)->for($this->thread->fresh(), $app);
});

afterEach(fn () => File::deleteDirectory($this->tempDir));

const GEOCODE_SPEC = <<<'YAML'
openapi: 3.0.3
servers:
  - url: https://api.example.com/v2
paths:
  /geocode:
    parameters:
      - $ref: '#/components/parameters/ApiKey'
    get:
      summary: Geocode an address
      parameters:
        - name: q
          in: query
          required: true
          description: The address.
          schema: { type: string, minLength: 3, example: 1 Main St }
        - name: fields
          in: query
          explode: false
          schema:
            type: array
            items: { $ref: '#/components/schemas/Field' }
        - name: tags
          in: query
          schema:
            type: array
            items: { type: string, enum: [a, b] }
        - name: format
          in: query
          schema: { type: string, enum: [json, xml], default: json }
        - name: cookie_thing
          in: cookie
          schema: { type: string }
  /widgets/{id}:
    parameters:
      - name: id
        in: path
        required: true
        schema: { type: integer }
    put:
      summary: Replace a widget
      requestBody:
        $ref: '#/components/requestBodies/Widget'
  /uploads:
    post:
      summary: Upload
      requestBody:
        content:
          multipart/form-data:
            schema: { type: object }
  /mixed:
    post:
      requestBody:
        content:
          multipart/form-data:
            schema: { type: object }
          application/json:
            schema: { type: object }
            examples:
              second: { value: { b: 2 } }
              first: { value: '{"a":1}' }
components:
  parameters:
    ApiKey:
      name: X-Trace
      in: header
      schema: { type: string }
  schemas:
    Field: { type: string, enum: [__FIELDS__] }
    Widget:
      type: object
      properties:
        name: { type: string }
        size: { type: integer }
        owner:
          type: object
          properties:
            address:
              type: object
              properties:
                street: { type: string }
                geo:
                  type: object
                  properties:
                    lat: { type: number }
    Node:
      type: object
      properties:
        child: { $ref: '#/components/schemas/Node' }
  requestBodies:
    Widget:
      content:
        application/json:
          schema: { $ref: '#/components/schemas/Widget' }
YAML;

function geocodeSpec(): string
{
    $fields = implode(', ', array_map(fn (int $number): string => "field_{$number}", range(1, 114)));

    return str_replace('__FIELDS__', $fields, GEOCODE_SPEC);
}

function endpointNamed(array $answer, string $method, string $path): array
{
    return collect($answer['endpoints'])->first(fn (array $endpoint): bool => $endpoint['method'] === $method && $endpoint['path'] === $path) ?? [];
}

it('reads a YAML file with references, path-level parameters, enums, lists and the path of the first server', function () {
    ($this->write)('openapi.yml', geocodeSpec());

    $answer = ($this->endpoints)();
    $geocode = endpointNamed($answer, 'GET', '/v2/geocode');
    $parameters = collect($geocode['parameters'])->keyBy('name');

    expect($answer['state'])->toBe('ready')
        ->and($answer['file'])->toBe('openapi.yml')
        ->and($answer['error'])->toBeNull()
        ->and($geocode['summary'])->toBe('Geocode an address')
        ->and($parameters->keys()->all())->toBe(['X-Trace', 'q', 'fields', 'tags', 'format'])
        ->and($parameters['X-Trace']['in'])->toBe('header')
        ->and($parameters['q'])->toMatchArray(['isRequired' => true, 'description' => 'The address.', 'isList' => false, 'isRepeated' => false, 'options' => []])
        ->and($parameters['q']['hint'])->toBe('string, shortest 3, example 1 Main St')
        ->and($parameters['format'])->toMatchArray(['options' => ['json', 'xml'], 'isRequired' => false])
        ->and($parameters['format']['hint'])->toBe('string, default json')
        ->and($parameters['tags'])->toMatchArray(['isList' => false, 'isRepeated' => true, 'options' => ['a', 'b']])
        ->and($parameters['fields']['isList'])->toBeTrue()
        ->and($parameters['fields']['isRepeated'])->toBeFalse()
        ->and($parameters['fields']['options'])->toHaveCount(114)
        ->and($parameters['fields']['options'][113])->toBe('field_114')
        ->and($parameters['fields']['hint'])->toBe('list of string');
});

it('adds path parameters as required rows and resolves a referenced body', function () {
    ($this->write)('openapi.yml', geocodeSpec());

    $widget = endpointNamed(($this->endpoints)(), 'PUT', '/v2/widgets/{id}');

    expect($widget['parameters'])->toHaveCount(1)
        ->and($widget['parameters'][0])->toMatchArray(['name' => 'id', 'in' => 'path', 'isRequired' => true])
        ->and($widget['bodyTypes'])->toBe(['application/json'])
        ->and($widget['isUploadOnly'])->toBeFalse()
        ->and($widget['bodyExamples'])->toHaveCount(1)
        ->and($widget['bodyExamples'][0]['name'])->toBe('From the schema');
});

it('builds a skeleton three levels deep and stops at what is deeper', function () {
    ($this->write)('openapi.yml', geocodeSpec());

    $example = endpointNamed(($this->endpoints)(), 'PUT', '/v2/widgets/{id}')['bodyExamples'][0]['value'];

    expect(json_decode($example, true))->toBe([
        'name' => '',
        'size' => 0,
        'owner' => ['address' => ['street' => '', 'geo' => []]],
    ]);
});

it('ends a schema that refers to itself', function () {
    ($this->write)('openapi.yml', <<<'YAML'
openapi: 3.0.3
paths:
  /nodes:
    post:
      requestBody:
        content:
          application/json:
            schema: { $ref: '#/components/schemas/Node' }
components:
  schemas:
    Node:
      type: object
      properties:
        child: { $ref: '#/components/schemas/Node' }
    Loop: { $ref: '#/components/schemas/Loop' }
YAML);

    $example = endpointNamed(($this->endpoints)(), 'POST', '/nodes')['bodyExamples'][0]['value'];

    expect(json_decode($example, true))->toBe(['child' => ['child' => ['child' => []]]]);
});

it('lists every named body example in file order and never multipart', function () {
    ($this->write)('openapi.yml', geocodeSpec());

    $answer = ($this->endpoints)();
    $mixed = endpointNamed($answer, 'POST', '/v2/mixed');
    $upload = endpointNamed($answer, 'POST', '/v2/uploads');

    expect($mixed['bodyTypes'])->toBe(['application/json'])
        ->and($mixed['isUploadOnly'])->toBeFalse()
        ->and(array_column($mixed['bodyExamples'], 'name'))->toBe(['second', 'first'])
        ->and($mixed['bodyExamples'][0]['value'])->toContain('"b": 2')
        ->and($mixed['bodyExamples'][1]['value'])->toBe('{"a":1}')
        ->and($upload['bodyTypes'])->toBe([])
        ->and($upload['isUploadOnly'])->toBeTrue()
        ->and($upload['bodyExamples'])->toBe([]);
});

it('reads a JSON file and uses the base path of the preview settings before the server', function () {
    ($this->manifest)(['api' => ['base_path' => '/v3/']]);
    ($this->write)('docs/openapi.json', (string) json_encode([
        'openapi' => '3.0.0',
        'servers' => [['url' => 'https://api.example.com/v2']],
        'paths' => ['/ping' => ['get' => ['summary' => 'Ping', 'parameters' => [['$ref' => '#/components/parameters/Limit']]]]],
        'components' => ['parameters' => ['Limit' => ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 10]]]],
    ]));

    $answer = ($this->endpoints)();

    expect($answer['file'])->toBe('docs/openapi.json')
        ->and($answer['endpoints'][0]['path'])->toBe('/v3/ping')
        ->and($answer['endpoints'][0]['parameters'][0]['name'])->toBe('limit');
});

it('has no base path without a server and uses the file the settings name', function () {
    ($this->manifest)(['api' => ['openapi' => './specs/api.yaml']]);
    ($this->write)('openapi.yml', "openapi: 3.0.0\npaths:\n  /wrong: {get: {}}\n");
    ($this->write)('specs/api.yaml', "openapi: 3.0.0\npaths:\n  /right: {get: {}}\n");

    $answer = ($this->endpoints)();

    expect($answer['file'])->toBe('specs/api.yaml')
        ->and($answer['endpoints'][0]['path'])->toBe('/right');
});

it('looks in the root, then docs, then resources, and yml before yaml before json', function () {
    ($this->write)('resources/openapi.yml', "paths:\n  /resources: {get: {}}\n");
    expect(($this->endpoints)()['file'])->toBe('resources/openapi.yml');

    ($this->write)('docs/openapi.json', '{"paths":{"/docs-json":{"get":{}}}}');
    expect(($this->endpoints)()['file'])->toBe('docs/openapi.json');

    ($this->write)('docs/openapi.yaml', "paths:\n  /docs-yaml: {get: {}}\n");
    expect(($this->endpoints)()['file'])->toBe('docs/openapi.yaml');

    ($this->write)('openapi.json', '{"paths":{"/root-json":{"get":{}}}}');
    expect(($this->endpoints)()['file'])->toBe('openapi.json');
});

it('answers none without a file and says so when the settings name a missing one', function () {
    expect(($this->endpoints)())->toBe(['state' => 'none', 'file' => null, 'error' => null, 'endpoints' => []]);

    ($this->manifest)(['api' => ['openapi' => 'api/spec.yml']]);

    expect(($this->endpoints)())->toMatchArray(['state' => 'none', 'error' => 'The preview settings name api/spec.yml, but this branch has no such file.']);
});

it('refuses a path of the settings that leaves the repository', function (string $path) {
    ($this->manifest)(['api' => ['openapi' => $path]]);

    $answer = ($this->endpoints)();

    expect($answer['state'])->toBe('invalid')
        ->and($answer['error'])->toBe('The OpenAPI path in the preview settings must point to a file inside the repository.')
        ->and($this->git->calls)->toBe([]);
})->with(['/etc/passwd', '../secret.yml', 'docs/../../secret.yml']);

it('answers invalid with the line of broken YAML', function () {
    ($this->write)('openapi.yml', "openapi: 3.0.0\npaths:\n  /a:\n    get: [unclosed\n");

    $answer = ($this->endpoints)();

    expect($answer['state'])->toBe('invalid')
        ->and($answer['file'])->toBe('openapi.yml')
        ->and($answer['error'])->toMatch('/\AThe OpenAPI file is not valid YAML on line \d+\.\z/')
        ->and($answer['endpoints'])->toBe([]);
});

it('answers invalid for broken JSON and a file without paths', function () {
    ($this->write)('openapi.json', '{"paths": ');
    expect(($this->endpoints)())->toMatchArray(['state' => 'invalid', 'error' => 'The OpenAPI file is not valid JSON.']);

    unlink("{$this->git->workspace}/openapi.json");
    ($this->write)('openapi.yml', "openapi: 3.0.0\ninfo: {title: x}\n");
    expect(($this->endpoints)())->toMatchArray(['state' => 'invalid', 'error' => 'The OpenAPI file has no paths.']);
});

it('answers invalid for a file over 5 MB without reading it into the answer', function () {
    ($this->write)('openapi.yml', "paths: {}\n" . str_repeat("# padding padding padding padding\n", 160000));

    expect(filesize("{$this->git->workspace}/openapi.yml"))->toBeGreaterThan(5 * 1024 * 1024)
        ->and(($this->endpoints)())->toMatchArray(['state' => 'invalid', 'file' => 'openapi.yml', 'error' => 'The OpenAPI file is larger than 5 MB.', 'endpoints' => []]);
});

it('marks an operation as changed only when it differs from the file at the merge base, references resolved', function () {
    ($this->write)('openapi.yml', geocodeSpec());
    ($this->mergeBase)(($this->commit)());

    $unchanged = ($this->endpoints)();
    expect(collect($unchanged['endpoints'])->pluck('isChanged')->unique()->all())->toBe([false]);

    // A schema that one operation reaches through a reference, a new parameter, and a new endpoint.
    $changed = str_replace('size: { type: integer }', 'size: { type: string }', geocodeSpec());
    $changed = str_replace("        - name: format\n", "        - name: extra\n          in: query\n          schema: { type: string }\n        - name: format\n", $changed);
    $changed .= '';
    $changed = str_replace("  /uploads:\n", "  /fresh:\n    get:\n      summary: New\n  /uploads:\n", $changed);
    ($this->write)('openapi.yml', $changed);

    $answer = ($this->endpoints)();
    $flags = collect($answer['endpoints'])->mapWithKeys(fn (array $endpoint): array => ["{$endpoint['method']} {$endpoint['path']}" => $endpoint['isChanged']])->all();

    expect($flags)->toBe([
        'GET /v2/geocode' => true,
        'PUT /v2/widgets/{id}' => true,
        'GET /v2/fresh' => true,
        'POST /v2/uploads' => false,
        'POST /v2/mixed' => false,
    ]);
});

it('does not mark an operation whose text moved but whose content is the same', function () {
    ($this->write)('openapi.yml', "paths:\n  /a:\n    get:\n      summary: A\n  /b:\n    get:\n      summary: B\n");
    ($this->mergeBase)(($this->commit)());
    ($this->write)('openapi.yml', "# A comment\npaths:\n  /b:\n    get:\n      summary: B\n  /a:\n    get:\n      summary: A\n");

    expect(collect(($this->endpoints)()['endpoints'])->pluck('isChanged')->all())->toBe([false, false]);
});

it('marks nothing as changed for a new file, without a diff and when the base file does not parse', function () {
    ($this->write)('README.md', 'x');
    $sha = ($this->commit)();
    ($this->mergeBase)($sha);
    ($this->write)('openapi.yml', "paths:\n  /a:\n    get: {}\n");

    expect(($this->endpoints)()['endpoints'][0]['isChanged'])->toBeFalse();

    ThreadDiff::query()->delete();
    ($this->write)('openapi.yml', "paths:\n  /a:\n    get: {}\n");
    $sha = ($this->commit)();
    ($this->write)('openapi.yml', "paths:\n  /a:\n    get: {summary: changed}\n");
    expect(($this->endpoints)()['endpoints'][0]['isChanged'])->toBeFalse();

    ($this->mergeBase)($sha);
    expect(($this->endpoints)()['endpoints'][0]['isChanged'])->toBeTrue();

    ($this->write)('openapi.yml', "paths:\n  /a:\n    get: [broken\n");
    $broken = ($this->commit)();
    ThreadDiff::query()->update(['base_sha' => $broken]);
    ($this->write)('openapi.yml', "paths:\n  /a:\n    get: {}\n");

    expect(($this->endpoints)()['endpoints'][0]['isChanged'])->toBeFalse();
});

it('never wakes a sandbox that is not running', function (ThreadSandboxState $state) {
    $this->thread->forceFill(['sandbox_state' => $state])->save();
    $this->git->calls = [];
    ($this->write)('openapi.yml', geocodeSpec());

    expect(($this->endpoints)())->toBe(['state' => 'asleep', 'file' => null, 'error' => null, 'endpoints' => []])
        ->and($this->git->calls)->toBe([]);
})->with([ThreadSandboxState::Stopped, ThreadSandboxState::Paused, ThreadSandboxState::Destroyed]);

it('runs every read in the sandbox under a time limit', function () {
    ($this->manifest)();
    ($this->write)('openapi.yml', geocodeSpec());
    ($this->mergeBase)(($this->commit)());
    $this->git->calls = [];

    ($this->endpoints)();
    $execs = array_values(array_filter($this->git->calls, fn (array $call): bool => $call['operation'] === 'exec'));

    expect($execs)->not->toBeEmpty();

    foreach ($execs as $call) {
        expect($call['arguments']['command'][2])->toBe(TimeLimit::SCRIPT)
            ->and($call['arguments']['timeout'])->toBe(TimeLimit::hostSeconds(20));
    }
});

it('answers invalid with a sentence when the read hits its limit', function () {
    ($this->manifest)();
    $fake = new FakeSandboxManager;
    $fake->queueExecResult(Process::result(exitCode: TimeLimit::TIMED_OUT));
    app()->instance(SandboxManager::class, $fake);

    expect(($this->endpoints)())->toMatchArray(['state' => 'invalid', 'error' => 'Reading the OpenAPI file took too long.']);
});

it('answers the same for the same files again', function () {
    ($this->write)('openapi.yml', geocodeSpec());

    expect(($this->endpoints)())->toBe(($this->endpoints)());
});
