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

const WIDGETS_SPEC = <<<'YAML'
openapi: 3.0.3
servers:
  - url: https://api.example.com/v2
paths:
  /widgets:
    parameters:
      - $ref: '#/components/parameters/ApiKey'
    get:
      summary: List widgets
      parameters:
        - name: q
          in: query
          required: true
          description: The search text.
          schema: { type: string, minLength: 3, example: red }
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
            contact:
              type: object
              properties:
                label: { type: string }
                place:
                  type: object
                  properties:
                    width: { type: number }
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

function widgetsSpec(): string
{
    $fields = implode(', ', array_map(fn (int $number): string => "field_{$number}", range(1, 114)));

    return str_replace('__FIELDS__', $fields, WIDGETS_SPEC);
}

function endpointNamed(array $answer, string $method, string $path): array
{
    return collect($answer['endpoints'])->first(fn (array $endpoint): bool => $endpoint['method'] === $method && $endpoint['path'] === $path) ?? [];
}

it('reads a YAML file with references, path-level parameters, enums, lists and the path of the first server', function () {
    ($this->write)('openapi.yml', widgetsSpec());

    $answer = ($this->endpoints)();
    $widgets = endpointNamed($answer, 'GET', '/v2/widgets');
    $parameters = collect($widgets['parameters'])->keyBy('name');

    expect($answer['state'])->toBe('ready')
        ->and($answer['file'])->toBe('openapi.yml')
        ->and($answer['error'])->toBeNull()
        ->and($widgets['summary'])->toBe('List widgets')
        ->and($parameters->keys()->all())->toBe(['X-Trace', 'q', 'fields', 'tags', 'format'])
        ->and($parameters['X-Trace']['in'])->toBe('header')
        ->and($parameters['q'])->toMatchArray(['isRequired' => true, 'description' => 'The search text.', 'isList' => false, 'isRepeated' => false, 'options' => []])
        ->and($parameters['q']['hint'])->toBe('string, shortest 3, example red')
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
    ($this->write)('openapi.yml', widgetsSpec());

    $widget = endpointNamed(($this->endpoints)(), 'PUT', '/v2/widgets/{id}');

    expect($widget['parameters'])->toHaveCount(1)
        ->and($widget['parameters'][0])->toMatchArray(['name' => 'id', 'in' => 'path', 'isRequired' => true])
        ->and($widget['bodyTypes'])->toBe(['application/json'])
        ->and($widget['isUploadOnly'])->toBeFalse()
        ->and($widget['bodyExamples'])->toHaveCount(1)
        ->and($widget['bodyExamples'][0]['name'])->toBe('From the schema');
});

