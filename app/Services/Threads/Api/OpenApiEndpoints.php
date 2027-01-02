<?php

namespace App\Services\Threads\Api;

use App\DataTransferObjects\PreviewManifest;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\Preview\ThreadPreviewManifestReader;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use JsonException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * The endpoints of the OpenAPI file of a thread's app, for the suggestions of the API client. The file is read from
 * the thread's sandbox, which is never woken: a sandbox that is not running answers `asleep`. Every read there ends
 * at a time limit inside the sandbox (TimeLimit). A file over 5 MB, one that does not parse and one without paths
 * answer `invalid` with a sentence; sending requests never depends on this.
 *
 * A hostile file is bounded: a document budget for comparing with the merge base (an operation that does not fit has
 * `isChanged` null, unknown), 20,000 nodes and 100 KB for each example, 5,000 options for a parameter, 2,000 endpoints
 * and 2 MB for the whole answer; what is left out sets `isCut`. The file must be a plain file whose real path is
 * under the checkout.
 *
 * Only local `$ref` pointers are followed, each at most 20 hops, and a reference that points back at itself ends. The
 * parsed result is cached by the git blob hashes of the file in the working tree and at the merge base.
 *
 * @phpstan-type ApiEndpointParameter array{name: string, in: 'query'|'path'|'header', isRequired: bool, description: string, options: list<string>, isOptionsCut: bool, isList: bool, isRepeated: bool, hint: string, isChanged: ?bool}
 * @phpstan-type ApiBodyExample array{name: string, value: string, isCut: bool}
 * @phpstan-type ApiEndpoint array{method: string, path: string, summary: string, isChanged: ?bool, isCut: bool, parameters: list<ApiEndpointParameter>, bodyTypes: list<string>, isUploadOnly: bool, bodyExamples: list<ApiBodyExample>}
 * @phpstan-type ApiEndpointsAnswer array{state: 'ready'|'none'|'invalid'|'asleep', file: ?string, error: ?string, isCut: bool, endpoints: list<ApiEndpoint>}
 */
class OpenApiEndpoints
{
    public const MAXIMUM_BYTES = 5242880;

    private const READ_SECONDS = 20;

    private const CACHE_SECONDS = 3600;

    /** Where a file without a name in the preview settings is looked for, in this order, each with the names below. */
    private const PLACES = ['', 'docs/', 'resources/'];

    private const NAMES = ['openapi.yml', 'openapi.yaml', 'openapi.json'];

    private const METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    private const MAXIMUM_HOPS = 20;

    /** The most nodes all operations of one document are resolved to when they are compared with the merge base. */
    private const DOCUMENT_BUDGET = 500000;

    /** The most nodes one operation is resolved to; an operation over it is unknown, the others go on. */
    private const OPERATION_BUDGET = 50000;

    private const VALUE_NODES = 20000;

    private const VALUE_BYTES = 102400;

    private const MAXIMUM_OPTIONS = 5000;

    private const MAXIMUM_ENDPOINTS = 2000;

    private const MAXIMUM_ANSWER_BYTES = 2097152;

    private const MAXIMUM_EXAMPLES = 50;

    private const MAXIMUM_PARAMETERS = 200;

    private const ENDPOINT_OPTIONS = 20000;

    private const ANSWER_OPTIONS = 100000;

    private const CACHE_VERSION = '1';

    private const SKELETON_LEVELS = 3;

    /** Arguments: the checkout, then the paths to try. Prints the path, the size and, when it fits, the file. */
    private const FIND_SCRIPT = <<<'BASH'
cd "$1" || exit 125
root=$(pwd -P) || exit 125
shift
for file in "$@"; do
  [ -L "$file" ] && exit 4
  if [ -f "$file" ]; then
    folder=$(cd "$(dirname "$file")" && pwd -P) || exit 4
    case "$folder/" in "$root"/*) ;; *) exit 4 ;; esac
    size=$(wc -c < "$file") || exit 1
    printf '%s\n%s\n' "$file" "$size"
    [ "$size" -gt 5242880 ] || cat -- "$file" || exit 1
    exit 0
  fi
done
exit 3
BASH;

    /** Arguments: the port and the path the app serves the document at. Prints the document, at most 5 MB. */
    private const SERVED_SCRIPT = <<<'BASH'
exec curl -fsS --max-time 15 --max-filesize 5242880 -H 'Accept: application/json, application/yaml, */*' "http://127.0.0.1:$1$2"
BASH;

