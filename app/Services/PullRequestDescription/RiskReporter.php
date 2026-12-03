<?php

namespace App\Services\PullRequestDescription;

use App\DataTransferObjects\PullRequestRiskReport;
use App\Http\Resources\RiskProfilePageData;
use App\Models\Repository;
use App\Services\RiskProfileMatcher;
use App\Services\RiskProfileVerdict;
use App\Support\CodeOwners;
use Throwable;

/** Maps a pull request's files onto the repository's risk profile. */
class RiskReporter
{
    private const MAX_FILES = 200;

    private const UNLIMITED_LISTING = PHP_INT_MAX;

    public function __construct(private RiskProfileVerdict $verdict) {}

    /**
     * @param  list<array<string, mixed>>  $files  Files as GitHub lists them.
     */
    public function report(Repository $repository, array $files): PullRequestRiskReport
    {
        $fileCount = count($files);

        if ($fileCount > self::MAX_FILES) {
            return PullRequestRiskReport::withoutReport('too-large', $fileCount);
        }

        try {
            $settings = $repository->settings();
            $profile = RiskProfilePageData::effectiveProfile($repository, $settings);

            if ($profile === null) {
                return PullRequestRiskReport::withoutReport('no-profile', $fileCount);
            }

            $sha = $settings->snapshot->commitSha;
            $codeOwners = $sha === null ? CodeOwners::empty() : RiskProfilePageData::codeOwners($repository, $sha);
            $verdict = $this->verdict->evaluate($files, array_values((array) ($profile['areas'] ?? [])), $codeOwners, self::UNLIMITED_LISTING, '');

            return $this->summarize($files, $verdict['files']);
        } catch (Throwable $exception) {
            report($exception);

            return PullRequestRiskReport::withoutReport('failed', $fileCount);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $files
     * @param  list<array{path: string, area: array{name: string, risk: string}|null, isFloor: bool, isUnchecked: bool}>  $classified
     */
    private function summarize(array $files, array $classified): PullRequestRiskReport
    {
        $lines = [];
        foreach ($files as $file) {
            $lines[(string) ($file['filename'] ?? '')] = [(int) ($file['additions'] ?? 0), (int) ($file['deletions'] ?? 0)];
        }

        $levels = array_fill_keys([...RiskProfileMatcher::RISK_ORDER, 'none'], ['files' => 0, 'lines' => 0]);
        $areas = [];

        foreach ($classified as $file) {
            [$additions, $deletions] = $lines[$file['path']] ?? [0, 0];
            [$name, $level] = match (true) {
                $file['isFloor'] => ['Protected files', 'high'],
                $file['isUnchecked'] => ['Could not classify', 'high'],
                $file['area'] !== null => [$file['area']['name'], $file['area']['risk']],
                default => [null, 'none'],
            };

            $levels[$level] = [
                'files' => $levels[$level]['files'] + 1,
                'lines' => $levels[$level]['lines'] + $additions + $deletions,
            ];

            if ($name !== null && in_array($level, RiskProfileMatcher::HELD_RISKS, true)) {
                $areas[$name] ??= ['name' => $name, 'level' => $level, 'additions' => 0, 'deletions' => 0, 'files' => []];
                $areas[$name]['additions'] += $additions;
                $areas[$name]['deletions'] += $deletions;
                $areas[$name]['files'][] = $file['path'];
            }
        }

        $rank = array_flip(RiskProfileMatcher::RISK_ORDER);
        $attentionAreas = array_values($areas);
        usort($attentionAreas, fn (array $a, array $b): int => [$rank[$a['level']], $b['additions'] + $b['deletions']] <=> [$rank[$b['level']], $a['additions'] + $a['deletions']]);

        $present = array_values(array_filter(RiskProfileMatcher::RISK_ORDER, fn (string $level): bool => $levels[$level]['files'] > 0));
        $levelList = [];
        foreach ($levels as $level => $counts) {
            $levelList[] = ['level' => $level, ...$counts];
        }

        return PullRequestRiskReport::profiled($present[0] ?? null, count($files), $levelList, $attentionAreas);
    }
}
