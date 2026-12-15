<?php

namespace App\Console\Commands;

use App\Channels\Contracts\CIBuildScanner;
use App\Channels\Drone\BuildScanner as DroneBuildScanner;
use App\Channels\GitHub\ActionsBuildScanner as GitHubActionsBuildScanner;
use App\DataTransferObjects\CIBuildFailure;
use App\DataTransferObjects\ExistingFixPrMatch;
use App\DataTransferObjects\PullRequestCandidate;
use App\Enums\BuiltInAutomation;
use App\Enums\TaskMode;
use App\Jobs\RunYakJob;
use App\Models\CiFailureClaim;
use App\Models\FlakyTestClaim;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\Automations\BuiltInAutomations;
use App\Services\ExistingFixPrFinder;
use App\Services\ObservationRecorder;
use App\Services\ResponsiblePersonResolver;
use App\Services\TaskLogger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

#[Signature('yak:scan-ci {--repo=} {--dry-run : Report detected failures without creating tasks or dispatching jobs}')]
#[Description('Scan CI logs for flaky tests and create fix tasks')]
class ScanCiCommand extends Command
{
    private const SOURCE = 'flaky-test';

    /**
     * A dry run reports what a real run would do and writes nothing, so
     * every observation, claim and task is suppressed while it is set.
     */
    private bool $dryRun = false;

    public function handle(): int
    {
        /** @var string|null $repoSlug */
        $repoSlug = $this->option('repo');
        $this->dryRun = (bool) $this->option('dry-run');

        $repositories = $repoSlug !== null
            ? Repository::where('slug', $repoSlug)->where('is_active', true)->get()
            : Repository::selectable()->where('is_active', true)->get();

        if ($repositories->isEmpty()) {
            $this->components->warn('No active repositories found.');

            return self::SUCCESS;
        }

        $tasksCreated = 0;

        foreach ($repositories as $repository) {
            $tasksCreated += $this->scanRepository($repository);
        }

        if ($this->dryRun) {
            $this->components->info("Dry run complete. Would have created {$tasksCreated} task(s).");
        } else {
            $this->components->info("Scan complete. Created {$tasksCreated} task(s).");
        }

        return self::SUCCESS;
    }