    /** Arguments: the checkout, the merge base and the path. Prints the blob id, the size and, when it fits, the file. */
    private const BASE_SCRIPT = <<<'BASH'
cd "$1" || exit 125
blob=$(git rev-parse --verify --quiet "$2:$3") || exit 3
size=$(git cat-file -s "$blob") || exit 1
printf '%s\n%s\n' "$blob" "$size"
[ "$size" -gt 5242880 ] || git cat-file blob "$blob" || exit 1
exit 0
BASH;

    public function __construct(
        private readonly SandboxManager $sandboxes,
        private readonly ThreadPreviewDevServer $devServer,
        private readonly ThreadPreviewManifestReader $reader,
    ) {}

    /**
     * @return ApiEndpointsAnswer
     */
    public function for(Thread $thread, ?string $appName = null): array
    {
        if ($thread->sandbox_state !== ThreadSandboxState::Running || $thread->owner_side === ThreadOwnerSide::Device) {
            return $this->answer('asleep');
        }

        try {
            return $this->read($thread, $appName);
        } catch (Throwable $exception) {
            Log::warning('The OpenAPI file could not be read.', ['exception' => $exception::class, 'threadId' => $thread->id]);

            return $this->answer('invalid', null, 'Yak could not read the OpenAPI file.');
        }
    }

    /**
     * @return ApiEndpointsAnswer
     */
    private function read(Thread $thread, ?string $appName): array
    {
        $manifest = $this->manifest($thread);
        $app = $manifest?->app($appName);
        $api = $app?->api;
        $configured = $api?->openApiPath === null ? null : preg_replace('#\A(\./)+#', '', $api->openApiPath);

        if ($manifest !== null && $app !== null && $configured !== null && str_starts_with($configured, '/')) {
            return $this->readServed($thread, $manifest->portFor($app), $configured, $api->basePath);
        }

        if ($configured !== null && ! $this->isInsideRepository($configured)) {
            return $this->answer('invalid', $configured, 'The OpenAPI path in the preview settings must point to a file inside the repository.');
        }

        $directory = $this->reader->workspacePath($thread);
        $candidates = $configured === null ? $this->candidates() : [$configured];
        $result = $this->run($thread, self::FIND_SCRIPT, [$directory, ...$candidates]);

        if ($result->exitCode() === 3) {
            return $this->answer('none', null, $configured === null ? null : "The preview settings name {$configured}, but this branch has no such file.");
        }

        if ($result->exitCode() === 4) {
            return $this->answer('invalid', null, 'The OpenAPI file must be inside the repository, not a link to somewhere else.');
        }

        if ($result->exitCode() === TimeLimit::TIMED_OUT) {
            return $this->answer('invalid', null, 'Reading the OpenAPI file took too long.');
        }

        if ($result->failed()) {
            return $this->answer('invalid', null, 'Yak could not read the OpenAPI file.');
        }

        [$file, $size, $content] = array_pad(explode("\n", $result->output(), 3), 3, '');
        $file = trim($file);

        if ((int) $size > self::MAXIMUM_BYTES || strlen($content) > self::MAXIMUM_BYTES) {
            return $this->answer('invalid', $file, 'The OpenAPI file is larger than 5 MB.');
        }

        $base = $this->baseFile($thread, $directory, $file);
        $key = 'openapi-endpoints:' . self::CACHE_VERSION . ':' . sha1((string) json_encode([$file, $this->blobId($content), $base === null ? null : $this->blobId($base), $api?->basePath]));

        return Cache::remember($key, self::CACHE_SECONDS, fn (): array => $this->build($file, $content, $base, $api?->basePath));
    }

