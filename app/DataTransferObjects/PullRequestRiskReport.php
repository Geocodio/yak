<?php

namespace App\DataTransferObjects;

use App\Enums\ConcernCheckFailure;

final readonly class PullRequestRiskReport
{
    /**
     * @param  'touched'|'clear'|'unsure'|'failed'|'too-large'|'no-concerns'  $status
     * @param  'high'|'medium'|'low'|null  $level  Null when the state carries no risk label.
     * @param  list<array{name: string, approval: string, evidence: string}>  $touched  The concerns the change touches, in the order the check found them.
     */
    public function __construct(
        public string $status,
        public ?string $level,
        public int $fileCount,
        public int $concernCount,
        public array $touched,
        public ?ConcernCheckFailure $failure = null,
    ) {}

    /** @param 'failed'|'too-large'|'no-concerns' $status */
    public static function withoutReport(string $status, int $fileCount, ?ConcernCheckFailure $failure = null): self
    {
        return new self($status, null, $fileCount, 0, [], $failure);
    }

    /**
     * @param  'touched'|'clear'|'unsure'  $status
     * @param  'high'|'medium'|'low'|null  $level
     * @param  list<array{name: string, approval: string, evidence: string}>  $touched
     */
    public static function judged(string $status, ?string $level, int $fileCount, int $concernCount, array $touched): self
    {
        return new self($status, $level, $fileCount, $concernCount, $touched);
    }
}
