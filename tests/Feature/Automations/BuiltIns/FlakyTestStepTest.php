<?php

use App\Channels\Contracts\CIBuildScanner;
use App\Channels\Drone\BuildScanner as DroneBuildScanner;
use App\Channels\GitHub\ActionsBuildScanner as GitHubActionsBuildScanner;
use App\Channels\GitHub\AppService;
use App\DataTransferObjects\CIBuildFailure;
use App\Enums\AutomationRunState;
use App\Models\AutomationRun;
use App\Models\CiFailureClaim;
use App\Models\ClaudeAccount;
use App\Models\FlakyTestClaim;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Automations\Steps\FlakyTestStep;
use App\Services\Automations\Steps\StepPayload;
use App\Services\Automations\Steps\WorkItem;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/cases.php';

function builtInsAreaFailure(string $name, string $branch, ?string $sha, string $build): CIBuildFailure
{
    return new CIBuildFailure(testName: $name, output: "{$name} broke", buildUrl: "https://ci.test/{$build}", buildId: $build, branch: $branch, commitSha: $sha);
}

function builtInsAreaScanner(string $scannerClass, CIBuildFailure ...$failures): void
{
    $scanner = Mockery::mock(CIBuildScanner::class);
    $scanner->shouldReceive('getRecentFailures')->andReturn(collect($failures));
    app()->instance($scannerClass, $scanner);
}

function builtInsAreaRepository(string $ci = 'github_actions'): Repository
{
    return Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'ci_system' => $ci, 'default_branch' => 'main']);
}

/**
 * @return list<WorkItem>
 */
function builtInsAreaFlakyItems(Repository $repository, bool $isDryRun = false): array
{
    return app(FlakyTestStep::class)->items($repository, [], $isDryRun, fn () => null);
}