    private function scanRepository(Repository $repository): int
    {
        $scanner = $this->resolveScanner($repository);

        if (! $scanner) {
            $this->components->warn("No CI scanner available for {$repository->slug} (ci_system: {$repository->settings()->ciSystem()}).");

            return 0;
        }

        $builtIns = app(BuiltInAutomations::class);

        if (! $builtIns->allows(BuiltInAutomation::FlakyTests, $repository)) {
            $this->components->info("Skipping {$repository->slug}: flaky test fixes are turned off there.");

            if (! $this->dryRun) {
                $builtIns->recordStopped(BuiltInAutomation::FlakyTests, $repository, "A scan of {$repository->slug} was due");
            }

            return 0;
        }

        try {
            $maxAgeHours = (int) config('yak.ci_scan.max_failure_age_hours', 48);
            $failures = $scanner->getRecentFailures($repository, $maxAgeHours);
        } catch (\Throwable $e) {
            Log::warning("Failed to scan CI for {$repository->slug}", [
                'error' => $e->getMessage(),
            ]);
            $this->components->error("Failed to scan {$repository->slug}: {$e->getMessage()}");

            return 0;
        }

        // Only failures on the repo's default branch (main/master) qualify.
        // Failures on feature branches are the PR author's problem, not a flake —
        // chasing them spams the repo with fix PRs for one-off CI hiccups.
        $grouped = $failures->groupBy(
            fn (CIBuildFailure $f): string => CIBuildFailure::normalizeTestName($f->testName),
        );

        $candidates = $this->qualifyingFailures($repository, $grouped);

        if ($candidates->isEmpty()) {
            return 0;
        }

        $claimed = FlakyTestClaim::liveClassesFor($repository->slug);

        // The lookup is read-only, so a dry run makes it too: skipping it
        // would report tasks a real run would not create.
        $openPullRequests = app(ExistingFixPrFinder::class)->forRepository($repository);

        $tasksCreated = 0;

        // One task per commit, not per test: a single breakage usually fails
        // several tests at once, and one task per test means several agents
        // opening near-identical pull requests for the same root cause.
        foreach ($candidates->groupBy(fn (array $c): string => $c['commit_sha']) as $commitSha => $group) {
            /** @var Collection<int, array{failure: CIBuildFailure, variants: Collection<int, CIBuildFailure>, occurrences: Collection<int, CIBuildFailure>, commit_sha: string}> $group */
            $tests = $this->filterAlreadyHandled($repository, $group, $claimed, $openPullRequests);

            if ($tests->isEmpty()) {
                continue;
            }

            if ($this->dryRun) {
                $names = $tests
                    ->flatMap(fn (array $t): Collection => $t['variants'])
                    ->map(fn (CIBuildFailure $f): string => $f->testName)
                    ->implode(', ');
                $this->components->info("Would create task for commit {$commitSha}: {$names}");
                $tasksCreated++;

                continue;
            }

            if ($this->createTaskForCommit($repository, (string) $commitSha, $tests)) {
                $tasksCreated++;
            }
        }

        return $tasksCreated;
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
                $this->components->info(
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
                $this->components->warn("Skipping {$canonical->testName} — build {$canonical->buildId} reports no commit.");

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
                $this->components->warn("Skipping {$failure->testName} — already handled.");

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
                $this->components->warn("Skipping {$failure->testName} — a ci-failure task already covers it.");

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
                $this->components->warn(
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

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function observeActed(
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

        ObservationRecorder::acted(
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
     * One task-context entry per failing test method, each carrying only the
     * builds that ran that method. Counts are per method rather than per
     * class, so a class with two broken tests reports each one honestly.
     *
     * @param  Collection<int, array{failure: CIBuildFailure, variants: Collection<int, CIBuildFailure>, occurrences: Collection<int, CIBuildFailure>, commit_sha: string}>  $tests
     * @return list<array{test_name: string, test_class: string, failure_output: string, failure_count: int, build_urls: list<string>, distinct_commits: list<string>}>
     */
    private function contextEntries(Collection $tests): array
    {
        $entries = [];

        foreach ($tests as $test) {
            foreach ($test['variants'] as $variant) {
                $occurrences = $test['occurrences']->filter(
                    fn (CIBuildFailure $o): bool => self::covers($variant, $o),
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

    /**
     * @param  Collection<int, array{failure: CIBuildFailure, variants: Collection<int, CIBuildFailure>, occurrences: Collection<int, CIBuildFailure>, commit_sha: string}>  $tests
     */
    private function createTaskForCommit(Repository $repository, string $commitSha, Collection $tests): bool
    {
        /** @var array{failure: CIBuildFailure, variants: Collection<int, CIBuildFailure>, occurrences: Collection<int, CIBuildFailure>, commit_sha: string} $first */
        $first = $tests->first();
        $canonical = $first['failure'];

        try {
            $created = DB::transaction(function () use ($repository, $commitSha, $tests, $canonical): ?array {
                // Re-check inside the transaction: a concurrent pass may have
                // claimed these tests since the snapshot was taken.
                $stillLive = FlakyTestClaim::liveClassesFor($repository->slug);

                $remaining = $tests->reject(
                    fn (array $t): bool => isset($stillLive[$t['failure']->testClass()]),
                )->values();

                if ($remaining->isEmpty()) {
                    return null;
                }

                $entries = $this->contextEntries($remaining);

                $description = count($entries) === 1
                    ? "Fix flaky test: {$entries[0]['test_name']}"
                    : 'Fix ' . count($entries) . " tests failing at {$repository->default_branch} " . substr($commitSha, 0, 7);

                $task = YakTask::create([
                    'repo' => $repository->slug,
                    'external_id' => CIBuildFailure::commitExternalId($repository->slug, $commitSha),
                    'external_url' => $canonical->buildUrl,
                    'mode' => TaskMode::Fix,
                    'description' => $description,
                    'context' => json_encode([
                        'tests' => $entries,
                        'commit_sha' => $commitSha,
                        'build_url' => $canonical->buildUrl,
                        'build_id' => $canonical->buildId,
                    ]),
                    'source' => self::SOURCE,
                    'responsible_name' => app(ResponsiblePersonResolver::class)->resolve(null, null, $repository->slug),
                    'responsible_user_id' => app(ResponsiblePersonResolver::class)->resolveUser(null, null, $repository->slug)?->id,
                ]);

                foreach ($remaining as $test) {
                    FlakyTestClaim::create([
                        'repo' => $repository->slug,
                        'test_class' => $test['failure']->testClass(),
                        'yak_task_id' => $task->id,
                        'created_at' => now(),
                    ]);
                }

                return ['task' => $task, 'tests' => $remaining, 'entry_count' => count($entries)];
            });
        } catch (\Throwable $e) {
            // An overlapping scan pass losing a race must not abort the
            // remaining repositories.
            Log::warning('Failed to create flaky-test task', [
                'repo' => $repository->slug,
                'commit_sha' => $commitSha,
                'error' => $e->getMessage(),
            ]);
            $this->components->error("Failed to create task for commit {$commitSha}: {$e->getMessage()}");

            return false;
        }

        if ($created === null) {
            return false;
        }

        $task = $created['task'];
        $entryCount = $created['entry_count'];

        $testNames = $created['tests']
            ->map(fn (array $t): string => $t['failure']->testClass())
            ->unique()
            ->values()
            ->all();

        TaskLogger::info($task, 'Task created', ['source' => self::SOURCE, 'repo' => $repository->slug]);

        $this->observeActed(
            source: self::SOURCE,
            kind: 'flaky_test.task_created',
            summary: $entryCount === 1
                ? "{$canonical->testClass()} is failing on {$repository->default_branch}; opened task #{$task->id}."
                : "{$entryCount} tests are failing at one commit on {$repository->default_branch}; opened task #{$task->id} covering all of them.",
            repo: $repository->slug,
            subject: $canonical->testClass(),
            referenceUrl: $canonical->buildUrl,
            task: $task,
            metadata: [
                'commit_sha' => $commitSha,
                'test_classes' => $testNames,
            ],
        );

        app(AgentJobDispatcher::class)->dispatch($task, RunYakJob::class);

        $this->components->info("Created task #{$task->id} for " . implode(', ', $testNames));

        return true;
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

    private function resolveScanner(Repository $repository): ?CIBuildScanner
    {
        return match ($repository->settings()->ciSystem()) {
            'github_actions' => app(GitHubActionsBuildScanner::class),
            'drone' => app(DroneBuildScanner::class),
            default => null,
        };
    }
}
