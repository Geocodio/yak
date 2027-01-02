<?php

namespace App\Services\Automations\Steps;

use App\Channels\Contracts\CIBuildScanner;
use App\Channels\Drone\BuildScanner as DroneBuildScanner;
use App\Channels\GitHub\ActionsBuildScanner as GitHubActionsBuildScanner;
use App\DataTransferObjects\CIBuildFailure;
use App\DataTransferObjects\ExistingFixPrMatch;
use App\DataTransferObjects\PullRequestCandidate;
use App\Models\CiFailureClaim;
use App\Models\FlakyTestClaim;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\ExistingFixPrFinder;
use App\Services\ObservationRecorder;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Find and filter of the flaky-test built-in: the failures of the last two days on the default branch, grouped by
 * commit, minus what Yak already works on or a pull request already fixes. `yak:scan-ci` starts the work.
 *
 * @phpstan-type Test array{failure: CIBuildFailure, variants: Collection<int, CIBuildFailure>, occurrences: Collection<int, CIBuildFailure>, commit_sha: string}
 */
class FlakyTestStep implements CodeStep
{
    public const SOURCE = 'flaky-test';

    private bool $dryRun = false;

    /** @var (callable(string, string): void)|null */
    private $say = null;

    public function scannerFor(Repository $repository): ?CIBuildScanner
    {
        return match ($repository->settings()->ciSystem()) {
            'github_actions' => app(GitHubActionsBuildScanner::class),
            'drone' => app(DroneBuildScanner::class),
            default => null,
        };
    }

    public function name(): string
    {
        return 'flaky_tests';
    }

    public function label(): string
    {
        return 'Flaky tests from the CI logs';
    }

    public function defaults(): array
    {
        return ['window_hours' => (int) config('yak.ci_scan.max_failure_age_hours', 48)];
    }

    public function items(Repository $repository, array $settings, bool $isDryRun, Closure $say): array
    {
        $hours = max(1, (int) ($settings['window_hours'] ?? $this->defaults()['window_hours']));

        return array_values($this->groups($repository, $isDryRun, fn (string $level, string $message) => $say($message), $hours)
            ->map(fn (FlakyCommitGroup $group): WorkItem => $group->toItem())->all());
    }

    /**
     * The same finding as {@see items()}, with what the scan command needs to claim the tests and start the work.
     *
     * @param  (callable(string, string): void)|null  $say
     * @return Collection<int, FlakyCommitGroup>
     */
    public function groups(Repository $repository, bool $isDryRun = false, ?callable $say = null, ?int $maxAgeHours = null): Collection
    {
        $this->dryRun = $isDryRun;
        $this->say = $say;

        $scanner = $this->scannerFor($repository);

        if ($scanner === null) {
            return collect();
        }

        try {
            $maxAgeHours ??= (int) config('yak.ci_scan.max_failure_age_hours', 48);
            $failures = $scanner->getRecentFailures($repository, $maxAgeHours);
        } catch (\Throwable $e) {
            Log::warning("Failed to scan CI for {$repository->slug}", [
                'error' => $e->getMessage(),
            ]);
            $this->say('error', "Failed to scan {$repository->slug}: {$e->getMessage()}");

            return collect();
        }

        $grouped = $failures->groupBy(
            fn (CIBuildFailure $f): string => CIBuildFailure::normalizeTestName($f->testName),
        );

        $candidates = $this->qualifyingFailures($repository, $grouped);

        if ($candidates->isEmpty()) {
            return collect();
        }

        $claimed = FlakyTestClaim::liveClassesFor($repository->slug);
        $openPullRequests = app(ExistingFixPrFinder::class)->forRepository($repository);

        return $candidates->groupBy(fn (array $c): string => $c['commit_sha'])
            ->map(fn (Collection $group, string|int $commitSha): FlakyCommitGroup => new FlakyCommitGroup(
                $repository,
                (string) $commitSha,
                $this->filterAlreadyHandled($repository, $group, $claimed, $openPullRequests),
            ))
            ->map($this->withoutSettled(...))
            ->reject(fn (FlakyCommitGroup $group): bool => $group->tests->isEmpty())
            ->values();
    }

    /**
     * The group without the tests that Yak already looked at for this commit and found nothing to do. The scan window still
     * holds their failures, so the same work would start again with every scan. Another test that fails at the commit, or
     * the same one at a newer commit, is new work. A person who opens the thread again changes nothing here.
     */
    private function withoutSettled(FlakyCommitGroup $group): FlakyCommitGroup
    {
        $settled = FlakyTestClaim::query()
            ->where('repo', $group->repository->slug)
            ->whereNotNull('settled_at')
            ->whereHas('task', fn (Builder $task) => $task->where('external_id', $group->key()))
            ->pluck('id', 'test_class')
            ->all();

        foreach (array_keys($settled) as $testClass) {
            $this->say('info', "Skipping {$testClass}: Yak found nothing to do for it at commit {$group->commitSha}.");
        }

        return $group->without($settled);
    }