it('finds the flaky tests to fix and leaves out the ones that are handled', function (): void {
    builtInsAreaCases($this, [
        'finds the same work as the scan starts, writes nothing while finding, and shows each task as a run' => [function (): void {
            ClaudeAccount::factory()->system()->create(['is_default' => true]);
            Queue::fake();
            $repository = builtInsAreaRepository();
            FlakyTestClaim::create(['repo' => 'acme/api', 'test_class' => 'Tests\\Feature\\ClaimedTest', 'yak_task_id' => YakTask::factory()->pending()->create(['repo' => 'acme/api'])->id, 'created_at' => now()]);
            builtInsAreaScanner(GitHubActionsBuildScanner::class,
                builtInsAreaFailure('Tests\\Feature\\AlphaTest > it a', 'main', 'sha-1', '10'),
                builtInsAreaFailure('Tests\\Feature\\BetaTest > it b', 'main', 'sha-1', '11'),
                builtInsAreaFailure('Tests\\Feature\\GammaTest > it c', 'main', 'sha-2222222', '12'),
                builtInsAreaFailure('Tests\\Feature\\FeatureOnlyTest > it d', 'feature/x', 'sha-3', '13'),
                builtInsAreaFailure('Tests\\Feature\\ClaimedTest > it e', 'main', 'sha-4', '14'),
            );

            $items = builtInsAreaFlakyItems($repository);

            expect(array_map(fn (WorkItem $item): string => $item->title, $items))->toEqualCanonicalizing(['Fix 2 tests failing at main sha-1', 'Fix flaky test: Tests\\Feature\\GammaTest > it c'])
                ->and(FlakyTestClaim::count())->toBe(1)
                ->and(YakTask::where('source', 'flaky-test')->count())->toBe(0)
                ->and(StepPayload::text($items))->toStartWith('```')->toContain('"key": "flaky-test:commit:')->toContain('Fix flaky test: Tests\\\\Feature\\\\GammaTest > it c');

            $this->artisan('yak:scan-ci', ['--repo' => 'acme/api'])->assertSuccessful();

            $tasks = YakTask::where('source', 'flaky-test')->get();
            expect($tasks)->toHaveCount(2);

            foreach ($items as $item) {
                $task = $tasks->firstWhere('external_id', $item->key);

                expect($task->description)->toBe($item->title)
                    ->and($task->external_url)->toBe($item->url)
                    ->and(json_decode((string) $task->context, true))->toEqual($item->facts);
            }

            $runs = AutomationRun::query()->with('automation')->get();
            expect($runs)->toHaveCount(2)
                ->and($runs->pluck('automation.built_in')->unique()->all())->toBe(['flaky-test'])
                ->and($runs->pluck('repository')->unique()->all())->toBe(['acme/api'])
                ->and($runs->pluck('state')->unique()->all())->toBe([AutomationRunState::Running]);
        }],

        'counts a cut test name only for a test that it can only be' => [function (): void {
            builtInsAreaScanner(GitHubActionsBuildScanner::class,
                builtInsAreaFailure('Tests\\AlphaTest > it adds a row', 'main', 'sha-1', '1'),
                builtInsAreaFailure('Tests\\AlphaTest > it keeps a row', 'main', 'sha-1', '1'),
                builtInsAreaFailure('Tests\\AlphaTest > it ad…', 'main', 'sha-2', '2'),
                builtInsAreaFailure('Tests\\AlphaTest > …', 'main', 'sha-3', '3'),
            );

            $tests = collect(builtInsAreaFlakyItems(builtInsAreaRepository()))->flatMap(fn (WorkItem $item): array => $item->facts['tests']);

            expect($tests->pluck('failure_count', 'test_name')->all())->toEqual(['Tests\\AlphaTest > it adds a row' => 2, 'Tests\\AlphaTest > it keeps a row' => 1]);
        }],

        'reads the failures from the scanner of the CI system of the repository' => [function (string $ci, ?string $scannerClass, int $count): void {
            $repository = builtInsAreaRepository($ci);
            builtInsAreaScanner($scannerClass ?? GitHubActionsBuildScanner::class, builtInsAreaFailure('Tests\\ATest > it a', 'main', 'sha-1', '1'));

            expect(builtInsAreaFlakyItems($repository))->toHaveCount($count);
        }, [
            'Drone' => ['drone', DroneBuildScanner::class, 1],
            'no CI' => ['none', null, 0],
        ]],

        'scans the last 48 hours unless the card says otherwise' => [function (array $settings, int $hours): void {
            $repository = builtInsAreaRepository();
            $scanner = Mockery::mock(CIBuildScanner::class);
            $scanner->shouldReceive('getRecentFailures')->once()->with(Mockery::any(), $hours)->andReturn(collect());
            app()->instance(GitHubActionsBuildScanner::class, $scanner);

            app(FlakyTestStep::class)->items($repository, $settings, false, fn () => null);
        }, ['the default' => [[], 48], 'the card' => [['window_hours' => 12], 12]]],

        'says so when the scanner fails' => [function (): void {
            $scanner = Mockery::mock(CIBuildScanner::class);
            $scanner->shouldReceive('getRecentFailures')->andThrow(new RuntimeException('boom'));
            app()->instance(GitHubActionsBuildScanner::class, $scanner);
            $said = [];

            $items = app(FlakyTestStep::class)->items(builtInsAreaRepository(), [], false, function (string $line) use (&$said): void {
                $said[] = $line;
            });

            expect($items)->toBe([])->and($said)->toBe(['Failed to scan acme/api: boom']);
        }],

        'writes down the failures it leaves out, but not on a dry run' => [function (bool $isDryRun): void {
            $repository = builtInsAreaRepository();
            builtInsAreaScanner(GitHubActionsBuildScanner::class,
                builtInsAreaFailure('Tests\\BranchTest > it a', 'feature/x', 'sha-1', '1'),
                builtInsAreaFailure('Tests\\ShaTest > it b', 'main', null, '2'),
            );

            expect(builtInsAreaFlakyItems($repository, $isDryRun))->toBe([])
                ->and(Observation::query()->orderBy('kind')->pluck('kind')->all())->toBe($isDryRun ? [] : ['flaky_test.below_threshold', 'flaky_test.no_commit']);
        }, ['a real run' => [false], 'a dry run' => [true]]],

        'leaves out a test that a CI failure task covers' => [function (): void {
            $repository = builtInsAreaRepository();
            CiFailureClaim::factory()->create(['repo' => 'acme/api', 'test_class' => 'Tests\\CoveredTest', 'blocked_until' => now()->addHour()]);
            builtInsAreaScanner(GitHubActionsBuildScanner::class, builtInsAreaFailure('Tests\\CoveredTest > it a', 'main', 'sha-1', '1'));

            expect(builtInsAreaFlakyItems($repository))->toBe([])
                ->and(Observation::query()->sole()->kind)->toBe('flaky_test.ci_failure_in_flight');
        }],

        'leaves out a test that Yak found nothing to do for at this commit, and takes it again at a newer one' => [function (string $sha, int $count): void {
            $repository = builtInsAreaRepository();
            $task = YakTask::factory()->create(['repo' => 'acme/api', 'status' => 'success', 'external_id' => CIBuildFailure::commitExternalId('acme/api', 'sha-1')]);
            FlakyTestClaim::create(['repo' => 'acme/api', 'test_class' => 'Tests\\SettledTest', 'yak_task_id' => $task->id, 'created_at' => now(), 'settled_at' => now()]);
            builtInsAreaScanner(GitHubActionsBuildScanner::class, builtInsAreaFailure('Tests\\SettledTest > it a', 'main', $sha, '1'));

            expect(builtInsAreaFlakyItems($repository))->toHaveCount($count);
        }, ['the same commit' => ['sha-1', 0], 'a newer commit' => ['sha-2', 1]]],

        'leaves out a test that a pull request already fixes, and remembers it on a real run' => [function (bool $isDryRun): void {
            config(['yak.channels.github.installation_id' => 99]);
            $repository = builtInsAreaRepository();
            builtInsAreaScanner(GitHubActionsBuildScanner::class, builtInsAreaFailure('Tests\\Feature\\FixedTest > it a', 'main', 'sha-1', '1'));
            $github = Mockery::mock(AppService::class);
            $github->shouldReceive('listOpenPullRequests')->andReturn([['number' => 5, 'title' => 'Fix FixedTest', 'html_url' => 'https://github.com/acme/api/pull/5']]);
            $github->shouldReceive('listRecentlyMergedPullRequests')->andReturn([]);
            $github->shouldReceive('listPullRequestFiles')->andReturn([]);
            $this->app->instance(AppService::class, $github);

            expect(builtInsAreaFlakyItems($repository, $isDryRun))->toBe([])
                ->and(FlakyTestClaim::query()->pluck('skipped_pr_url')->all())->toBe($isDryRun ? [] : ['https://github.com/acme/api/pull/5'])
                ->and(Observation::query()->where('kind', 'flaky_test.existing_pr')->count())->toBe($isDryRun ? 0 : 1);
        }, ['a real run' => [false], 'a dry run' => [true]]],
    ]);
});