    /**
     * The OpenAPI document the running app serves at `$path`, such as a spec the app generates. It has no copy at the
     * merge base, so no endpoint is marked as changed.
     *
     * @return ApiEndpointsAnswer
     */
    private function readServed(Thread $thread, int $port, string $path, ?string $basePath): array
    {
        $result = $this->run($thread, self::SERVED_SCRIPT, [(string) $port, $path]);

        if ($result->exitCode() === TimeLimit::TIMED_OUT || $result->exitCode() === 28) {
            return $this->answer('invalid', $path, 'Reading the OpenAPI file took too long.');
        }

        if ($result->exitCode() === 63) {
            return $this->answer('invalid', $path, 'The OpenAPI file is larger than 5 MB.');
        }

        if ($result->exitCode() === 7) {
            return $this->answer('none', null, "The app is not running, so Yak cannot read {$path}.");
        }

        if ($result->failed()) {
            return $this->answer('none', null, "The app does not serve {$path}.");
        }

        $content = $result->output();

        if (strlen($content) > self::MAXIMUM_BYTES) {
            return $this->answer('invalid', $path, 'The OpenAPI file is larger than 5 MB.');
        }

        $key = 'openapi-endpoints:' . self::CACHE_VERSION . ':' . sha1((string) json_encode([$path, $this->blobId($content), null, $basePath]));

        return Cache::remember($key, self::CACHE_SECONDS, fn (): array => $this->build($path, $content, null, $basePath));
    }

    /**
     * @return ApiEndpointsAnswer
     */
    private function build(string $file, string $content, ?string $baseContent, ?string $configuredBasePath): array
    {
        // The merge base is read and let go of first, so only one parsed document is held at a time.
        $base = $this->documentHashes($file, $baseContent);
        $baseHashes = $base['operations'] ?? null;

        try {
            $document = $this->parse($file, $content);
        } catch (ParseException $exception) {
            $line = $exception->getParsedLine();

            return $this->answer('invalid', $file, 'The OpenAPI file is not valid YAML' . ($line > 0 ? " on line {$line}." : '.'));
        } catch (JsonException $exception) {
            return $this->answer('invalid', $file, $this->jsonSentence($exception));
        }

        if (! is_array($document) || ! is_array($document['paths'] ?? null)) {
            return $this->answer('invalid', $file, 'The OpenAPI file has no paths.');
        }

        $budget = self::DOCUMENT_BUDGET;
        $basePath = $this->normalizedBasePath($configuredBasePath ?? $this->serverPath($document));
        $endpoints = [];
        $bytes = 0;
        $isCut = false;
        $answerOptions = self::ANSWER_OPTIONS;

        foreach ($document['paths'] as $path => $rawItem) {
            $item = $this->dereference($document, $rawItem);
            $pathParameters = is_array($item['parameters'] ?? null) ? array_values($item['parameters']) : [];

            foreach (self::METHODS as $method) {
                if (! is_array($item[$method] ?? null)) {
                    continue;
                }

                $operation = $item[$method];
                $changeKey = strtoupper($method) . ' ' . $path;
                $current = $baseHashes === null ? null : $this->operationHash($document, $pathParameters, $operation, $budget);

                [$parameters, $isParametersCut] = $this->parameters($document, $pathParameters, is_array($operation['parameters'] ?? null) ? array_values($operation['parameters']) : [], $answerOptions, $base === null ? null : ($base['parameters'][$changeKey] ?? []), $budget);

                $endpoint = [
                    'method' => strtoupper($method),
                    'path' => $this->clean($basePath . '/' . ltrim((string) $path, '/'), 2048),
                    'summary' => is_string($operation['summary'] ?? null) ? $this->clean($operation['summary'], 300) : '',
                    'isChanged' => match (true) {
                        $baseHashes === null => false,
                        ! array_key_exists($changeKey, $baseHashes) => true,
                        $current === null || $baseHashes[$changeKey] === null => null,
                        default => $baseHashes[$changeKey] !== $current,
                    },
                    'isCut' => $isParametersCut,
                    'parameters' => $parameters,
                    ...$this->body($document, $operation),
                ];
                $bytes += strlen((string) json_encode($endpoint, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));

                if (count($endpoints) >= self::MAXIMUM_ENDPOINTS || $bytes > self::MAXIMUM_ANSWER_BYTES) {
                    $isCut = true;

                    break 2;
                }

                $endpoints[] = $endpoint;
            }
        }

        return $this->answer('ready', $file, null, $endpoints, $isCut);
    }