it('builds a skeleton three levels deep and stops at what is deeper', function () {
    ($this->write)('openapi.yml', widgetsSpec());

    $example = endpointNamed(($this->endpoints)(), 'PUT', '/v2/widgets/{id}')['bodyExamples'][0]['value'];

    expect(json_decode($example, true))->toBe([
        'name' => '',
        'size' => 0,
        'owner' => ['contact' => ['label' => '', 'place' => []]],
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
    ($this->write)('openapi.yml', widgetsSpec());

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
    expect(($this->endpoints)())->toBe(['state' => 'none', 'file' => null, 'error' => null, 'isCut' => false, 'endpoints' => []]);

    ($this->manifest)(['api' => ['openapi' => 'api/spec.yml']]);

    expect(($this->endpoints)())->toMatchArray(['state' => 'none', 'error' => 'The preview settings name api/spec.yml, but this branch has no such file.']);
});

it('refuses a path of the settings that leaves the repository', function (string $path) {
    ($this->manifest)(['api' => ['openapi' => $path]]);

    $answer = ($this->endpoints)();

    expect($answer['state'])->toBe('invalid')
        ->and($answer['error'])->toBe('The OpenAPI path in the preview settings must point to a file inside the repository.')
        ->and($this->git->calls)->toBe([]);
})->with(['../secret.yml', 'docs/../../secret.yml']);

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
    ($this->write)('openapi.yml', widgetsSpec());
    ($this->mergeBase)(($this->commit)());

    $unchanged = ($this->endpoints)();
    expect(collect($unchanged['endpoints'])->pluck('isChanged')->unique()->all())->toBe([false]);

    // A schema that one operation reaches through a reference, a new parameter, and a new endpoint.
    $changed = str_replace('size: { type: integer }', 'size: { type: string }', widgetsSpec());
    $changed = str_replace("        - name: format\n", "        - name: extra\n          in: query\n          schema: { type: string }\n        - name: format\n", $changed);
    $changed .= '';
    $changed = str_replace("  /uploads:\n", "  /fresh:\n    get:\n      summary: New\n  /uploads:\n", $changed);
    ($this->write)('openapi.yml', $changed);

    $answer = ($this->endpoints)();
    $flags = collect($answer['endpoints'])->mapWithKeys(fn (array $endpoint): array => ["{$endpoint['method']} {$endpoint['path']}" => $endpoint['isChanged']])->all();

    expect($flags)->toBe([
        'GET /v2/widgets' => true,
        'PUT /v2/widgets/{id}' => true,
        'GET /v2/fresh' => true,
        'POST /v2/uploads' => false,
        'POST /v2/mixed' => false,
    ]);

    $widgets = collect($answer['endpoints'])->firstWhere('path', '/v2/widgets');
    expect(collect($widgets['parameters'])->pluck('isChanged', 'name')->all())->toMatchArray(['extra' => true, 'q' => false, 'format' => false]);
});

it('marks no parameter as changed without a file at the merge base', function () {
    ($this->write)('openapi.yml', widgetsSpec());

    expect(collect(($this->endpoints)()['endpoints'])->flatMap(fn (array $endpoint): array => collect($endpoint['parameters'])->pluck('isChanged')->all())->unique()->all())->toBe([false]);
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
    ($this->write)('openapi.yml', widgetsSpec());

    expect(($this->endpoints)())->toBe(['state' => 'asleep', 'file' => null, 'error' => null, 'isCut' => false, 'endpoints' => []])
        ->and($this->git->calls)->toBe([]);
})->with([ThreadSandboxState::Stopped, ThreadSandboxState::Paused, ThreadSandboxState::Destroyed]);

it('runs every read in the sandbox under a time limit', function () {
    ($this->manifest)();
    ($this->write)('openapi.yml', widgetsSpec());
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
    ($this->write)('openapi.yml', widgetsSpec());

    expect(($this->endpoints)())->toBe(($this->endpoints)());
});

it('refuses a file that is a link, inside the repository or out of it', function (string $kind) {
    $outside = "{$this->tempDir}/outside";
    mkdir($outside, 0777, true);
    file_put_contents("{$outside}/openapi.yml", "paths:\n  /leak: {get: {}}\n");
    file_put_contents("{$this->git->workspace}/real.yml", "paths:\n  /real: {get: {}}\n");

    match ($kind) {
        'a link out' => symlink("{$outside}/openapi.yml", "{$this->git->workspace}/openapi.yml"),
        'a link in' => symlink("{$this->git->workspace}/real.yml", "{$this->git->workspace}/openapi.yml"),
        'a folder out' => symlink($outside, "{$this->git->workspace}/docs"),
        'a dangling link' => symlink("{$outside}/missing.yml", "{$this->git->workspace}/openapi.yml"),
    };

    expect(($this->endpoints)())->toMatchArray(['state' => 'invalid', 'error' => 'The OpenAPI file must be inside the repository, not a link to somewhere else.', 'endpoints' => []]);
})->with(['a link out', 'a link in', 'a folder out', 'a dangling link']);

it('refuses a configured file behind a linked folder and still reads a folder inside the repository', function () {
    $outside = "{$this->tempDir}/outside";
    mkdir($outside, 0777, true);
    file_put_contents("{$outside}/api.yml", "paths:\n  /leak: {get: {}}\n");
    symlink($outside, "{$this->git->workspace}/specs");
    ($this->manifest)(['api' => ['openapi' => 'specs/api.yml']]);

    expect(($this->endpoints)()['state'])->toBe('invalid');

    ($this->manifest)(['api' => ['openapi' => 'real/api.yml']]);
    ($this->write)('real/api.yml', "paths:\n  /fine: {get: {}}\n");

    expect(($this->endpoints)()['endpoints'][0]['path'])->toBe('/fine');
});