    private function say(string $level, string $message): void
    {
        if ($this->say !== null) {
            ($this->say)($level, $message);
        }
    }

    /**
     * Test failures that cleared the flaky threshold, each paired with the
     * most recent default-branch failure that qualified it.
     *
     * @param  Collection<string, Collection<int, CIBuildFailure>>  $grouped
     * @return Collection<int, array{failure: CIBuildFailure, variants: Collection<int, CIBuildFailure>, occurrences: Collection<int, CIBuildFailure>, commit_sha: string}>
     */
    private function qualifyingFailures(Repository $repository, Collection $grouped): Collection
    {
        $candidates = collect();

        foreach ($grouped as $testName => $occurrences) {
            /** @var Collection<int, CIBuildFailure> $occurrences */
            if ($testName === '') {
                continue;
            }

            if (! $this->meetsFlakyThreshold($repository, $occurrences)) {
                $commitCount = $occurrences->pluck('commitSha')->filter()->unique()->count();
                $this->say('info',
                    "Below flaky threshold: {$testName} ({$occurrences->count()} failure(s), {$commitCount} distinct commit(s))"
                );

                $this->observeDeclined(
                    source: self::SOURCE,
                    kind: 'flaky_test.below_threshold',
                    summary: "{$testName} failed {$occurrences->count()} time(s) but never on {$repository->default_branch}, so it is not treated as flaky.",
                    repo: $repository->slug,
                    subject: CIBuildFailure::normalizeTestClass((string) $testName),
                    referenceUrl: $occurrences->first()?->buildUrl ?: null,
                    metadata: [
                        'test_name' => $testName,
                        'failure_count' => $occurrences->count(),
                        'distinct_commits' => $commitCount,
                    ],
                );

                continue;
            }

            // Use the most recent default-branch failure as the canonical
            // representative — that's the failure that qualified the task.
            $canonical = $occurrences
                ->filter(fn (CIBuildFailure $f): bool => $f->branch === $repository->default_branch)
                ->sortByDesc('buildId')
                ->first();

            if ($canonical === null) {
                continue;
            }

            // Tasks are keyed on the commit, so a failure the CI provider
            // reported without one cannot be grouped. Record the drop rather
            // than letting the test disappear from the scan silently.
            if (($canonical->commitSha ?? '') === '') {
                $this->say('warn', "Skipping {$canonical->testName} — build {$canonical->buildId} reports no commit.");

                $this->observeDeclined(
                    source: self::SOURCE,
                    kind: 'flaky_test.no_commit',
                    summary: "{$canonical->testName} is failing on {$repository->default_branch}, but build {$canonical->buildId} reports no commit to group the fix under.",
                    repo: $repository->slug,
                    subject: $canonical->testClass(),
                    referenceUrl: $canonical->buildUrl,
                    metadata: [
                        'test_name' => $canonical->testName,
                        'build_id' => $canonical->buildId,
                    ],
                );

                continue;
            }

            $candidates->push([
                'failure' => $canonical,
                'occurrences' => $occurrences,
                'commit_sha' => (string) $canonical->commitSha,
            ]);
        }

        return $this->collapseByTestClass($candidates);
    }

    /**
     * Pest truncates test names to the terminal width, so one test can arrive
     * under several names within a single scan. Grouping is by name, so those
     * become separate candidates; collapsing by class merges them back into
     * one, keeping the newest build and the union of the occurrences.
     *
     * A class holds more than one test, so the collapsed candidate keeps a
     * `variants` list: one failure per distinct method, each with its own
     * output. Claims and pull-request matching key on the class, but the
     * agent needs every method's failure to fix them all.
     *
     * @param  Collection<int, array{failure: CIBuildFailure, occurrences: Collection<int, CIBuildFailure>, commit_sha: string}>  $candidates
     * @return Collection<int, array{failure: CIBuildFailure, variants: Collection<int, CIBuildFailure>, occurrences: Collection<int, CIBuildFailure>, commit_sha: string}>
     */
    private function collapseByTestClass(Collection $candidates): Collection
    {
        return $candidates
            ->groupBy(fn (array $c): string => $c['failure']->testClass())
            ->map(function (Collection $group): array {
                /** @var Collection<int, array{failure: CIBuildFailure, occurrences: Collection<int, CIBuildFailure>, commit_sha: string}> $group */
                /** @var array{failure: CIBuildFailure, occurrences: Collection<int, CIBuildFailure>, commit_sha: string} $newest */
                $newest = $group->sortByDesc(fn (array $c): string => $c['failure']->buildId)->first();

                return [
                    'failure' => $newest['failure'],
                    'variants' => self::distinctMethods($group->map(
                        fn (array $c): CIBuildFailure => $c['failure'],
                    )->values()),
                    'occurrences' => $group->flatMap(fn (array $c): Collection => $c['occurrences'])->values(),
                    'commit_sha' => $newest['commit_sha'],
                ];
            })
            ->values();
    }

