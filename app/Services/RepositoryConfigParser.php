<?php

namespace App\Services;

use App\Services\Datasets\DatasetConfig;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Parses and validates one file from a repository's `.yak/` directory.
 *
 * Limits match the dashboard form requests, so a value the form rejects is
 * also rejected in a file.
 */
class RepositoryConfigParser
{
    /** File names under `.yak/` that Yak reads. */
    public const FILES = ['config.yml', 'preview.yml', 'risk-profile.yml', 'AGENTS.md', 'preview.sh'];

    public const MAX_BYTES = 1048576;

    /** Most errors parse() returns; the rest collapse into one summary line. */
    public const MAX_ERRORS = 100;

    private const OBJECT_KEY = '#^(?!/)(?!.*\.\.)[A-Za-z0-9_./-]+$#D';

    /** A path inside the checkout: relative, no `..` segment, no control characters. */
    private const RELATIVE_PATH = '#^(?!/)(?!(?:.*/)?\.\.(?:/|$))[^\x00-\x1f\x7f]+$#D';

    /** Upper-case names, without the ones that change how the command runs. */
    private const SECRET_NAME = '/^(?!YAK_)(?!(?:PATH|HOME|USER|SHELL|PWD|LD_PRELOAD|LD_LIBRARY_PATH)$)[A-Z][A-Z0-9_]{0,63}$/D';

    /** A file inside the repository, or a path the running app serves when it starts with a slash. */
    private const OPENAPI_PATH = '#^(?!.*\.\.)/?[A-Za-z0-9_./-]+$#D';

    private const PATH_GLOB = '#^[A-Za-z0-9_./*?\-]+$#D';

    /** The `api` block of preview.yml, shared by the top level and every app. */
    private const API_KEYS = [
        'openapi' => [], 'base_path' => [],
        'test_keys' => ['*' => ['label' => [], 'command' => [], 'value' => [], 'in' => [], 'name' => []]],
    ];

    /**
     * Known keys per file as a nested tree: each key maps to the tree of its
     * children, `[]` marks a leaf, and `'*'` stands for every item of a list.
     *
     * @var array<string, array<string, mixed>>
     */
    private const KEYS = [
        'config.yml' => [
            'version' => [], 'description' => [], 'ci' => [], 'destroy_after_hours' => [], 'refresh' => [],
            'walkthrough' => ['public_site_url' => []],
            'pull_requests' => ['large_change_lines' => []],
            'co_owner_gate' => ['mode' => []],
            'mac' => ['setup' => []],
            'data' => [
                'name' => [], 'mount_path' => [], 'command' => [], 'prefix' => [], 'version_key' => [],
                'version_file' => [], 'secrets' => [], 'check_every_hours' => [], 'size_gb' => [],
            ],
            'review' => [
                'enabled' => [], 'exclude_paths' => [], 'comment_style' => [], 'deep' => ['enabled' => []],
                'approval' => [
                    'mode' => [], 'allowed_paths' => [], 'blocked_paths' => [], 'required_checks' => [],
                    'max_files' => [], 'max_lines' => [], 'max_risk_score' => [], 'min_confidence' => [],
                ],
            ],
        ],
        'preview.yml' => [
            'port' => [], 'health_probe_path' => [], 'cold_start' => [], 'checkout_refresh' => [],
            'wake_timeout_seconds' => [], 'cold_start_timeout_seconds' => [],
            'checkout_refresh_timeout_seconds' => [], 'health_probe_timeout_seconds' => [],
            'api' => self::API_KEYS,
            'apps' => ['*' => ['name' => [], 'default' => [], 'port' => [], 'path' => [], 'api' => self::API_KEYS]],
        ],
        'risk-profile.yml' => [
            'version' => [],
            'concerns' => ['*' => ['name' => [], 'approval' => [], 'description' => []]],
        ],
    ];

    /**
     * The known-key tree for a file (see KEYS), for tools that mirror the
     * schema such as the published JSON Schema.
     *
     * @return array<string, mixed>
     */
    public static function keyTree(string $file): array
    {
        return self::KEYS[$file] ?? throw new \InvalidArgumentException("Unknown file {$file}");
    }

    /**
     * @param  array<string, mixed>  $tree
     * @return list<string>
     */
    private function unknownKeys(mixed $value, array $tree, string $prefix = ''): array
    {
        if (! is_array($value) || $tree === []) {
            return [];
        }

        $errors = [];
        foreach ($value as $key => $child) {
            $path = $prefix . $key;
            $subtree = isset($tree['*']) && array_is_list($value) ? $tree['*'] : ($tree[$key] ?? null);
            if ($subtree === null) {
                $errors[] = "{$path}: unknown key";

                continue;
            }
            array_push($errors, ...$this->unknownKeys($child, $subtree, "{$path}."));
        }

        return $errors;
    }

    /** @return array{data: mixed, errors: list<string>} */
    public function parse(string $file, string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            return $this->invalid(["{$file}: must be at most 1 MiB"]);
        }

