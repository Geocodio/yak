<?php

namespace App\Console\Commands;

use App\DataTransferObjects\CIBuildFailure;
use App\Enums\BuiltInAutomation;
use App\Enums\TaskMode;
use App\Models\FlakyTestClaim;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\BuiltInStarter;
use App\Services\Automations\Steps\FlakyCommitGroup;
use App\Services\Automations\Steps\FlakyTestStep;
use App\Services\ObservationRecorder;
use App\Services\ResponsiblePersonResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

#[Signature('yak:scan-ci {--repo=} {--dry-run : Report detected failures without creating tasks or dispatching jobs}')]
#[Description('Scan CI logs for flaky tests and create fix tasks')]
class ScanCiCommand extends Command
{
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
        $step = app(FlakyTestStep::class);

        if (! $step->scannerFor($repository)) {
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

        $say = fn (string $level, string $message) => match ($level) {
            'error' => $this->components->error($message),
            'warn' => $this->components->warn($message),
            default => $this->components->info($message),
        };

        $tasksCreated = 0;

        // One task per commit, not per test: a single breakage usually fails
        // several tests at once, and one task per test means several agents
        // opening near-identical pull requests for the same root cause.
        foreach ($step->groups($repository, $this->dryRun, $say) as $group) {
            if ($this->dryRun) {
                $names = $group->tests
                    ->flatMap(fn (array $t): Collection => $t['variants'])
                    ->map(fn (CIBuildFailure $f): string => $f->testName)
                    ->implode(', ');
                $this->components->info("Would create task for commit {$group->commitSha}: {$names}");
                $tasksCreated++;

                continue;
            }

            if ($this->createTaskForCommit($repository, $group)) {
                $tasksCreated++;
            }
        }

        return $tasksCreated;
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

    private function createTaskForCommit(Repository $repository, FlakyCommitGroup $group): bool
    {
        $commitSha = $group->commitSha;
        $canonical = $group->canonical();

        $resolver = app(ResponsiblePersonResolver::class);

        try {
            // The tests are claimed in the transaction that creates the thread and its task. A pass that claimed
            // some of them since the snapshot was taken makes this one stop; the next scan finds what is left.
            $remaining = $group->without(FlakyTestClaim::liveClassesFor($repository->slug));

            if ($remaining->tests->isEmpty()) {
                return false;
            }

            $task = app(BuiltInStarter::class)->start(
                BuiltInAutomation::FlakyTests,
                $repository->slug,
                TaskMode::Fix,
                $remaining->title(),
                $remaining->key(),
                $remaining->facts(),
                $group->url(),
                $resolver->resolveUser(null, null, $repository->slug),
                $resolver->resolve(null, null, $repository->slug),
                claim: function (YakTask $task) use ($repository, $remaining): void {
                    if ($remaining->without(FlakyTestClaim::liveClassesFor($repository->slug))->tests->count() !== $remaining->tests->count()) {
                        throw new \RuntimeException('Another pass claimed these tests.');
                    }

                    foreach ($remaining->tests as $test) {
                        FlakyTestClaim::create([
                            'repo' => $repository->slug,
                            'test_class' => $test['failure']->testClass(),
                            'yak_task_id' => $task->id,
                            'created_at' => now(),
                        ]);
                    }
                },
            );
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

        if ($task === null) {
            return false;
        }

        $created = ['tests' => $remaining->tests, 'entry_count' => count($remaining->facts()['tests'])];
        $entryCount = $created['entry_count'];

        $testNames = $created['tests']
            ->map(fn (array $t): string => $t['failure']->testClass())
            ->unique()
            ->values()
            ->all();

        $this->observeActed(
            source: FlakyTestStep::SOURCE,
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

        $this->components->info("Created task #{$task->id} for " . implode(', ', $testNames));

        return true;
    }
}