    /**
     * One failure per distinct test method, longest method name first.
     *
     * @param  Collection<int, CIBuildFailure>  $failures
     * @return Collection<int, CIBuildFailure>
     */
    private static function distinctMethods(Collection $failures): Collection
    {
        /** @var Collection<int, CIBuildFailure> $kept */
        $kept = collect();

        $ordered = $failures
            ->sortByDesc(fn (CIBuildFailure $f): int => strlen($f->testMethod()))
            ->values();

        foreach ($ordered as $failure) {
            $covered = $kept->contains(
                fn (CIBuildFailure $k): bool => self::covers($k, $failure),
            );

            if (! $covered) {
                $kept->push($failure);
            }
        }

        return $kept;
    }

    /**
     * Whether `$variant` and `$occurrence` are the same test. Two names match
     * when their methods are equal, or when the occurrence's name was cut
     * short at a point where the variant's name still agrees with it.
     */
    private static function covers(CIBuildFailure $variant, CIBuildFailure $occurrence): bool
    {
        $variantMethod = $variant->testMethod();
        $occurrenceMethod = $occurrence->testMethod();

        if ($variantMethod === $occurrenceMethod) {
            return true;
        }

        return $occurrence->testNameWasTruncated()
            && str_starts_with($variantMethod, $occurrenceMethod);
    }

    /**
     * Drop the tests Yak has already dealt with: one it is still working on,
     * and one a pull request already fixes.
     *
     * @param  Collection<int, array{failure: CIBuildFailure, variants: Collection<int, CIBuildFailure>, occurrences: Collection<int, CIBuildFailure>, commit_sha: string}>  $group
     * @param  array<string, FlakyTestClaim>  $claimed
     * @param  Collection<int, PullRequestCandidate>  $openPullRequests
     * @return Collection<int, array{failure: CIBuildFailure, variants: Collection<int, CIBuildFailure>, occurrences: Collection<int, CIBuildFailure>, commit_sha: string}>
     */
    private function filterAlreadyHandled(
        Repository $repository,
        Collection $group,
        array $claimed,
        Collection $openPullRequests,
    ): Collection {
        $finder = app(ExistingFixPrFinder::class);
        $ciFailureClaims = CiFailureClaim::liveFor($repository->slug)
            ->reject(fn (CiFailureClaim $claim): bool => $claim->isLiveOnlyByFixMergeSha());

        return $group->filter(function (array $candidate) use ($repository, $claimed, $openPullRequests, $finder, $ciFailureClaims): bool {
            $failure = $candidate['failure'];
            $testClass = $failure->testClass();

            if (isset($claimed[$testClass])) {
                $this->say('warn', "Skipping {$failure->testName} — already handled.");

                $claim = $claimed[$testClass];

                $this->observeDeclined(
                    source: self::SOURCE,
                    kind: 'flaky_test.already_claimed',
                    summary: "{$testClass} is still failing, but Yak is already on it.",
                    repo: $repository->slug,
                    subject: $testClass,
                    referenceUrl: $claim->skipped_pr_url ?: $failure->buildUrl,
                    task: $claim->task,
                    metadata: self::details($failure),
                );

                return false;
            }

            $ciFailureClaim = $ciFailureClaims->first(fn (CiFailureClaim $claim): bool => $claim->test_class === $testClass);

            if ($ciFailureClaim !== null) {
                $this->say('warn', "Skipping {$failure->testName} — a ci-failure task already covers it.");

                $this->observeDeclined(
                    source: self::SOURCE,
                    kind: 'flaky_test.ci_failure_in_flight',
                    summary: "{$testClass} is covered by a ci-failure fix, so the flaky scan stepped aside.",
                    repo: $repository->slug,
                    subject: $testClass,
                    referenceUrl: $ciFailureClaim->skipped_pr_url ?: $failure->buildUrl,
                    task: $ciFailureClaim->task,
                    metadata: self::details($failure),
                );

                return false;
            }

            $match = $finder->match($openPullRequests, $testClass, $failure->testClassWasTruncated());

            if ($match instanceof ExistingFixPrMatch) {
                $this->say('warn',
                    "Skipping {$failure->testName} — PR #{$match->pullRequest->number} already fixes it ({$match->reason})."
                );

                $this->recordExistingPrSkip($repository, $failure, $testClass, $match);

                return false;
            }

            return true;
        })->values();
    }

