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
 * Only local `$ref` pointers are followed, each at most 20 hops, and a reference that points back at itself ends. The
 * parsed result is cached by the git blob hashes of the file in the working tree and at the merge base.
 *
 * @phpstan-type ApiEndpointParameter array{name: string, in: 'query'|'path'|'header', isRequired: bool, description: string, options: list<string>, isList: bool, isRepeated: bool, hint: string}
 * @phpstan-type ApiEndpoint array{method: string, path: string, summary: string, isChanged: bool, parameters: list<ApiEndpointParameter>, bodyTypes: list<string>, isUploadOnly: bool, bodyExamples: list<array{name: string, value: string}>}
 * @phpstan-type ApiEndpointsAnswer array{state: 'ready'|'none'|'invalid'|'asleep', file: ?string, error: ?string, endpoints: list<ApiEndpoint>}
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

    /** The most nodes one operation is resolved to when it is compared with the merge base. */
    private const NODE_BUDGET = 50000;

    private const SKELETON_LEVELS = 3;

    /** Arguments: the checkout, then the paths to try. Prints the path, the size and, when it fits, the file. */
    private const FIND_SCRIPT = <<<'BASH'
cd "$1" || exit 125
shift
for file in "$@"; do
  if [ -f "$file" ]; then
    size=$(wc -c < "$file") || exit 1
    printf '%s\n%s\n' "$file" "$size"
    [ "$size" -gt 5242880 ] || cat -- "$file" || exit 1
    exit 0
  fi
