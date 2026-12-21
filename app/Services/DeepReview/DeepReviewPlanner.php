<?php

namespace App\Services\DeepReview;

use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\DeepReviewRequest;
use App\DataTransferObjects\ParsedReview;
use App\Models\Repository;
use App\Services\ConcernCheck;
use App\Services\ReviewApprovalPolicy;
use App\Support\ModelText;
use App\Support\PathMatcher;
use App\Support\ReviewWording;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Decides whether a deep review pass runs after the fast pass, why, whether the
 * change is critical, and which specialists run how many times. It posts and
 * stores nothing.
 */
class DeepReviewPlanner
{
    private const BINARY_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'pdf', 'zip', 'gz', 'tar', 'mp4', 'mov', 'mp3', 'wav'];

    /**
     * @param  list<string>  $changedFiles  The reviewed diff after path excludes
     * @param  array{lines_added: int, lines_removed: int, files_changed: int, code_lines?: int}  $diffStats  `code_lines` leaves out tests, docs and generated files
     * @param  array<int, array<string, mixed>>  $pullRequestFiles  GitHub pull request file arrays
     * @param  array{touched_concerns: list<array{name: string, evidence: string}>, change_kind: ?string, is_uncertain: bool, failure: ?string}|null  $classification  The approval policy's classification, when it made one
     * @param  array<string, mixed>|null  $pullRequest  The live pull request, used to fill file patches GitHub left out
     */
    public function plan(Repository $repository, ParsedReview $fastReview, string $agentOutput, array $changedFiles, array $diffStats, array $pullRequestFiles, ?array $classification, ?array $pullRequest = null): DeepReviewPlan
    {
        if (! $repository->settings()->deepReviewEnabled()) {
            return DeepReviewPlan::none('repository_off');
        }

        $settings = app(DeepReviewSettings::class)->resolve($repository);
        $reasons = [];
        $excludes = $repository->settings()->reviewPathExcludes() ?? (array) config('yak.pr_review.default_path_excludes', []);
        foreach ($fastReview->findings as $finding) {
            if ($finding->severity === 'must_fix' && ! PathMatcher::matches($finding->file, $excludes)) {
                $reasons[] = ['code' => 'must_fix', 'text' => 'the first review found a problem that blocks the merge'];
                break;
            }
        }

        $request = DeepReviewRequest::fromAgentOutput($agentOutput);
        if ($request->requested) {
            $reasons[] = ['code' => 'fast_pass_asked', 'text' => 'the first review asked for a closer look'];
        }

        $lines = $diffStats['code_lines'] ?? $diffStats['lines_added'] + $diffStats['lines_removed'];
        if ($lines >= $settings['large_change_lines']) {
            $reasons[] = ['code' => 'large_change', 'text' => "the change is large ({$lines} lines of code)"];
        }

        [$riskReasons, $isCritical] = $settings['risk_trigger'] ? $this->riskReasons($repository, $changedFiles, $pullRequestFiles, $classification, $pullRequest) : [[], false];
        $reasons = [...$reasons, ...$riskReasons];

        if ($reasons === []) {
            return DeepReviewPlan::none('no_trigger', $lines);
        }

        [$specialists, $optionalSpecialists] = $this->specialists($changedFiles, $isCritical, $settings['specialists'], self::linesByFile($pullRequestFiles));

        return new DeepReviewPlan(true, $reasons, $isCritical, $specialists, $optionalSpecialists, $request->requested ? $request->reason : '', '', $lines);
    }

    /**
     * @param  list<string>  $changedFiles
     * @param  array<int, array<string, mixed>>  $pullRequestFiles
     * @param  array{touched_concerns: list<array{name: string, evidence: string}>, change_kind: ?string, is_uncertain: bool, failure: ?string}|null  $classification
     * @param  array<string, mixed>|null  $pullRequest
     * @return array{0: list<array{code: string, text: string}>, 1: bool}
     */
    private function riskReasons(Repository $repository, array $changedFiles, array $pullRequestFiles, ?array $classification, ?array $pullRequest): array
    {
        $unclassified = ['code' => 'risk_unclassified', 'text' => 'Yak could not tell how risky the change is'];
        $concerns = $repository->settings()->concerns();

        if ($concerns === null) {
            return [[], false];
        }

        if ($classification === null || $classification['failure'] !== null) {
            $files = array_values(array_filter($pullRequestFiles, fn (array $file): bool => in_array($file['filename'] ?? null, $changedFiles, true)));
            if ($pullRequest !== null) {
                $files = array_values(app(ReviewApprovalPolicy::class)->withMissingPatches($repository, $pullRequest, $files));
            }
            $patchedFiles = array_map($this->withRenamePatch(...), $files);
            $hasPatchedRename = $patchedFiles !== $files;
            $files = $patchedFiles;
            $textFiles = array_values(array_filter($files, fn (array $file): bool => ! $this->isWithoutTextPatch($file)));

            // A binary file or a file with no hunks has nothing to classify. When it was the only
            // reason the classification failed, the files left decide.
            if ($classification !== null && ! $hasPatchedRename && count($textFiles) === count($files)) {
                return $this->riskFromClassification($concerns, $classification, $unclassified);
            }
            if ($textFiles === [] && $files !== []) {
                return [[], false];
            }
            $files = $textFiles;
            $result = app(ConcernCheck::class)->check($concerns, $files);
            $classification = ['touched_concerns' => $result->touchedConcerns, 'change_kind' => $result->changeKind,
                'is_uncertain' => $result->isUncertain, 'failure' => $result->failure];
        }

        return $this->riskFromClassification($concerns, $classification, $unclassified);
    }

    /**
     * @param  list<array{name: string, approval: string, description: string}>  $concerns
     * @param  array{touched_concerns: list<array{name: string, evidence: string}>, change_kind: ?string, is_uncertain: bool, failure: ?string}  $classification
     * @param  array{code: string, text: string}  $unclassified
     * @return array{0: list<array{code: string, text: string}>, 1: bool}
     */
    private function riskFromClassification(array $concerns, array $classification, array $unclassified): array
    {
        if ($classification['failure'] !== null || $classification['is_uncertain'] || $classification['change_kind'] === null) {
            return [[$unclassified], false];
        }
        if ($classification['change_kind'] === 'no_runtime_change' || $classification['touched_concerns'] === []) {
            return [[], false];
        }

        $approvals = array_column($concerns, 'approval', 'name');
        $names = array_column($classification['touched_concerns'], 'name');
        $isCritical = false;
        foreach ($names as $name) {
            $isCritical = $isCritical || ($approvals[$name] ?? 'always_human') === 'always_human';
        }

        return [[$this->touchesReason($names)], $isCritical];
    }

    /**
     * One clause for every touched concern or area: up to five names, then "and N more".
     *
     * @param  list<string>  $names
     * @return array{code: string, text: string}
     */
    private function touchesReason(array $names): array
    {
        $quoted = array_map(fn (string $name): string => '"' . ModelText::plain($name) . '"', $names);
        $listed = count($quoted) > 5
            ? implode(', ', array_slice($quoted, 0, 5)) . ' and ' . (count($quoted) - 5) . ' more'
            : ReviewWording::joinNames($quoted);

        return ['code' => 'risk_area', 'text' => "the change touches {$listed}"];
    }

    /**
     * A pure rename has no patch but still moves code into a new path, which the classifier can judge.
     *
     * @param  array<string, mixed>  $file
     * @return array<string, mixed>
     */
    private function withRenamePatch(array $file): array
    {
        $isRename = ($file['status'] ?? null) === 'renamed' && is_string($file['previous_filename'] ?? null);
        $hasChanges = ((int) ($file['additions'] ?? 0)) + ((int) ($file['deletions'] ?? 0)) > 0;
        $isBinary = in_array(strtolower(pathinfo((string) ($file['filename'] ?? ''), PATHINFO_EXTENSION)), self::BINARY_EXTENSIONS, true);

        if (! $isRename || $hasChanges || $isBinary || is_string($file['patch'] ?? null)) {
            return $file;
        }

        $file['patch'] = "renamed from {$file['previous_filename']} with no content change";

        return $file;
    }

    /**
     * A binary file, or a file with no changed lines, has no text patch for the classifier to read.
     *
     * @param  array<string, mixed>  $file
     */
    private function isWithoutTextPatch(array $file): bool
    {
        if (is_string($file['patch'] ?? null)) {
            return false;
        }

        $isBinary = in_array(strtolower(pathinfo((string) ($file['filename'] ?? ''), PATHINFO_EXTENSION)), self::BINARY_EXTENSIONS, true);

        return $isBinary || ((int) ($file['additions'] ?? 0)) + ((int) ($file['deletions'] ?? 0)) === 0;
    }

    /**
     * @param  list<string>  $changedFiles
     * @param  array<string, array{model: string, runs: int, repeat_on_critical: bool, enabled: bool}>  $settings  the resolved values, see {@see DeepReviewSettings}
     * @param  array<string, int>  $lines  the changed lines of each file
     * @return array{0: list<array{name: string, model: string, runs: int, file_orders: list<list<string>>, is_split: bool}>, 1: list<array{name: string, model: string}>}
     */
    private function specialists(array $changedFiles, bool $isCritical, array $settings, array $lines): array
    {
        $required = [];
        $optional = [];
        foreach ((array) config('yak.pr_review.deep.specialists') as $name => $definition) {
            $name = (string) $name;
            $setting = $settings[$name];

            if (! $setting['enabled']) {
                continue;
            }

            $model = $setting['model'];
            $hasMatchingPath = false;
            foreach ($changedFiles as $file) {
                $hasMatchingPath = $hasMatchingPath || PathMatcher::matches($file, (array) ($definition['paths'] ?? []));
            }

            if (! ($definition['always'] ?? false) && ! $hasMatchingPath) {
                $optional[] = ['name' => $name, 'model' => $model];

                continue;
            }

            $runs = max(
                1,
                $setting['runs'],
                $isCritical && $setting['repeat_on_critical'] ? (int) config('yak.pr_review.deep.repeat_runs') : 1,
            );
            $parts = $this->parts($this->filesFor($name, (array) ($definition['paths'] ?? []), $changedFiles), $lines);

            // Nobody reads a very large change in one go. Each run then reads one part in full, and one more run of
            // `logic` follows what the parts pass to each other.
            if (count($parts) > 1) {
                $orders = $name === 'logic' ? [...$parts, []] : $parts;
                $required[] = ['name' => $name, 'model' => $model, 'runs' => count($orders), 'file_orders' => $orders, 'is_split' => true];

                continue;
            }

            $required[] = ['name' => $name, 'model' => $model, 'runs' => $runs, 'file_orders' => $this->fileOrders($name, $changedFiles, $runs), 'is_split' => false];
        }

        return [$required, $optional];
    }

    /**
     * The files a specialist reads when the change is split: those its paths name, or else the code. Only `tests` reads
     * the tests as well.
     *
     * @param  array<int, string>  $paths
     * @param  list<string>  $files
     * @return list<string>
     */
    private function filesFor(string $name, array $paths, array $files): array
    {
        if ($name === 'tests') {
            return $files;
        }

        $ignored = (array) config('yak.pr_review.deep.large_change_ignore');
        $own = array_values(array_filter($files, fn (string $file): bool => $paths === [] ? ! PathMatcher::matches($file, $ignored) : PathMatcher::matches($file, $paths)));

        return $own === [] ? $files : $own;
    }

    /**
     * Splits the files into parts of about `part_lines` changed lines and at most `part_files` files. The files keep
     * their order, so a part holds files of the same folders. Past `max_parts` the parts grow instead.
     *
     * @param  list<string>  $files
     * @param  array<string, int>  $lines
     * @return list<list<string>>
     */
    private function parts(array $files, array $lines): array
    {
        $settings = (array) config('yak.pr_review.deep');
        $weights = array_map(fn (string $file): int => $lines[$file] ?? 0, $files);
        $count = (int) min($settings['max_parts'], max(1, ceil(array_sum($weights) / $settings['part_lines']), ceil(count($files) / $settings['part_files'])));
        $lineShare = max(1, array_sum($weights) / $count);
        $fileShare = max(1, count($files) / $count);
        $parts = [];
        $position = 0.0;

        // A file counts for its lines and for itself, so neither many small files nor a few long ones fill a part alone.
        foreach ($files as $index => $file) {
            $parts[min($count - 1, (int) $position)][] = $file;
            $position += ($weights[$index] / $lineShare + 1 / $fileShare) / 2;
        }

        return array_values($parts);
    }

    /**
     * @param  array<int, array<string, mixed>>  $pullRequestFiles
     * @return array<string, int>
     */
    private static function linesByFile(array $pullRequestFiles): array
    {
        $lines = [];

        foreach ($pullRequestFiles as $file) {
            $lines[(string) ($file['filename'] ?? '')] = (int) ($file['additions'] ?? 0) + (int) ($file['deletions'] ?? 0);
        }

        return $lines;
    }

    /**
     * @param  list<string>  $files
     * @return list<list<string>>
     */
    private function fileOrders(string $name, array $files, int $runs): array
    {
        $orders = [];
        for ($run = 1; $run <= $runs; $run++) {
            $orders[] = match (true) {
                $run === 1 => $files,
                $run === 2 => array_reverse($files),
                default => array_values((new Randomizer(new Mt19937(crc32($name . $run))))->shuffleArray($files)),
            };
        }

        return $orders;
    }
}