    /**
     * The hash of each operation of a document, or null when the merge base has no usable file. An operation that
     * does not fit the budget of the document has a null hash.
     *
     * @return array{operations: array<string, ?string>, parameters: array<string, array<string, ?string>>}|null
     */
    private function documentHashes(string $file, ?string $content): ?array
    {
        if ($content === null) {
            return null;
        }

        try {
            $document = $this->parse($file, $content);
        } catch (ParseException|JsonException) {
            return null;
        }

        if (! is_array($document) || ! is_array($document['paths'] ?? null)) {
            return null;
        }

        $budget = self::DOCUMENT_BUDGET;
        $hashes = [];
        $parameterHashes = [];

        foreach ($document['paths'] as $path => $rawItem) {
            $item = $this->dereference($document, $rawItem);
            $pathParameters = is_array($item['parameters'] ?? null) ? array_values($item['parameters']) : [];

            foreach (self::METHODS as $method) {
                if (is_array($item[$method] ?? null)) {
                    $key = strtoupper($method) . ' ' . $path;
                    $hashes[$key] = $this->operationHash($document, $pathParameters, $item[$method], $budget);
                    $parameterHashes[$key] = [];

                    foreach ($this->mergedParameters($document, $pathParameters, is_array($item[$method]['parameters'] ?? null) ? array_values($item[$method]['parameters']) : []) as $id => $parameter) {
                        // Only the first 200 parameters of an operation are ever compared.
                        if (count($parameterHashes[$key]) >= self::MAXIMUM_PARAMETERS) {
                            break;
                        }

                        $parameterHashes[$key][$id] = $this->parameterHash($document, $parameter, $budget);
                    }
                }
            }
        }

        return ['operations' => $hashes, 'parameters' => $parameterHashes];
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @param  list<mixed>  $pathParameters
     * @param  array<array-key, mixed>  $operation
     */
    private function operationHash(array $document, array $pathParameters, array $operation, int &$budget): ?string
    {
        $local = min(self::OPERATION_BUDGET, $budget);
        $before = $local;
        $resolved = $this->resolved($document, ['parameters' => $pathParameters, 'operation' => $operation], [], $local);
        $budget -= $before - max($local, 0);

        return $local < 0 ? null : md5((string) json_encode($resolved, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Every reference replaced by what it points to. A reference that is on the way to itself stays as it is. The
     * budget counts the nodes; once it is below zero the caller must not trust the result.
     *
     * @param  array<array-key, mixed>  $document
     * @param  list<string>  $stack
     */
    private function resolved(array $document, mixed $node, array $stack, int &$budget): mixed
    {
        if (--$budget < 0 || ! is_array($node)) {
            return $budget < 0 ? null : $node;
        }

        if (is_string($node['$ref'] ?? null)) {
            $reference = $node['$ref'];
            $target = in_array($reference, $stack, true) ? null : $this->pointer($document, $reference);

            return $target === null ? ['$ref' => $reference] : $this->resolved($document, $target, [...$stack, $reference], $budget);
        }

        $copy = [];

        foreach ($node as $key => $child) {
            if ($budget < 0) {
                break;
            }

            $copy[$key] = $this->resolved($document, $child, $stack, $budget);
        }

        return $copy;
    }

    private function jsonSentence(JsonException $exception): string
    {
        return $exception->getCode() === JSON_ERROR_DEPTH ? 'The OpenAPI file is nested deeper than 512 levels.' : 'The OpenAPI file is not valid JSON.';
    }

    private function parse(string $file, string $content): mixed
    {
        if (str_ends_with(strtolower($file), '.json')) {
            return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        }

        return Yaml::parse($content, 0);
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @param  list<mixed>  $pathLevel
     * @param  list<mixed>  $operationLevel
     * @param  array<string, ?string>|null  $baseHashes  the parameter hashes of this operation at the merge base; null when there is no base file
     * @return array{0: list<ApiEndpointParameter>, 1: bool} the parameters (at most 200) and whether some were left out
     */
    private function parameters(array $document, array $pathLevel, array $operationLevel, int &$answerOptions, ?array $baseHashes, int &$budget): array
    {
        $merged = $this->mergedParameters($document, $pathLevel, $operationLevel);

        $parameters = [];
        $isCut = false;
        $endpointOptions = self::ENDPOINT_OPTIONS;

        foreach ($merged as $id => $parameter) {
            if (count($parameters) >= self::MAXIMUM_PARAMETERS) {
                $isCut = true;

                break;
            }

            $schema = $this->dereference($document, $parameter['schema'] ?? $parameter);
            $isArray = ($schema['type'] ?? null) === 'array';
            $valueSchema = $isArray ? $this->dereference($document, $schema['items'] ?? []) : $schema;

            // The options are charged before they are built, so no limit is passed after the fact.
            [$options, $isOptionsCut] = $this->options($valueSchema, min($endpointOptions, $answerOptions));
            $endpointOptions -= count($options);
            $answerOptions -= count($options);

            $parameters[] = [
                'name' => $this->clean($parameter['name'], 200),
                'in' => $parameter['in'],
                'isRequired' => $parameter['in'] === 'path' || ($parameter['required'] ?? false) === true,
                'description' => is_string($parameter['description'] ?? null) ? $this->clean($parameter['description'], 1000) : '',
                'options' => $options,
                'isOptionsCut' => $isOptionsCut,
                'isList' => $isArray && ($parameter['explode'] ?? null) === false,
                'isRepeated' => $isArray && ($parameter['explode'] ?? null) !== false,
                'hint' => $this->hint($schema, $valueSchema, $isArray),
                'isChanged' => match (true) {
                    $baseHashes === null => false,
                    ! array_key_exists($id, $baseHashes) => true,
                    default => ($current = $this->parameterHash($document, $parameter, $budget)) === null || $baseHashes[$id] === null ? null : $baseHashes[$id] !== $current,
                },
            ];
        }

        return [$parameters, $isCut];
    }

    /**
     * The parameters of an operation by `in:name`, an operation's own replacing one of its path.
     *
     * @param  array<array-key, mixed>  $document
     * @param  list<mixed>  $pathLevel
     * @param  list<mixed>  $operationLevel
     * @return array<string, array<array-key, mixed>>
     */
    private function mergedParameters(array $document, array $pathLevel, array $operationLevel): array
    {
        $merged = [];

        foreach ([...$pathLevel, ...$operationLevel] as $raw) {
            $parameter = $this->dereference($document, $raw);
            $name = $parameter['name'] ?? null;
            $in = $parameter['in'] ?? null;

            if (is_string($name) && in_array($in, ['query', 'path', 'header'], true)) {
                $merged["{$in}:{$name}"] = $parameter;
            }
        }

        return $merged;
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @param  array<array-key, mixed>  $parameter
     */
    private function parameterHash(array $document, array $parameter, int &$budget): ?string
    {
        $local = min(self::OPERATION_BUDGET, $budget);
        $before = $local;
        $resolved = $this->resolved($document, $parameter, [], $local);
        $budget -= $before - max($local, 0);

        return $local < 0 ? null : md5((string) json_encode($resolved, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * The allowed values, at most 5,000 of them and at most what is left in `$allowance`.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array{0: list<string>, 1: bool}
     */
    private function options(array $schema, int $allowance): array
    {
        $options = [];

        foreach (is_array($schema['enum'] ?? null) ? $schema['enum'] : [] as $value) {
            if (! is_scalar($value)) {
                continue;
            }

            if (count($options) >= min(self::MAXIMUM_OPTIONS, $allowance)) {
                return [$options, true];
            }

            $options[] = $this->clean(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, 200);
        }

        return [$options, false];
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @param  array<array-key, mixed>  $valueSchema
     */
    private function hint(array $schema, array $valueSchema, bool $isArray): string
    {
        $type = $valueSchema['type'] ?? null;
        $type = is_array($type) ? implode('/', array_filter($type, is_string(...))) : $type;
        $parts = [];

        if (is_string($type) && $type !== '') {
            $parts[] = $this->clean(($isArray ? 'list of ' : '') . $type . (is_string($valueSchema['format'] ?? null) ? " ({$valueSchema['format']})" : ''), 100);
        }

        foreach (['default' => 'default', 'minimum' => 'minimum', 'maximum' => 'maximum', 'minLength' => 'shortest', 'maxLength' => 'longest', 'example' => 'example'] as $property => $label) {
            $value = $schema[$property] ?? $valueSchema[$property] ?? null;

            if (is_scalar($value)) {
                $parts[] = "{$label} " . $this->clean(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, 100);
            }
        }

        return implode(', ', $parts);
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @param  array<array-key, mixed>  $operation
     * @return array{bodyTypes: list<string>, isUploadOnly: bool, bodyExamples: list<ApiBodyExample>}
     */
    private function body(array $document, array $operation): array
    {
        $content = $this->dereference($document, $operation['requestBody'] ?? [])['content'] ?? [];
        $content = is_array($content) ? $content : [];
        $types = [];

        foreach (array_keys($content) as $type) {
            if (strtolower(trim(explode(';', (string) $type)[0])) !== 'multipart/form-data') {
                $types[] = $this->clean((string) $type, 200);
            }
        }

        return [
            'bodyTypes' => $types,
            'isUploadOnly' => $content !== [] && $types === [],
            'bodyExamples' => $types === [] ? [] : $this->examples($document, $this->dereference($document, $content[$types[0]]), $types[0]),
        ];
    }

    /**
     * Every named example in file order (at most 50); else the single example; else a skeleton of the schema for a
     * JSON type. Each value is bounded in nodes and bytes.
     *
     * @param  array<array-key, mixed>  $document
     * @param  array<array-key, mixed>  $media
     * @return list<ApiBodyExample>
     */
    private function examples(array $document, array $media, string $type): array
    {
        $examples = [];

        foreach (is_array($media['examples'] ?? null) ? $media['examples'] : [] as $name => $raw) {
            $example = $this->dereference($document, $raw);

            if (! array_key_exists('value', $example)) {
                continue;
            }

            if (count($examples) >= self::MAXIMUM_EXAMPLES) {
                return array_map(fn (array $listed): array => [...$listed, 'isCut' => true], $examples);
            }

            $budget = self::VALUE_NODES;
            $examples[] = $this->example((string) $name, $this->capped($example['value'], $budget), $budget < 0);
        }

        if ($examples === [] && array_key_exists('example', $media)) {
            $budget = self::VALUE_NODES;
            $examples[] = $this->example('Example', $this->capped($media['example'], $budget), $budget < 0);
        }

        if ($examples === [] && str_contains(strtolower($type), 'json') && ($schema = $this->dereference($document, $media['schema'] ?? [])) !== []) {
            $budget = self::VALUE_NODES;
            $examples[] = $this->example('From the schema', $this->skeleton($document, $schema, 1, 0, $budget), $budget < 0);
        }

        return $examples;
    }

    /**
     * @return ApiBodyExample
     */
    private function example(string $name, mixed $value, bool $isCut): array
    {
        $text = $this->text($value);

        if (strlen($text) > self::VALUE_BYTES) {
            $text = mb_strcut($text, 0, self::VALUE_BYTES);
            $isCut = true;
        }

        return ['name' => $this->clean($name, 200), 'value' => $text, 'isCut' => $isCut];
    }

    /**
     * A body that has every property of the schema with an example, a default, the first allowed value or an empty
     * value, down to three levels of objects and lists; what is deeper is empty. Every call spends one node of the
     * budget; once it is below zero the rest is left out.
     *
     * @param  array<array-key, mixed>  $document
     */
    private function skeleton(array $document, mixed $schema, int $level, int $steps, int &$budget): mixed
    {
        if (--$budget < 0) {
            return null;
        }

        $schema = $this->dereference($document, $schema);

        foreach (['example', 'default'] as $property) {
            if (array_key_exists($property, $schema)) {
                return $this->capped($schema[$property], $budget);
            }
        }

        if (is_array($schema['enum'] ?? null) && $schema['enum'] !== []) {
            return $this->capped($schema['enum'][array_key_first($schema['enum'])], $budget);
        }

        if ($steps < self::MAXIMUM_HOPS) {
            foreach (['oneOf', 'anyOf'] as $property) {
                if (is_array($schema[$property] ?? null) && $schema[$property] !== []) {
                    return $this->skeleton($document, $schema[$property][array_key_first($schema[$property])], $level, $steps + 1, $budget);
                }
            }

            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];

            foreach (array_slice(is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [], 0, 50) as $part) {
                $part = $this->dereference($document, $part);
                $properties = array_merge($properties, is_array($part['properties'] ?? null) ? $part['properties'] : []);
                $schema['type'] ??= $part['type'] ?? null;
            }

            if ($properties !== []) {
                $schema['properties'] = $properties;
            }
        }

        $type = $schema['type'] ?? (isset($schema['properties']) ? 'object' : null);
        $type = is_array($type) ? (array_values(array_filter($type, fn (mixed $each): bool => $each !== 'null'))[0] ?? null) : $type;

        switch ($type) {
            case 'object':
                if ($level > self::SKELETON_LEVELS || ! is_array($schema['properties'] ?? null) || $schema['properties'] === []) {
                    return (object) [];
                }

                $object = [];

                foreach ($schema['properties'] as $name => $property) {
                    if ($budget < 0) {
                        break;
                    }

                    $object[$name] = $this->skeleton($document, $property, $level + 1, 0, $budget);
                }

                return $object;
            case 'array':
                return $level > self::SKELETON_LEVELS ? [] : [$this->skeleton($document, $schema['items'] ?? [], $level + 1, 0, $budget)];
            case 'integer':
            case 'number':
                return 0;
            case 'boolean':
                return false;
            case 'string':
                return '';
            default:
                return null;
        }
    }

    /**
     * A copy of a value with at most the budget's nodes; what does not fit is left out and the budget goes below zero.
     */
    private function capped(mixed $value, int &$budget): mixed
    {
        if (--$budget < 0) {
            return null;
        }

        if (is_string($value)) {
            if (strlen($value) > self::VALUE_BYTES) {
                $budget = -1;
            }

            return $this->clean($value, self::VALUE_BYTES);
        }

        if (! is_array($value)) {
            return $value;
        }

        $copy = [];

        foreach ($value as $key => $child) {
            if ($budget < 0) {
                break;
            }

            $copy[$key] = $this->capped($child, $budget);
        }

        return $copy;
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? $value : (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /** Text that is valid UTF-8 and at most `$characters` long. */
    private function clean(string $text, int $characters): string
    {
        return mb_substr(mb_convert_encoding($text, 'UTF-8', 'UTF-8'), 0, $characters);
    }

    /**
     * What a node is once its `$ref` is followed; an unknown or endless reference gives an empty array.
     *
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    private function dereference(array $document, mixed $node): array
    {
        for ($hops = 0; is_array($node) && is_string($node['$ref'] ?? null) && $hops < self::MAXIMUM_HOPS; $hops++) {
            $node = $this->pointer($document, $node['$ref']);
        }

        return is_array($node) && ! isset($node['$ref']) ? $node : [];
    }

    /**
     * @param  array<array-key, mixed>  $document
     */
    private function pointer(array $document, string $reference): mixed
    {
        if (! str_starts_with($reference, '#/')) {
            return null;
        }

        $node = $document;

        foreach (explode('/', substr($reference, 2)) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($segment));

            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }

            $node = $node[$segment];
        }

        return $node;
    }

    /**
     * The path of the first server; the variables of the address take their default value.
     *
     * @param  array<array-key, mixed>  $document
     */
    private function serverPath(array $document): string
    {
        $servers = is_array($document['servers'] ?? null) ? $document['servers'] : [];
        $server = is_array($servers[0] ?? null) ? $servers[0] : [];
        $variables = is_array($server['variables'] ?? null) ? $server['variables'] : [];
        $url = $server['url'] ?? $document['basePath'] ?? '';

        if (! is_string($url)) {
            return '';
        }

        // A variable without a default leaves a gap that parse_url() misreads: `//v1` as a host, `https:///v1` as no address.
        // Only the path counts, so a fixed host stands in for a missing or empty one.
        $url = (string) preg_replace('#^/(?!/)#', 'http://host/', $url);
        $url = (string) preg_replace_callback('/\{([^}]+)\}/', function (array $match) use ($variables): string {
            $default = is_array($variables[$match[1]] ?? null) ? ($variables[$match[1]]['default'] ?? '') : '';

            return is_scalar($default) ? (string) $default : '';
        }, $url);
        $url = (string) preg_replace('#^[^/?\#]*://[^/?\#]*#', 'http://host', $url);

        return (string) parse_url($url, PHP_URL_PATH);
    }

    private function normalizedBasePath(string $path): string
    {
        $trimmed = trim($path, '/');

        return $trimmed === '' ? '' : '/' . $trimmed;
    }

    /** A path in the repository: not absolute, no `..` segment, no line break. */
    private function isInsideRepository(string $path): bool
    {
        return $path !== '' && ! str_starts_with($path, '/') && ! in_array('..', explode('/', $path), true) && preg_match('/[\x00-\x1f\x7f]/', $path) !== 1;
    }

    /**
     * @return list<string>
     */
    private function candidates(): array
    {
        $paths = [];

        foreach (self::PLACES as $place) {
            foreach (self::NAMES as $name) {
                $paths[] = $place . $name;
            }
        }

        return $paths;
    }

    /** The file at the merge base of the primary checkout, or null when there is none, it is too large or it cannot be read. */
    private function baseFile(Thread $thread, string $directory, string $file): ?string
    {
        $sha = $thread->diff()->value('base_sha');

        if (! is_string($sha) || preg_match('/\A[0-9a-f]{40,64}\z/D', $sha) !== 1) {
            return null;
        }

        try {
            $result = $this->run($thread, self::BASE_SCRIPT, [$directory, $sha, $file]);
        } catch (Throwable) {
            return null;
        }

        if ($result->failed()) {
            return null;
        }

        [, $size, $content] = array_pad(explode("\n", $result->output(), 3), 3, '');

        return (int) $size > self::MAXIMUM_BYTES || strlen($content) > self::MAXIMUM_BYTES ? null : $content;
    }

    private function manifest(Thread $thread): ?PreviewManifest
    {
        try {
            return $this->devServer->cachedManifest($thread) ?? $this->reader->read($thread, self::READ_SECONDS)->manifest;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  list<string>  $arguments
     */
    private function run(Thread $thread, string $script, array $arguments): ProcessResult
    {
        return $this->sandboxes->exec($thread, TimeLimit::command(self::READ_SECONDS, ['bash', '-c', $script, 'yak-openapi', ...$arguments]), null, [], TimeLimit::hostSeconds(self::READ_SECONDS));
    }

    /** The id git gives a file's content. */
    private function blobId(string $content): string
    {
        return sha1('blob ' . strlen($content) . "\0" . $content);
    }

    /**
     * @param  'ready'|'none'|'invalid'|'asleep'  $state
     * @param  list<ApiEndpoint>  $endpoints
     * @return ApiEndpointsAnswer
     */
    private function answer(string $state, ?string $file = null, ?string $error = null, array $endpoints = [], bool $isCut = false): array
    {
        return ['state' => $state, 'file' => $file, 'error' => $error, 'isCut' => $isCut, 'endpoints' => $endpoints];
    }
}