it('rejects an alias bomb as invalid YAML without a hang', function () {
    $lines = ['x-bomb:', '  a0: &a0 [lol, lol, lol, lol, lol, lol, lol, lol, lol, lol]'];

    for ($level = 1; $level <= 9; $level++) {
        $previous = $level - 1;
        $lines[] = "  a{$level}: &a{$level} [" . implode(', ', array_fill(0, 10, "*a{$previous}")) . ']';
    }

    ($this->write)('openapi.yml', implode("\n", $lines) . "\npaths:\n  /bomb:\n    post:\n      requestBody:\n        content:\n          application/json:\n            example: *a9\n            schema: {type: object, default: *a9}\n");

    $started = microtime(true);
    $answer = ($this->endpoints)();

    // The YAML parser refuses a document whose aliases expand to more nodes than its input length allows.
    expect(microtime(true) - $started)->toBeLessThan(10)
        ->and($answer['state'])->toBe('invalid')
        ->and($answer['error'])->toStartWith('The OpenAPI file is not valid YAML')
        ->and($answer['endpoints'])->toBe([]);
});

it('lists at most 5000 options of a parameter and says it was cut', function () {
    $values = implode(', ', range(1, 500000));
    ($this->write)('openapi.yml', "paths:\n  /big:\n    get:\n      parameters:\n        - name: n\n          in: query\n          schema: {type: integer, enum: [{$values}]}\n        - name: small\n          in: query\n          schema: {type: integer, enum: [1, 2]}\n");

    $parameters = collect(($this->endpoints)()['endpoints'][0]['parameters'])->keyBy('name');

    expect($parameters['n']['options'])->toHaveCount(5000)
        ->and($parameters['n']['isOptionsCut'])->toBeTrue()
        ->and($parameters['small']['isOptionsCut'])->toBeFalse()
        ->and($parameters['small']['options'])->toBe(['1', '2']);
});

it('cuts a skeleton that is wide through shared references', function () {
    $properties = implode("\n", array_map(fn (int $number): string => "        p{$number}: {\$ref: '#/components/schemas/Wide'}", range(1, 300)));
    ($this->write)('openapi.yml', "paths:\n  /wide:\n    post:\n      requestBody:\n        content:\n          application/json:\n            schema: {\$ref: '#/components/schemas/Wide'}\ncomponents:\n  schemas:\n    Wide:\n      type: object\n      properties:\n{$properties}\n");

    $started = microtime(true);
    $example = ($this->endpoints)()['endpoints'][0]['bodyExamples'][0];

    expect(microtime(true) - $started)->toBeLessThan(10)
        ->and($example['isCut'])->toBeTrue()
        ->and(strlen($example['value']))->toBeLessThanOrEqual(102400);
});

it('cuts a value over 100 KB and marks it', function () {
    ($this->write)('openapi.yml', "paths:\n  /text:\n    post:\n      requestBody:\n        content:\n          text/plain:\n            example: '" . str_repeat('a', 300000) . "'\n");

    $example = ($this->endpoints)()['endpoints'][0]['bodyExamples'][0];

    expect(strlen($example['value']))->toBe(102400)->and($example['isCut'])->toBeTrue();
});

it('lists at most 2000 endpoints and says it was cut', function () {
    $paths = implode("\n", array_map(fn (int $number): string => "  /p{$number}: {get: {}}", range(1, 2500)));
    ($this->write)('openapi.yml', "paths:\n{$paths}\n");

    $answer = ($this->endpoints)();

    expect($answer['state'])->toBe('ready')->and($answer['endpoints'])->toHaveCount(2000)->and($answer['isCut'])->toBeTrue();
});

