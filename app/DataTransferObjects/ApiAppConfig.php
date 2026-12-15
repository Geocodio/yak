<?php

namespace App\DataTransferObjects;

final readonly class ApiAppConfig
{
    /** @param  list<ApiTestKeyConfig>  $testKeys */
    public function __construct(
        public ?string $openApiPath,
        public ?string $basePath,
        public array $testKeys,
    ) {}

    /**
     * An absent block is no API; an empty block (`api: {}`) is an API with every default.
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): ?self
    {
        if ($data === null) {
            return null;
        }

        return new self(
            openApiPath: isset($data['openapi']) ? (string) $data['openapi'] : null,
            basePath: isset($data['base_path']) ? (string) $data['base_path'] : null,
            testKeys: array_map(ApiTestKeyConfig::fromArray(...), array_values($data['test_keys'] ?? [])),
        );
    }

    public function testKey(string $label): ?ApiTestKeyConfig
    {
        foreach ($this->testKeys as $testKey) {
            if ($testKey->label === $label) {
                return $testKey;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'openapi' => $this->openApiPath,
            'base_path' => $this->basePath,
            'test_keys' => $this->testKeys === [] ? null : array_map(fn (ApiTestKeyConfig $testKey): array => $testKey->toArray(), $this->testKeys),
        ], fn (mixed $value): bool => $value !== null);
    }
}
