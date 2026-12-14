<?php

namespace App\Services\Datasets;

use App\Models\Repository;
use App\Services\RepositoryConfig;

/**
 * The validated `data:` section of a repository's `.yak/config.yml`.
 *
 * The parser has already checked every field, so values are safe to place in
 * object keys and mount paths.
 */
final readonly class DatasetConfig
{
    /**
     * @param  list<string>  $secrets
     */
    public function __construct(
        public string $name,
        public string $mountPath,
        public ?string $command,
        public ?string $prefix,
        public ?string $versionKey,
        public ?string $versionFile,
        public array $secrets,
        public int $checkEveryHours,
        public ?int $sizeGb,
    ) {}

    public function isCommand(): bool
    {
        return $this->command !== null;
    }

    /**
     * The names the dataset logs in with: the command's secrets, or the S3 store.
     *
     * @return list<string>
     */
    public function loginNames(): array
    {
        return $this->isCommand() ? $this->secrets : ["S3 store ({$this->prefix})"];
    }

    public static function fromRepository(Repository $repository): ?self
    {
        $data = app(RepositoryConfig::class)->snapshot($repository)->data('config.yml');

        if (! is_array($data) || ! is_array($data['data'] ?? null)) {
            return null;
        }

        return self::fromArray($data['data']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: (string) $data['name'],
            mountPath: (string) $data['mount_path'],
            command: isset($data['command']) ? (string) $data['command'] : null,
            prefix: isset($data['prefix']) ? (string) $data['prefix'] : null,
            versionKey: isset($data['version_key']) ? (string) $data['version_key'] : null,
            versionFile: isset($data['version_file']) ? (string) $data['version_file'] : null,
            secrets: array_values(array_map('strval', $data['secrets'] ?? [])),
            checkEveryHours: (int) ($data['check_every_hours'] ?? 24),
            sizeGb: isset($data['size_gb']) ? (int) $data['size_gb'] : null,
        );
    }
}