        if ($file === 'AGENTS.md') {
            return mb_strlen($content) > 10000
                ? $this->invalid(['AGENTS.md: must be at most 10000 characters'])
                : ['data' => $content, 'errors' => []];
        }

        if ($file === 'preview.sh') {
            return ['data' => $content, 'errors' => []];
        }

        try {
            $data = Yaml::parse($content);
        } catch (ParseException $exception) {
            return $this->invalid(["{$file}: {$exception->getMessage()}"]);
        }

        if (! is_array($data) || $data === [] || array_is_list($data)) {
            return $this->invalid(["{$file}: must be a YAML mapping"]);
        }

        $errors = $this->unknownKeys($data, self::KEYS[$file]);

        $validator = Validator::make($data, $this->rules($file), match ($file) {
            'risk-profile.yml' => [
                'version.required' => 'The version must be 2.',
                'version.in' => 'The version must be 2.',
            ],
            'preview.yml' => [
                'api.missing_with' => 'put the api block under one of the apps',
                ...$this->apiMessages('api'),
                ...$this->apiMessages('apps.*.api'),
            ],
            default => [],
        });
        foreach ($validator->errors()->messages() as $key => $messages) {
            foreach ($messages as $message) {
                $errors[] = "{$key}: {$message}";
            }
        }

