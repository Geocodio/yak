<?php

namespace App\DataTransferObjects;

/**
 * A Linear project as Yak needs it: what it is called, whether it is over, and whether everyone in Linear may see it.
 */
final readonly class LinearProjectSnapshot
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $url = null,
        public ?string $statusType = null,
        public bool $isPublic = true,
    ) {}

    /**
     * @param  array<string, mixed>  $node  A Linear `Project` node: id, name, url, status{type}, teams{nodes{visibility}}.
     */
    public static function fromGraphql(array $node): self
    {
        $visibilities = array_column($node['teams']['nodes'] ?? [], 'visibility');

        return new self(
            id: (string) $node['id'],
            name: mb_substr((string) $node['name'], 0, 120),
            url: $node['url'] ?? null,
            statusType: $node['status']['type'] ?? null,
            // A project of a private team too is closed to most people. One that Linear says nothing about counts as private.
            isPublic: $visibilities !== [] && array_diff($visibilities, ['public']) === [],
        );
    }

    /**
     * @param  array{id: string, name: string, url: string|null, statusType: string|null}  $stored
     */
    public static function fromArray(array $stored): self
    {
        return new self($stored['id'], $stored['name'], $stored['url'], $stored['statusType']);
    }

    /**
     * @return array{id: string, name: string, url: string|null, statusType: string|null}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'url' => $this->url, 'statusType' => $this->statusType];
    }

    public static function isOverStatus(?string $statusType): bool
    {
        return in_array($statusType, ['completed', 'canceled'], true);
    }

    /**
     * Whether Yak may make a project of it: it is not over, and everyone in the workspace can see it.
     */
    public function isUsable(): bool
    {
        return $this->isPublic && ! self::isOverStatus($this->statusType);
    }
}