it('cuts the whole answer at 2 MB', function () {
    $refs = implode("\n", array_map(fn (int $number): string => "        - {\$ref: '#/components/parameters/P{$number}'}", range(1, 200)));
    $description = str_repeat('d', 1000);
    $components = implode("\n", array_map(fn (int $number): string => "    P{$number}: {name: p{$number}, in: query, description: {$description}, schema: {type: string}}", range(1, 200)));
    $paths = implode("\n", array_map(fn (int $number): string => "  /o{$number}:\n    get:\n      parameters:\n{$refs}", range(1, 40)));
    ($this->write)('openapi.yml', "paths:\n{$paths}\ncomponents:\n  parameters:\n{$components}\n");

    $answer = ($this->endpoints)();

    expect($answer['isCut'])->toBeTrue()
        ->and(count($answer['endpoints']))->toBeLessThan(40)->toBeGreaterThan(5)
        ->and(strlen((string) json_encode($answer)))->toBeLessThan(2.2 * 1024 * 1024);
});

it('says unknown instead of unchanged when an operation does not fit the budget', function () {
    $lines = ['components:', '  schemas:', '    L0: {type: string}'];

    for ($level = 1; $level <= 24; $level++) {
        $previous = $level - 1;
        $lines[] = "    L{$level}: {allOf: [{\$ref: '#/components/schemas/L{$previous}'}, {\$ref: '#/components/schemas/L{$previous}'}]}";
    }

    $spec = "paths:\n  /deep: {post: {requestBody: {content: {application/json: {schema: {\$ref: '#/components/schemas/L24'}}}}}}\n  /plain: {get: {}}\n" . implode("\n", $lines) . "\n";
    ($this->write)('openapi.yml', $spec);
    ($this->mergeBase)(($this->commit)());

    $flags = collect(($this->endpoints)()['endpoints'])->pluck('isChanged', 'path')->all();

    expect($flags)->toBe(['/deep' => null, '/plain' => false]);
});

it('charges the parameter hashes to the budget of the document and compares at most 200 parameters', function () {
    $lines = ['components:', '  schemas:', '    L0: {type: string}'];

    for ($level = 1; $level <= 8; $level++) {
        $previous = $level - 1;
        $lines[] = "    L{$level}: {allOf: [{\$ref: '#/components/schemas/L{$previous}'}, {\$ref: '#/components/schemas/L{$previous}'}]}";
    }

    $parameters = implode("\n", array_map(fn (int $number): string => "        - {name: p{$number}, in: query, schema: {\$ref: '#/components/schemas/L8'}}", range(1, 250)));
    $paths = implode("\n", array_map(fn (int $number): string => "  /o{$number}:\n    get:\n      parameters:\n{$parameters}", range(1, 8)));
    ($this->write)('openapi.yml', "paths:\n{$paths}\n" . implode("\n", $lines) . "\n");
    ($this->mergeBase)(($this->commit)());

    $endpoints = ($this->endpoints)()['endpoints'];
    $flags = fn (int $index): array => collect($endpoints[$index]['parameters'])->pluck('isChanged')->all();

    expect($endpoints[0]['parameters'])->toHaveCount(200)
        ->and($flags(0)[0])->toBeFalse()
        ->and(collect($flags(7))->unique()->all())->toBe([null]);
});

it('reads a 5 MB file of maps within a memory bound', function () {
    $lines = ["paths:\n  /m: {get: {}}\ncomponents:\n  schemas:"];
    $line = 0;

    while (strlen(implode("\n", array_slice($lines, -1))) >= 0 && $line < 34000) {
        $lines[] = "    S{$line}: {type: object, properties: {a: {type: string, description: 'abcdefghijklmnopqrstuvwxyz'}, b: {type: integer}, c: {type: boolean}}}";
        $line++;
    }

    ($this->write)('openapi.yml', implode("\n", $lines) . "\n");
    $size = filesize("{$this->git->workspace}/openapi.yml");
    ($this->mergeBase)(($this->commit)());
    ($this->write)('openapi.yml', file_get_contents("{$this->git->workspace}/openapi.yml") . "# touched\n");
    gc_collect_cycles();
    memory_reset_peak_usage();
    $baseline = memory_get_usage(true);

    $answer = ($this->endpoints)();
    $peak = memory_get_peak_usage(true) - $baseline;

    expect($size)->toBeGreaterThan(4 * 1024 * 1024)->and($answer['state'])->toBe('ready')->and($peak)->toBeLessThan(300 * 1024 * 1024);
});

