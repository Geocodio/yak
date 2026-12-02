<?php

namespace App\DataTransferObjects;

final readonly class DeepReviewPlan
{
    /**
     * @param  list<array{code: string, text: string}>  $reasons
     * @param  list<array{name: string, model: string, runs: int, file_orders: list<list<string>>}>  $specialists
     * @param  list<array{name: string, model: string}>  $optionalSpecialists
     */
    public function __construct(
        public bool $shouldRun,
        public array $reasons,
        public bool $isCritical,
        public array $specialists,
        public array $optionalSpecialists,
    ) {}

    public static function none(): self
    {
        return new self(false, [], false, [], []);
    }

    /**
     * @return array{should_run: bool, reasons: list<array{code: string, text: string}>, is_critical: bool, specialists: list<array{name: string, model: string, runs: int, file_orders: list<list<string>>}>, optional_specialists: list<array{name: string, model: string}>}
     */
    public function toArray(): array
    {
        return [
            'should_run' => $this->shouldRun,
            'reasons' => $this->reasons,
            'is_critical' => $this->isCritical,
            'specialists' => $this->specialists,
            'optional_specialists' => $this->optionalSpecialists,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (bool) ($data['should_run'] ?? false),
            $data['reasons'] ?? [],
            (bool) ($data['is_critical'] ?? false),
            $data['specialists'] ?? [],
            $data['optional_specialists'] ?? [],
        );
    }

    public function reasonSentence(): string
    {
        return implode('; ', array_column($this->reasons, 'text'));
    }
}
