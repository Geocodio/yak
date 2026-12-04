<?php

namespace App\Services\PullRequestDescription;

use App\DataTransferObjects\PullRequestRiskReport;
use App\Models\Repository;
use App\Services\ConcernCheck;

/** Judges a pull request's files against the repository's concerns. */
class RiskReporter
{
    public const MAX_FILES = 200;

    public function __construct(private ConcernCheck $concernCheck) {}

    /**
     * @param  list<array<string, mixed>>  $files  Files as GitHub lists them.
     */
    public function report(Repository $repository, array $files): PullRequestRiskReport
    {
        $fileCount = count($files);
        $concerns = $repository->settings()->concerns();

        if ($concerns === null) {
            return PullRequestRiskReport::withoutReport('no-concerns', $fileCount);
        }

        if ($concerns === []) {
            return PullRequestRiskReport::judged('clear', 'low', $fileCount, 0, []);
        }

        if ($fileCount > self::MAX_FILES) {
            return PullRequestRiskReport::withoutReport('too-large', $fileCount);
        }

        $result = $this->concernCheck->check($concerns, $files);

        if ($result->failure !== null) {
            return PullRequestRiskReport::withoutReport('failed', $fileCount, $result->failureCode);
        }

        if ($result->isUncertain) {
            return PullRequestRiskReport::judged('unsure', 'high', $fileCount, count($concerns), []);
        }

        $approvals = array_column($concerns, 'approval', 'name');
        $touched = array_map(fn (array $concern): array => [
            'name' => $concern['name'],
            'approval' => $approvals[$concern['name']] ?? 'always_human',
            'evidence' => $concern['evidence'],
        ], $result->touchedConcerns);

        if ($touched === []) {
            return PullRequestRiskReport::judged('clear', 'low', $fileCount, count($concerns), []);
        }

        $isAlwaysHuman = in_array('always_human', array_column($touched, 'approval'), true);

        return PullRequestRiskReport::judged('touched', $isAlwaysHuman ? 'high' : 'medium', $fileCount, count($concerns), $touched);
    }
}
