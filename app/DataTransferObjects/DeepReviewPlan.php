<?php

namespace App\DataTransferObjects;

use App\Support\ReviewWording;

final readonly class DeepReviewPlan
{
    /**
     * @param  list<array{code: string, text: string}>  $reasons
     * @param  list<array{name: string, model: string, runs: int, file_orders: list<list<string>>, is_split?: bool}>  $specialists
     * @param  list<array{name: string, model: string}>  $optionalSpecialists
     * @param  string  $fastPassReason  the first review's own sentence on why it asked for a deeper look, already neutralized
     */
    public function __construct(
        public bool $shouldRun,
        public array $reasons,
        public bool $isCritical,
        public array $specialists,
        public array $optionalSpecialists,
        public string $fastPassReason = '',
        public string $skipReason = '',
        public int $changedLines = 0,
    ) {}

    /**
     * @param  string  $skipReason  repository_off or no_trigger; empty when the cause is not known
     * @param  int  $changedLines  the changed-line count the planner used, 0 when unknown
     */
    public static function none(string $skipReason = '', int $changedLines = 0): self
    {
        return new self(false, [], false, [], [], '', $skipReason, $changedLines);
    }

    /**
     * @return array{should_run: bool, reasons: list<array{code: string, text: string}>, is_critical: bool, specialists: list<array{name: string, model: string, runs: int, file_orders: list<list<string>>, is_split?: bool}>, optional_specialists: list<array{name: string, model: string}>, fast_pass_reason: string, skip_reason: string, changed_lines: int}
     */
    public function toArray(): array
    {
        return [
            'should_run' => $this->shouldRun,
            'reasons' => $this->reasons,
            'is_critical' => $this->isCritical,
            'specialists' => $this->specialists,
            'optional_specialists' => $this->optionalSpecialists,
            'fast_pass_reason' => $this->fastPassReason,
            'skip_reason' => $this->skipReason,
            'changed_lines' => $this->changedLines,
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
            (string) ($data['fast_pass_reason'] ?? ''),
            (string) ($data['skip_reason'] ?? ''),
            (int) ($data['changed_lines'] ?? 0),
        );
    }

    public function reasonSentence(): string
    {
        return ReviewWording::joinNames(array_column($this->reasons, 'text'));
    }
}