done
exit 3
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
        $api = $this->manifest($thread)?->app($appName)?->api;
        $configured = $api?->openApiPath === null ? null : preg_replace('#\A(\./)+#', '', $api->openApiPath);

        if ($configured !== null && ! $this->isInsideRepository($configured)) {
            return $this->answer('invalid', $configured, 'The OpenAPI path in the preview settings must point to a file inside the repository.');
        }

        $directory = $this->reader->workspacePath($thread);
        $candidates = $configured === null ? $this->candidates() : [$configured];
        $result = $this->run($thread, self::FIND_SCRIPT, [$directory, ...$candidates]);

        if ($result->exitCode() === 3) {
            return $this->answer('none', null, $configured === null ? null : "The preview settings name {$configured}, but this branch has no such file.");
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
        $key = 'openapi-endpoints:' . sha1((string) json_encode([$file, $this->blobId($content), $base === null ? null : $this->blobId($base), $api?->basePath]));

        return Cache::remember($key, self::CACHE_SECONDS, fn (): array => $this->build($file, $content, $base, $api?->basePath));
    }

    /**
     * @return ApiEndpointsAnswer
     */
    private function build(string $file, string $content, ?string $baseContent, ?string $configuredBasePath): array
    {
        try {
            $document = $this->parse($file, $content);
        } catch (ParseException $exception) {
            $line = $exception->getParsedLine();

            return $this->answer('invalid', $file, 'The OpenAPI file is not valid YAML' . ($line > 0 ? " on line {$line}." : '.'));
        } catch (JsonException) {
            return $this->answer('invalid', $file, 'The OpenAPI file is not valid JSON.');
        }

        if (! is_array($document) || ! is_array($document['paths'] ?? null)) {
            return $this->answer('invalid', $file, 'The OpenAPI file has no paths.');
        }

        $baseHashes = $this->baseHashes($file, $baseContent);
        $basePath = $this->normalizedBasePath($configuredBasePath ?? $this->serverPath($document));
        $endpoints = [];

        foreach ($document['paths'] as $path => $rawItem) {
            $item = $this->dereference($document, $rawItem);
            $pathParameters = is_array($item['parameters'] ?? null) ? array_values($item['parameters']) : [];

            foreach (self::METHODS as $method) {
                if (! is_array($item[$method] ?? null)) {
                    continue;
                }

                $operation = $item[$method];
                $changeKey = strtoupper($method) . ' ' . $path;

                $endpoints[] = [
                    'method' => strtoupper($method),
                    'path' => $basePath . '/' . ltrim((string) $path, '/'),
                    'summary' => is_string($operation['summary'] ?? null) ? $operation['summary'] : '',
                    'isChanged' => $baseHashes !== null && ($baseHashes[$changeKey] ?? null) !== $this->operationHash($document, $pathParameters, $operation),
                    'parameters' => $this->parameters($document, $pathParameters, is_array($operation['parameters'] ?? null) ? array_values($operation['parameters']) : []),
                    ...$this->body($document, $operation),
                ];
            }
        }

        return $this->answer('ready', $file, null, $endpoints);
    }

    /**
     * @return array<string, string>|null operation key => hash, or null when the merge base has no usable file
     */
    private function baseHashes(string $file, ?string $baseContent): ?array
    {
        if ($baseContent === null) {
            return null;
        }

        try {
            $document = $this->parse($file, $baseContent);
        } catch (ParseException|JsonException) {
            return null;
        }

        if (! is_array($document) || ! is_array($document['paths'] ?? null)) {
            return null;
        }

        $hashes = [];

        foreach ($document['paths'] as $path => $rawItem) {
            $item = $this->dereference($document, $rawItem);
            $pathParameters = is_array($item['parameters'] ?? null) ? array_values($item['parameters']) : [];

            foreach (self::METHODS as $method) {
                if (is_array($item[$method] ?? null)) {
                    $hashes[strtoupper($method) . ' ' . $path] = $this->operationHash($document, $pathParameters, $item[$method]);
                }
            }
        }

        return $hashes;
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @param  list<mixed>  $pathParameters
     * @param  array<array-key, mixed>  $operation
     */
    private function operationHash(array $document, array $pathParameters, array $operation): string
    {
        $budget = self::NODE_BUDGET;
        $resolved = $this->resolved($document, ['parameters' => $pathParameters, 'operation' => $operation], [], $budget);

        return md5((string) json_encode($resolved, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Every reference replaced by what it points to. A reference that is on the way to itself stays as it is.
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

        return array_map(fn (mixed $child): mixed => $this->resolved($document, $child, $stack, $budget), $node);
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
     * @return list<ApiEndpointParameter>
     */
    private function parameters(array $document, array $pathLevel, array $operationLevel): array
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

        $parameters = [];

        foreach ($merged as $parameter) {
            $schema = $this->dereference($document, $parameter['schema'] ?? $parameter);
            $isArray = ($schema['type'] ?? null) === 'array';
            $valueSchema = $isArray ? $this->dereference($document, $schema['items'] ?? []) : $schema;

            $parameters[] = [
                'name' => $parameter['name'],
                'in' => $parameter['in'],
                'isRequired' => $parameter['in'] === 'path' || ($parameter['required'] ?? false) === true,
                'description' => is_string($parameter['description'] ?? null) ? $parameter['description'] : '',
                'options' => $this->options($valueSchema),
                'isList' => $isArray && ($parameter['explode'] ?? null) === false,
                'isRepeated' => $isArray && ($parameter['explode'] ?? null) !== false,
                'hint' => $this->hint($schema, $valueSchema, $isArray),
            ];
        }

        return $parameters;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return list<string>
     */
    private function options(array $schema): array
    {
        $options = [];

        foreach (is_array($schema['enum'] ?? null) ? $schema['enum'] : [] as $value) {
            if (is_scalar($value)) {
                $options[] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }

        return $options;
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
            $parts[] = ($isArray ? 'list of ' : '') . $type . (is_string($valueSchema['format'] ?? null) ? " ({$valueSchema['format']})" : '');
        }

        foreach (['default' => 'default', 'minimum' => 'minimum', 'maximum' => 'maximum', 'minLength' => 'shortest', 'maxLength' => 'longest', 'example' => 'example'] as $property => $label) {
            $value = $schema[$property] ?? $valueSchema[$property] ?? null;

            if (is_scalar($value)) {
                $parts[] = "{$label} " . (is_bool($value) ? ($value ? 'true' : 'false') : $value);
            }
        }

        return implode(', ', $parts);
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @param  array<array-key, mixed>  $operation
     * @return array{bodyTypes: list<string>, isUploadOnly: bool, bodyExamples: list<array{name: string, value: string}>}
     */
    private function body(array $document, array $operation): array
    {
        $content = $this->dereference($document, $operation['requestBody'] ?? [])['content'] ?? [];
        $content = is_array($content) ? $content : [];
        $types = [];

        foreach (array_keys($content) as $type) {
            if (strtolower(trim(explode(';', (string) $type)[0])) !== 'multipart/form-data') {
                $types[] = (string) $type;
            }
        }

        return [
            'bodyTypes' => $types,
            'isUploadOnly' => $content !== [] && $types === [],
            'bodyExamples' => $types === [] ? [] : $this->examples($document, $this->dereference($document, $content[$types[0]]), $types[0]),
        ];
    }

    /**
     * Every named example in file order; else the single example; else a skeleton of the schema for a JSON type.
     *
     * @param  array<array-key, mixed>  $document
     * @param  array<array-key, mixed>  $media
     * @return list<array{name: string, value: string}>
     */
    private function examples(array $document, array $media, string $type): array
    {
        $examples = [];

        foreach (is_array($media['examples'] ?? null) ? $media['examples'] : [] as $name => $raw) {
            $example = $this->dereference($document, $raw);

            if (array_key_exists('value', $example)) {
                $examples[] = ['name' => (string) $name, 'value' => $this->text($example['value'])];
            }
        }

        if ($examples === [] && array_key_exists('example', $media)) {
            $examples[] = ['name' => 'Example', 'value' => $this->text($media['example'])];
        }

        if ($examples === [] && str_contains(strtolower($type), 'json') && ($schema = $this->dereference($document, $media['schema'] ?? [])) !== []) {
            $examples[] = ['name' => 'From the schema', 'value' => $this->text($this->skeleton($document, $schema, 1, 0))];
        }

        return $examples;
    }

    /**
     * A body that has every property of the schema with an example, a default, the first allowed value or an empty
     * value, down to three levels of objects and lists; what is deeper is empty.
     *
     * @param  array<array-key, mixed>  $document
     */
    private function skeleton(array $document, mixed $schema, int $level, int $steps): mixed
    {
        $schema = $this->dereference($document, $schema);

        foreach (['example', 'default'] as $property) {
            if (array_key_exists($property, $schema)) {
                return $schema[$property];
            }
        }

        if (is_array($schema['enum'] ?? null) && $schema['enum'] !== []) {
            return $schema['enum'][array_key_first($schema['enum'])];
        }

        if ($steps < self::MAXIMUM_HOPS) {
            foreach (['oneOf', 'anyOf'] as $property) {
                if (is_array($schema[$property] ?? null) && $schema[$property] !== []) {
                    return $this->skeleton($document, $schema[$property][array_key_first($schema[$property])], $level, $steps + 1);
                }
            }

            foreach (is_array($schema['allOf'] ?? null) ? $schema['allOf'] : [] as $part) {
                $part = $this->dereference($document, $part);
                $schema['properties'] = [...(is_array($schema['properties'] ?? null) ? $schema['properties'] : []), ...(is_array($part['properties'] ?? null) ? $part['properties'] : [])];
                $schema['type'] ??= $part['type'] ?? null;
            }
        }

        $type = $schema['type'] ?? (isset($schema['properties']) ? 'object' : null);
        $type = is_array($type) ? (array_values(array_filter($type, fn (mixed $each): bool => $each !== 'null'))[0] ?? null) : $type;

        return match ($type) {
            'object' => $level > self::SKELETON_LEVELS || ! is_array($schema['properties'] ?? null) || $schema['properties'] === []
                ? (object) []
                : array_map(fn (mixed $property): mixed => $this->skeleton($document, $property, $level + 1, 0), $schema['properties']),
            'array' => $level > self::SKELETON_LEVELS ? [] : [$this->skeleton($document, $schema['items'] ?? [], $level + 1, 0)],
            'integer', 'number' => 0,
            'boolean' => false,
            'string' => '',
            default => null,
        };
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? $value : (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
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
        $server = is_array($document['servers'][0] ?? null) ? $document['servers'][0] : [];
        $url = $server['url'] ?? $document['basePath'] ?? '';

        if (! is_string($url)) {
            return '';
        }

        $url = (string) preg_replace_callback('/\{([^}]+)\}/', fn (array $match): string => (string) ($server['variables'][$match[1]]['default'] ?? ''), $url);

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
            return $this->devServer->cachedManifest($thread) ?? $this->reader->read($thread)->manifest;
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
    private function answer(string $state, ?string $file = null, ?string $error = null, array $endpoints = []): array
    {
        return ['state' => $state, 'file' => $file, 'error' => $error, 'endpoints' => $endpoints];
    }
}
