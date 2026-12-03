<?php

namespace App\Services;

use App\DataTransferObjects\ParsedPriorFinding;

class PriorFindingsRollup
{
    /**
     * @param  array<int, ParsedPriorFinding>  $priorFindings
     */
    public function render(array $priorFindings, int $newFindingsCount = 0): string
    {
        if ($priorFindings === []) {
            return '';
        }

        $counts = $this->counts($priorFindings);

        $total = array_sum($counts);
        if ($total > 0 && $counts[ParsedPriorFinding::STATUS_FIXED] === $total && $newFindingsCount === 0) {
            return '**Status of prior findings:** All prior concerns addressed.';
        }

        $labels = [
            ParsedPriorFinding::STATUS_FIXED => 'fixed',
            ParsedPriorFinding::STATUS_STILL_OUTSTANDING => 'still outstanding',
            ParsedPriorFinding::STATUS_UNTOUCHED => 'untouched',
            ParsedPriorFinding::STATUS_WITHDRAWN => 'withdrawn',
        ];

        $parts = [];
        foreach ($labels as $status => $label) {
            if ($counts[$status] > 0) {
                $parts[] = "{$counts[$status]} {$label}";
            }
        }

        return '**Status of prior findings:** ' . implode(', ', $parts) . '. See thread replies for detail.';
    }

    /**
     * The earlier findings in short words for the verdict card: `2 findings fixed, 1 still open`,
     * from the same counts as the rollup line. Null when the review judged no earlier findings.
     *
     * @param  array<int, ParsedPriorFinding>  $priorFindings
     */
    public function detail(array $priorFindings): ?string
    {
        $labels = [
            ParsedPriorFinding::STATUS_FIXED => 'fixed',
            ParsedPriorFinding::STATUS_STILL_OUTSTANDING => 'still open',
            ParsedPriorFinding::STATUS_UNTOUCHED => 'untouched',
            ParsedPriorFinding::STATUS_WITHDRAWN => 'withdrawn',
        ];

        $parts = [];
        foreach ($this->counts($priorFindings) as $status => $count) {
            if ($count > 0) {
                // Only the first part carries the noun: "2 findings fixed, 1 still open".
                $parts[] = ($parts === [] ? ($count === 1 ? '1 finding' : "{$count} findings") : (string) $count) . ' ' . $labels[$status];
            }
        }

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * @param  array<int, ParsedPriorFinding>  $priorFindings
     * @return array<string, int> the number of findings per status, in the order of the rollup line
     */
    private function counts(array $priorFindings): array
    {
        $counts = [
            ParsedPriorFinding::STATUS_FIXED => 0,
            ParsedPriorFinding::STATUS_STILL_OUTSTANDING => 0,
            ParsedPriorFinding::STATUS_UNTOUCHED => 0,
            ParsedPriorFinding::STATUS_WITHDRAWN => 0,
        ];

        foreach ($priorFindings as $finding) {
            $counts[$finding->status]++;
        }

        return $counts;
    }
}