it('gives the same answer for the same files in two threads and another for another merge base', function () {
    ($this->write)('openapi.yml', widgetsSpec());
    $first = ($this->commit)();
    ($this->mergeBase)($first);
    $answer = ($this->endpoints)();
    $other = Thread::factory()->create(['branch' => $this->git->branch, 'sandbox_state' => ThreadSandboxState::Running]);
    ThreadDiff::factory()->create(['thread_id' => $other->id, 'base_sha' => $first]);

    expect(app(OpenApiEndpoints::class)->for($other))->toBe($answer);

    ($this->write)('openapi.yml', str_replace('summary: List widgets', 'summary: List', widgetsSpec()));
    $second = ($this->commit)();
    ThreadDiff::query()->where('thread_id', $this->thread->id)->update(['base_sha' => $second]);

    expect(collect(($this->endpoints)()['endpoints'])->pluck('isChanged')->unique()->all())->toBe([false])
        ->and(collect(app(OpenApiEndpoints::class)->for($other)['endpoints'])->pluck('isChanged', 'path')['/v2/widgets'])->toBeTrue();
});

it('reads servers and variables that are not what they should be', function (mixed $servers) {
    ($this->write)('openapi.yml', (string) json_encode(['servers' => $servers, 'paths' => ['/a' => ['get' => new stdClass]]]));
    ($this->write)('openapi.json', (string) json_encode(['servers' => $servers, 'paths' => ['/a' => ['get' => new stdClass]]]));
    unlink("{$this->git->workspace}/openapi.yml");

    expect(($this->endpoints)())->toMatchArray(['state' => 'ready']);
})->with([
    'a string' => ['https://example.com/v1'],
    'a list of strings' => [['https://example.com/v1']],
    'a url that is a number' => [[['url' => 5]]],
    'variables that are not a map' => [[['url' => '/{x}/v1', 'variables' => 'x']]],
    'a variable that is a string' => [[['url' => '/{x}/v1', 'variables' => ['x' => 'y']]]],
]);

it('says what is wrong when JSON is nested too deep', function () {
    ($this->write)('openapi.json', str_repeat('[', 600) . str_repeat(']', 600));

    expect(($this->endpoints)())->toMatchArray(['state' => 'invalid', 'error' => 'The OpenAPI file is nested deeper than 512 levels.']);
});

it('reads the preview settings under a time limit when they are not cached', function () {
    ($this->write)('openapi.yml', "paths:\n  /a: {get: {}}\n");
    $this->git->calls = [];

    ($this->endpoints)();
    $execs = array_values(array_filter($this->git->calls, fn (array $call): bool => $call['operation'] === 'exec'));

    expect($execs)->toHaveCount(2)
        ->and($execs[0]['arguments']['command'][5])->toBe('cat');

    foreach ($execs as $call) {
        expect($call['arguments']['command'][2])->toBe(TimeLimit::SCRIPT)
            ->and($call['arguments']['timeout'])->toBe(TimeLimit::hostSeconds(20));
    }
});

