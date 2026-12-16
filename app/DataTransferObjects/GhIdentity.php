<?php

namespace App\DataTransferObjects;

use App\Models\User;

/**
 * Whose GitHub identity a thread's `gh` carries: a person's own (`person`), Yak's app (`bot`), or read-only access
 * (`read`). A `read` identity keeps the person it was refused for, when there is one.
 */
final readonly class GhIdentity
{
    private function __construct(
        public string $kind,
        public ?User $person,
    ) {}

    public static function person(User $person): self
    {
        return new self('person', $person);
    }

    public static function bot(): self
    {
        return new self('bot', null);
    }

    public static function read(?User $person = null): self
    {
        return new self('read', $person);
    }

    /**
     * The value the freshness marker stores: `person:{id}`, `bot` or `read`.
     */
    public function key(): string
    {
        return $this->kind === 'person' ? 'person:' . $this->person?->id : $this->kind;
    }
}
