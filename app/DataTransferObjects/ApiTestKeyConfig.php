<?php

namespace App\DataTransferObjects;

final readonly class ApiTestKeyConfig
{
    /**
     * A key has either a command that prints it in the sandbox, or a fixed value such as a key the app's seeders make.
     *
     * @param  string  $placement  one of `query`, `header`, `bearer`, `basic`
     */
    public function __construct(
        public string $label,
        public ?string $command,
        public string $placement,
        public ?string $name,
        #[\SensitiveParameter] public ?string $value = null,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            label: (string) $data['label'],
            command: isset($data['command']) ? (string) $data['command'] : null,
            placement: (string) $data['in'],
            name: isset($data['name']) ? (string) $data['name'] : null,
            value: isset($data['value']) ? (string) $data['value'] : null,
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
            'value' => $this->value,
        ], fn (?string $value): bool => $value !== null);
    }
}
