<?php

namespace App\DataTransferObjects;

final readonly class ApiTestKeyConfig
{
    /** @param  string  $placement one of `query`, `header`, `bearer` */
    public function __construct(
        public string $label,
        public string $command,
        public string $placement,
        public ?string $name,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            label: (string) $data['label'],
            command: (string) $data['command'],
            placement: (string) $data['in'],
            name: isset($data['name']) ? (string) $data['name'] : null,
        );
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return array_filter([
            'label' => $this->label,
            'command' => $this->command,
            'in' => $this->placement,
            'name' => $this->name,
        ], fn (?string $value): bool => $value !== null);
    }
}
