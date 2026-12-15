<?php

namespace App\Services;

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

    private const PATH_GLOB = '#^[A-Za-z0-9_./*?\-]+$#';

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
            'apps' => ['*' => ['name' => [], 'default' => [], 'port' => [], 'path' => []]],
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

        $validator = Validator::make($data, $this->rules($file), $file === 'risk-profile.yml' ? [
            'version.required' => 'The version must be 2.',
            'version.in' => 'The version must be 2.',
        ] : []);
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

    private const SYSTEM_FOLDERS = ['bin', 'boot', 'dev', 'etc', 'home', 'lib', 'lib32', 'lib64', 'libx32', 'proc', 'root', 'run', 'sbin', 'sys', 'tmp', 'usr', 'var'];

    /** The mount path must not cover the checkout, the results folder or a system folder. */
    private function mountPathRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            if (str_ends_with($value, '/') && $value !== '/') {
                $fail('The mount path must not end in a slash.');

                return;
            }

            foreach (['/', '/workspace', '/results'] as $reserved) {
                if ($value === $reserved || ($value !== '/' && str_starts_with($reserved . '/', $value . '/'))) {
                    $fail('The mount path must not be /, /workspace, /results or a folder that holds one of them.');

                    return;
                }
            }

            if (in_array(explode('/', $value)[1] ?? '', self::SYSTEM_FOLDERS, true)) {
                $fail('The mount path must not start in a system folder (' . implode(', ', self::SYSTEM_FOLDERS) . ').');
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
                'data' => ['sometimes', 'array'],
                'data.name' => ['required_with:data', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9 _-]*$/D'],
                'data.mount_path' => ['required_with:data', 'string', 'max:200', 'regex:#^/(?!.*\.\.)(?!.*//)(?!.*/\.(/|$))[A-Za-z0-9_./-]+$#D', $this->mountPathRule()],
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
