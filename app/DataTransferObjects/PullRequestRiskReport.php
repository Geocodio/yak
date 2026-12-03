<?php

namespace App\DataTransferObjects;

final readonly class PullRequestRiskReport
{
    /**
     * @param  'profiled'|'no-profile'|'too-large'|'failed'  $status
     * @param  'critical'|'high'|'unknown'|'medium'|'low'|null  $level  The riskiest level present, null when no file is in an area.
     * @param  list<array{level: string, files: int, lines: int}>  $levels  Critical, high, unknown, medium, low, none; empty unless profiled.
     * @param  list<array{name: string, level: string, additions: int, deletions: int, files: list<string>}>  $attentionAreas  Critical, high and unknown areas, riskiest first, then by changed lines.
     */
    public function __construct(
        public string $status,
        public ?string $level,
        public int $fileCount,
        public array $levels,
        public array $attentionAreas,
    ) {}

    /** @param 'no-profile'|'too-large'|'failed' $status */
    public static function withoutReport(string $status, int $fileCount): self
    {
        return new self($status, null, $fileCount, [], []);
    }

    /**
     * @param  'critical'|'high'|'unknown'|'medium'|'low'|null  $level
     * @param  list<array{level: string, files: int, lines: int}>  $levels
     * @param  list<array{name: string, level: string, additions: int, deletions: int, files: list<string>}>  $attentionAreas
     */
    public static function profiled(?string $level, int $fileCount, array $levels, array $attentionAreas): self
    {
        return new self('profiled', $level, $fileCount, $levels, $attentionAreas);
    }

    /** @return list<string> */
    public function attentionFiles(): array
    {
        return array_values(array_unique(array_merge(...array_column($this->attentionAreas, 'files') ?: [[]])));
    }
}