    /**
     * @return array<string, string>
     */
    private static function details(CIBuildFailure $failure): array
    {
        return array_filter([
            'test_name' => $failure->testName,
            'branch' => (string) $failure->branch,
            'commit_sha' => (string) $failure->commitSha,
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function observeDeclined(
        string $source,
        string $kind,
        string $summary,
        ?string $repo = null,
        ?string $subject = null,
        ?string $referenceUrl = null,
        ?YakTask $task = null,
        array $metadata = [],
    ): void {
        if ($this->dryRun) {
            return;
        }

        ObservationRecorder::declined(
            source: $source,
            kind: $kind,
            summary: $summary,
            repo: $repo,
            subject: $subject,
            referenceUrl: $referenceUrl,
            task: $task,
            metadata: $metadata,
        );
    }

    private function recordExistingPrSkip(
        Repository $repository,
        CIBuildFailure $failure,
        string $testClass,
        ExistingFixPrMatch $match,
    ): void {
        $state = $match->pullRequest->isMerged ? 'was merged' : 'is open';

        if (! $this->dryRun) {
            FlakyTestClaim::create([
                'repo' => $repository->slug,
                'test_class' => $testClass,
                'skipped_pr_url' => $match->pullRequest->url,
                'created_at' => now(),
            ]);
        }

        $this->observeDeclined(
            source: self::SOURCE,
            kind: 'flaky_test.existing_pr',
            summary: "{$testClass} is failing on {$repository->default_branch}, but PR #{$match->pullRequest->number} {$state} and {$match->reason}.",
            repo: $repository->slug,
            subject: $testClass,
            referenceUrl: $match->pullRequest->url,
            metadata: [
                'test_name' => $failure->testName,
                'pr_number' => $match->pullRequest->number,
                'pr_title' => $match->pullRequest->title,
                'pr_merged' => $match->pullRequest->isMerged,
                'match_reason' => $match->reason,
                'build_url' => $failure->buildUrl,
            ],
        );
    }

    /**
     * A test crosses the flaky threshold only when it has failed at least once
     * on the repo's default branch. Feature-branch failures are excluded so we
     * don't open fix PRs for one-off CI hiccups on someone's in-flight work.
     *
     * @param  Collection<int, CIBuildFailure>  $occurrences
     */
    private function meetsFlakyThreshold(Repository $repository, Collection $occurrences): bool
    {
        $defaultBranch = $repository->default_branch;

        return $occurrences->contains(
            fn (CIBuildFailure $f): bool => $f->branch === $defaultBranch,
        );
    }

    /**
     * One task-context entry per failing test method, each carrying only the
     * builds that ran that method. Counts are per method rather than per
     * class, so a class with two broken tests reports each one honestly. A
     * cut name that fits several methods counts for none of them.
     *
     * @param  Collection<int, Test>  $tests
     * @return list<array{test_name: string, test_class: string, failure_output: string, failure_count: int, build_urls: list<string>, distinct_commits: list<string>}>
     */
    public static function contextEntries(Collection $tests): array
    {
        $entries = [];

        foreach ($tests as $test) {
            foreach ($test['variants'] as $variant) {
                $occurrences = $test['occurrences']->filter(
                    fn (CIBuildFailure $o): bool => self::covers($variant, $o)
                        && $test['variants']->filter(fn (CIBuildFailure $v): bool => self::covers($v, $o))->count() === 1,
                );

                if ($occurrences->isEmpty()) {
                    $occurrences = collect([$variant]);
                }

                /** @var list<string> $buildUrls */
                $buildUrls = $occurrences->pluck('buildUrl')->unique()->values()->all();
                /** @var list<string> $distinctCommits */
                $distinctCommits = $occurrences->pluck('commitSha')->filter()->unique()->values()->all();

                $entries[] = [
                    'test_name' => $variant->testName,
                    'test_class' => $variant->testClass(),
                    'failure_output' => $variant->output,
                    'failure_count' => $occurrences->count(),
                    'build_urls' => $buildUrls,
                    'distinct_commits' => $distinctCommits,
                ];
            }
        }

        return $entries;
    }
}