it('cuts an operation with very many parameters that share a big enum', function () {
    $values = implode(', ', range(100000, 104999));
    $parameters = implode("\n", array_map(fn (int $number): string => "        - {name: p{$number}, in: query, schema: {\$ref: '#/components/schemas/E'}}", range(1, 60000)));
    ($this->write)('openapi.yml', "paths:\n  /many:\n    get:\n      parameters:\n{$parameters}\ncomponents:\n  schemas:\n    E: {type: integer, enum: [{$values}]}\n");
    gc_collect_cycles();
    memory_reset_peak_usage();
    $baseline = memory_get_usage(true);

    $answer = ($this->endpoints)();
    $growth = memory_get_peak_usage(true) - $baseline;
    $endpoint = $answer['endpoints'][0];
    $options = array_sum(array_map(fn (array $parameter): int => count($parameter['options']), $endpoint['parameters']));

    expect($endpoint['parameters'])->toHaveCount(200)
        ->and($endpoint['isCut'])->toBeTrue()
        ->and($options)->toBeLessThanOrEqual(20000)
        ->and(collect($endpoint['parameters'])->last()['isOptionsCut'])->toBeTrue()
        ->and($growth)->toBeLessThan(300 * 1024 * 1024);
});

it('keeps the options of the whole answer under 100,000', function () {
    $values = implode(', ', range(100000, 104999));
    $parameters = implode("\n", array_map(fn (int $number): string => "        - {name: p{$number}, in: query, schema: {\$ref: '#/components/schemas/E'}}", range(1, 100)));
    $paths = implode("\n", array_map(fn (int $number): string => "  /o{$number}:\n    get:\n      parameters:\n{$parameters}", range(1, 12)));
    ($this->write)('openapi.yml', "paths:\n{$paths}\ncomponents:\n  schemas:\n    E: {type: integer, enum: [{$values}]}\n");

    $answer = ($this->endpoints)();
    $options = collect($answer['endpoints'])->flatMap(fn (array $endpoint): array => $endpoint['parameters'])->sum(fn (array $parameter): int => count($parameter['options']));

    expect($options)->toBeLessThanOrEqual(100000)->and($options)->toBeGreaterThan(90000)->and(count($answer['endpoints']))->toBeGreaterThan(4);
});

it('marks the body examples as cut when the file has more than 50 named examples', function () {
    $examples = implode("\n", array_map(fn (int $number): string => "              e{$number}: {value: {n: {$number}}}", range(1, 60)));
    ($this->write)('openapi.yml', "paths:\n  /e:\n    post:\n      requestBody:\n        content:\n          application/json:\n            examples:\n{$examples}\n");

    $listed = ($this->endpoints)()['endpoints'][0]['bodyExamples'];

    expect($listed)->toHaveCount(50)->and(collect($listed)->pluck('isCut')->unique()->all())->toBe([true]);
});

it('reads a spec the running app serves when the path starts with a slash', function () {
    ($this->manifest)(['api' => ['openapi' => '/openapi.json']]);
    $fake = new FakeSandboxManager;
    $fake->queueExecResult(Process::result(output: (string) json_encode(['openapi' => '3.0.3', 'paths' => ['/orders' => ['get' => ['summary' => 'List orders']]]])));
    app()->instance(SandboxManager::class, $fake);

    $answer = ($this->endpoints)();
    $command = implode(' ', $fake->calls[0]['arguments']['command']);

    expect($answer)->toMatchArray(['state' => 'ready', 'file' => '/openapi.json'])
        ->and($answer['endpoints'][0])->toMatchArray(['method' => 'GET', 'path' => '/orders', 'summary' => 'List orders', 'isChanged' => null])
        ->and($command)->toContain('curl')->toContain('3000')->toContain('/openapi.json');
});

it('says why a served spec could not be read', function (int $exitCode, string $state, string $error) {
    ($this->manifest)(['api' => ['openapi' => '/openapi.json']]);
    $fake = new FakeSandboxManager;
    $fake->queueExecResult(Process::result(exitCode: $exitCode));
    app()->instance(SandboxManager::class, $fake);

    expect(($this->endpoints)())->toMatchArray(['state' => $state, 'error' => $error]);
})->with([
    'app not running' => [7, 'none', 'The app is not running, so Yak cannot read /openapi.json.'],
    'not served' => [22, 'none', 'The app does not serve /openapi.json.'],
    'too large' => [63, 'invalid', 'The OpenAPI file is larger than 5 MB.'],
    'too slow' => [28, 'invalid', 'Reading the OpenAPI file took too long.'],
]);