        return $errors === [] ? ['data' => $data, 'errors' => []] : $this->invalid($errors);
    }

    /**
     * @param  list<string>  $errors
     * @return array{data: null, errors: list<string>}
     */
    private function invalid(array $errors): array
    {
        if (count($errors) > self::MAX_ERRORS) {
            $hidden = count($errors) - self::MAX_ERRORS;
            $errors = [...array_slice($errors, 0, self::MAX_ERRORS), "… and {$hidden} more errors"];
        }

        return ['data' => null, 'errors' => $errors];
    }

    /** @return array<string, string> */
    private function apiMessages(string $prefix): array
    {
        return [
            "{$prefix}.openapi.regex" => 'must be a path inside the repository, or a path the app serves that starts with /',
            "{$prefix}.base_path.starts_with" => 'must start with /',
            "{$prefix}.test_keys.*.name.required_if" => 'is required when in is query or header',
            "{$prefix}.test_keys.*.command.required_without" => 'or value is required',
            "{$prefix}.test_keys.*.command.prohibits" => 'and value cannot both be set',
            "{$prefix}.test_keys.*.value.regex" => 'must be plain ASCII without spaces',
        ];
    }

    /** @return array<string, array<int, mixed>> */
    private function apiRules(string $prefix): array
    {
        return [
            "{$prefix}.openapi" => ['sometimes', 'filled', 'string', 'max:500', 'regex:' . self::OPENAPI_PATH],
            "{$prefix}.base_path" => ['sometimes', 'filled', 'string', 'max:200', 'starts_with:/'],
            "{$prefix}.test_keys" => ['sometimes', 'array', 'max:5'],
            "{$prefix}.test_keys.*" => ['array'],
            "{$prefix}.test_keys.*.label" => ['required', 'string', 'max:40', 'distinct', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strtolower(trim($value)) === 'none') {
                    $fail('must not be none');
                }
            }],
            "{$prefix}.test_keys.*.command" => ["required_without:{$prefix}.test_keys.*.value", "prohibits:{$prefix}.test_keys.*.value", 'string', 'max:2000'],
            "{$prefix}.test_keys.*.value" => ['string', 'min:4', 'max:4096', 'regex:/^[\x21-\x7E]+$/D'],
            "{$prefix}.test_keys.*.in" => ['required', Rule::in(['query', 'header', 'bearer', 'basic'])],
            "{$prefix}.test_keys.*.name" => ["required_if:{$prefix}.test_keys.*.in,query,header", 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/D'],
        ];
    }

    /** The mount path must be strictly inside one of the places that hold data. */
    private function mountPathRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! DatasetConfig::isAllowedMountPath($value)) {
                $fail('The mount path must be a folder inside /workspace, /data, /mnt or /srv (never one of them itself), with plain folder names that do not start with a dot, no trailing slash and at most 200 characters, for example /data/geo.');
            }
        };
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(string $file): array
    {
        return match ($file) {
            'config.yml' => [
                'version' => ['required', 'integer', 'in:1'],
                'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
                'ci' => ['sometimes', Rule::in(['github_actions', 'drone', 'none'])],
                'destroy_after_hours' => ['sometimes', 'integer', 'min:1'],
                'walkthrough' => ['sometimes', 'array'],
                'walkthrough.public_site_url' => ['sometimes', 'nullable', 'url', 'max:255'],
                'pull_requests' => ['sometimes', 'array'],
                'pull_requests.large_change_lines' => ['sometimes', 'integer', 'min:1'],
                'co_owner_gate' => ['sometimes', 'array'],
                'co_owner_gate.mode' => ['sometimes', Rule::in(['off', 'enforce'])],
                'mac' => ['sometimes', 'array'],
                'mac.setup' => ['sometimes', 'filled', 'string', 'max:2000'],
                'data' => ['sometimes', 'array'],
                'data.name' => ['required_with:data', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _-]*$/D'],
                'data.mount_path' => ['required_with:data', 'string', $this->mountPathRule()],
                'data.command' => ['exclude_without:data', 'required_without:data.prefix', 'prohibits:data.prefix,data.version_key', 'string', 'max:500'],
                'data.prefix' => ['exclude_without:data', 'required_without:data.command', 'prohibits:data.version_file,data.secrets', 'string', 'max:500', 'regex:' . self::OBJECT_KEY],
                'data.version_key' => ['required_with:data.prefix', 'string', 'max:500', 'regex:' . self::OBJECT_KEY],
                'data.version_file' => ['string', 'max:200', 'regex:' . self::RELATIVE_PATH],
                'data.secrets' => ['array', 'max:10'],
                'data.secrets.*' => ['required', 'string', 'distinct', 'regex:' . self::SECRET_NAME],
                'data.check_every_hours' => ['sometimes', 'integer', 'between:1,168'],
                'data.size_gb' => ['sometimes', 'integer', 'min:1'],
                'review' => ['sometimes', 'array'],
                'review.enabled' => ['sometimes', 'boolean'],
                'review.deep' => ['sometimes', 'array'],
                'review.deep.enabled' => ['sometimes', 'boolean'],
                'review.comment_style' => ['sometimes', Rule::in(['labels', 'plain'])],
                'review.exclude_paths' => ['sometimes', 'array', 'max:100'],
                'review.exclude_paths.*' => ['required', 'string', 'max:500', 'regex:' . self::PATH_GLOB],
                'review.approval' => ['sometimes', 'array'],
                'review.approval.mode' => ['required_with:review.approval', Rule::in(['off', 'shadow', 'enforce'])],
                'review.approval.allowed_paths' => ['sometimes', 'array', 'max:100'],
                'review.approval.allowed_paths.*' => ['required', 'string', 'max:500', 'regex:' . self::PATH_GLOB],
                'review.approval.blocked_paths' => ['sometimes', 'array', 'max:100'],
                'review.approval.blocked_paths.*' => ['required', 'string', 'max:500', 'regex:' . self::PATH_GLOB],
                'review.approval.required_checks' => ['sometimes', 'array', 'max:50'],
                'review.approval.required_checks.*' => ['required', 'string', 'max:255', 'distinct'],
                'review.approval.max_files' => ['sometimes', 'integer', 'between:1,100'],
                'review.approval.max_lines' => ['sometimes', 'integer', 'between:1,5000'],
                'review.approval.max_risk_score' => ['sometimes', 'integer', 'between:0,30'],
                'review.approval.min_confidence' => ['sometimes', 'integer', 'between:80,100'],
            ],
            'preview.yml' => [
                'port' => ['required', 'integer', 'min:1', 'max:65535'],
                'health_probe_path' => ['required', 'string', 'starts_with:/'],
                'cold_start' => ['sometimes', 'nullable', 'string'],
                'checkout_refresh' => ['sometimes', 'nullable', 'string'],
                'wake_timeout_seconds' => ['sometimes', 'integer', 'min:1'],
                'cold_start_timeout_seconds' => ['sometimes', 'integer', 'min:1'],
                'checkout_refresh_timeout_seconds' => ['sometimes', 'integer', 'min:1'],
                'health_probe_timeout_seconds' => ['sometimes', 'integer', 'min:1'],
                'apps' => ['sometimes', 'array', 'min:1', function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_array($value) && count(array_filter($value, fn (mixed $app): bool => is_array($app) && (bool) ($app['default'] ?? false))) > 1) {
                        $fail('at most one app can be the default');
                    }
                }],
                'apps.*' => ['array'],
                'apps.*.name' => ['required', 'string', 'max:20', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', 'distinct'],
                'apps.*.default' => ['sometimes', 'boolean'],
                'apps.*.port' => ['sometimes', 'integer', 'min:1', 'max:65535'],
                'apps.*.path' => ['sometimes', 'string', 'starts_with:/'],
                'api' => ['sometimes', 'array', 'missing_with:apps'],
                ...$this->apiRules('api'),
                'apps.*.api' => ['sometimes', 'array'],
                ...$this->apiRules('apps.*.api'),
            ],
            'risk-profile.yml' => [
                'version' => ['required', 'integer', 'in:2'],
                'concerns' => ['present', 'array', 'max:10'],
                'concerns.*' => ['required', 'array'],
                'concerns.*.name' => ['required', 'string', 'max:120', 'distinct'],
                'concerns.*.approval' => ['required', Rule::in(['always_human', 'when_tested'])],
                'concerns.*.description' => ['required', 'string', 'max:1000'],
            ],
            default => throw new \InvalidArgumentException("Unknown file {$file}"),
        };
    }
}
