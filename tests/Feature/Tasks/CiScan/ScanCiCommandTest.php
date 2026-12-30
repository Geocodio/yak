<?php

use App\Channels\Contracts\CIBuildScanner;
use App\Channels\Drone\BuildScanner as DroneBuildScanner;
use App\Channels\GitHub\ActionsBuildScanner as GitHubActionsBuildScanner;
use App\DataTransferObjects\CIBuildFailure;
use App\Enums\BuiltInAutomation;
use App\Enums\TaskStatus;
use App\Jobs\RunYakJob;
use App\Models\CiFailureClaim;
use App\Models\ClaudeAccount;
use App\Models\FlakyTestClaim;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
});

/** @param  array<string, mixed>  $attributes */
function tasksG3ScanRepository(array $attributes = []): Repository
{
    ClaudeAccount::query()->exists() || ClaudeAccount::factory()->system()->create(['is_default' => true]);

    return Repository::factory()->create($attributes + ['slug' => 'scan-repo', 'ci_system' => 'github_actions', 'default_branch' => 'main']);
}

function tasksG3TestFailure(string $test = 'LoginTest > it logs in', ?string $sha = 'sha-a', string $build = '1', string $branch = 'main', string $output = 'boom'): CIBuildFailure
{
    return new CIBuildFailure(
        testName: "Tests\\Feature\\{$test}",
        output: $output,
        buildUrl: "https://ci.example.com/runs/{$build}",
        buildId: $build,
        branch: $branch,
        commitSha: $sha,
    );
}

/** Both CI systems answer with these failures. */
function tasksG3Scanner(CIBuildFailure ...$failures): void
{
    $scanner = Mockery::mock(CIBuildScanner::class);
    $scanner->shouldReceive('getRecentFailures')->andReturn(collect($failures));
    app()->instance(GitHubActionsBuildScanner::class, $scanner);
    app()->instance(DroneBuildScanner::class, $scanner);
}

/** @param  array<string, mixed>  $options */
function tasksG3ScanCi(array $options = [])
{
    return test()->artisan('yak:scan-ci', $options + ['--repo' => 'scan-repo']);
}

/** @param  array<string, mixed>  $task */
function tasksG3FlakyClaim(array $task): void
{
    FlakyTestClaim::create([
        'repo' => 'scan-repo',
        'test_class' => 'Tests\Feature\LoginTest',
        'yak_task_id' => YakTask::factory()->create($task + ['repo' => 'scan-repo', 'source' => 'flaky-test'])->id,
        'created_at' => now(),
    ]);
}

it('scans each active repository that has a CI scanner and has flaky test fixes on', function (): void {
    config()->set('yak.ci_scan.max_failure_age_hours', 24);
    tasksG3ScanRepository();
    tasksG3ScanRepository(['slug' => 'drone-repo', 'ci_system' => 'drone']);
    tasksG3ScanRepository(['slug' => 'none-repo', 'ci_system' => 'none']);
    tasksG3ScanRepository(['slug' => 'inactive-repo', 'is_active' => false]);
    tasksG3ScanRepository(['slug' => 'workspace-repo', 'is_workspace' => true]);
    tasksG3ScanRepository(['slug' => 'quiet-repo']);
    app(BuiltInAutomations::class)->exclude(BuiltInAutomation::FlakyTests, ['quiet-repo']);
    $scanned = new ArrayObject;
    foreach ([GitHubActionsBuildScanner::class, DroneBuildScanner::class] as $class) {
        $scanner = Mockery::mock(CIBuildScanner::class);
        $scanner->shouldReceive('getRecentFailures')->andReturnUsing(function (Repository $repository, int $hours) use ($scanned, $class) {
            $scanned[] = [$repository->slug, $class, $hours];

            return collect();
        });
        app()->instance($class, $scanner);
    }

    $this->artisan('yak:scan-ci')
        ->expectsOutputToContain('No CI scanner available for none-repo (ci_system: none).')
        ->expectsOutputToContain('Skipping quiet-repo: flaky test fixes are turned off there.')
        ->expectsOutputToContain('Scan complete. Created 0 task(s).')
        ->assertSuccessful();

    expect($scanned->getArrayCopy())->toEqualCanonicalizing([['scan-repo', GitHubActionsBuildScanner::class, 24], ['drone-repo', DroneBuildScanner::class, 24]])
        ->and(Observation::where('kind', 'flaky_test.turned_off')->sole()->summary)->toContain('does not work in quiet-repo');

    $scanned->exchangeArray([]);
    tasksG3ScanCi(['--repo' => 'drone-repo'])->assertSuccessful();
    tasksG3ScanCi(['--repo' => 'inactive-repo'])->expectsOutputToContain('No active repositories found.')->assertSuccessful();

    expect($scanned->getArrayCopy())->toBe([['drone-repo', DroneBuildScanner::class, 24]]);
});

it('reports a scanner error and goes on', function (): void {
    tasksG3ScanRepository();
    $scanner = Mockery::mock(CIBuildScanner::class);
    $scanner->shouldReceive('getRecentFailures')->andThrow(new RuntimeException('API rate limit exceeded'));
    app()->instance(GitHubActionsBuildScanner::class, $scanner);

    tasksG3ScanCi()->expectsOutputToContain('API rate limit exceeded')->assertSuccessful();

    Queue::assertNotPushed(RunYakJob::class);
});

it('opens one fix task for the tests that fail at one commit, with each method and its builds', function (): void {
    $owner = User::factory()->create(['name' => 'Repo Owner']);
    tasksG3ScanRepository(['default_responsible_user_id' => $owner->id]);
    tasksG3Scanner(
        tasksG3TestFailure('CheckoutTest > guest checkout', build: '101', output: 'GUEST'),
        tasksG3TestFailure('CheckoutTest > member checkout', build: '102', output: 'MEMBER'),
        tasksG3TestFailure('Api\InvoiceTest > it exports', build: '103'),
        // Pest cuts long names short, so this is the same test as the first one.
        tasksG3TestFailure("CheckoutTest > guest chec\u{2026}", build: '104'),
    );

    tasksG3ScanCi()->expectsOutputToContain('Scan complete. Created 1 task(s).')->assertSuccessful();

    $task = YakTask::sole();
    $context = json_decode($task->context, true);
    $tests = collect($context['tests'])->keyBy('test_name');

    expect($task)->source->toBe('flaky-test')->description->toBe('Fix 3 tests failing at main sha-a')->external_id->toBe(CIBuildFailure::commitExternalId('scan-repo', 'sha-a'))->responsible_name->toBe('Repo Owner')->responsible_user_id->toBe($owner->id)
        ->and($task->mode->value)->toBe('fix')
        ->and($task->external_url)->toBe($context['build_url'])
        ->and($context['commit_sha'])->toBe('sha-a')
        ->and($context['build_url'])->toBe('https://ci.example.com/runs/' . $context['build_id'])
        ->and($tests)->toHaveCount(3)
        ->and($tests['Tests\Feature\CheckoutTest > guest checkout'])->toMatchArray(['test_class' => 'Tests\Feature\CheckoutTest', 'failure_output' => 'GUEST', 'failure_count' => 2, 'build_urls' => ['https://ci.example.com/runs/101', 'https://ci.example.com/runs/104'], 'distinct_commits' => ['sha-a']])
        ->and($tests['Tests\Feature\CheckoutTest > member checkout'])->toMatchArray(['failure_output' => 'MEMBER', 'failure_count' => 1, 'build_urls' => ['https://ci.example.com/runs/102']])
        ->and(FlakyTestClaim::where('yak_task_id', $task->id)->pluck('test_class')->sort()->values()->all())->toBe(['Tests\Feature\Api\InvoiceTest', 'Tests\Feature\CheckoutTest'])
        ->and(Observation::sole())->kind->toBe('flaky_test.task_created')->outcome->toBe('acted')->yak_task_id->toBe($task->id);

    Queue::assertPushed(RunYakJob::class, 1);
});

it('titles a task for one test by its name, and opens one task for each commit', function (): void {
    tasksG3ScanRepository();
    tasksG3Scanner(tasksG3TestFailure('AlphaTest > a', 'sha-one', '1'), tasksG3TestFailure('BetaTest > b', 'sha-two', '2'));

    tasksG3ScanCi()
        ->expectsOutputToContain('Created task #')
        ->expectsOutputToContain('Created 2 task(s)')
        ->assertSuccessful();

    expect(YakTask::pluck('description')->sort()->values()->all())->toBe(['Fix flaky test: Tests\Feature\AlphaTest > a', 'Fix flaky test: Tests\Feature\BetaTest > b']);
});

it('claims a truncated class name and the full one as one test', function (): void {
    tasksG3ScanRepository();
    tasksG3Scanner(tasksG3TestFailure(), tasksG3TestFailure("LoginTest\u{2026}   RateLimitException", build: '2'));

    tasksG3ScanCi()->assertSuccessful();

    expect(YakTask::count())->toBe(1)
        ->and(FlakyTestClaim::count())->toBe(1);
});

it('takes the newest default branch failure as the one that stands for a test', function (): void {
    tasksG3ScanRepository();
    tasksG3Scanner(
        tasksG3TestFailure(build: '10', sha: 'sha-old'),
        tasksG3TestFailure(build: '20', sha: 'sha-new'),
        tasksG3TestFailure(build: '99', sha: 'sha-feature', branch: 'feature/foo'),
    );

    tasksG3ScanCi()->assertSuccessful();

    $task = YakTask::sole();

    expect($task->external_url)->toBe('https://ci.example.com/runs/20')
        ->and(json_decode($task->context, true)['tests'][0])->toMatchArray(['failure_count' => 3, 'build_urls' => ['https://ci.example.com/runs/10', 'https://ci.example.com/runs/20', 'https://ci.example.com/runs/99']]);
});

it('opens nothing for failures that are only on feature branches or have no commit', function (array $failures, string $kind, string $output): void {
    tasksG3ScanRepository();
    tasksG3Scanner(...$failures);

    tasksG3ScanCi()->expectsOutputToContain($output)->assertSuccessful();

    expect(YakTask::count())->toBe(0)
        ->and(Observation::sole())->kind->toBe($kind)->subject->toBe('Tests\Feature\LoginTest')->outcome->toBe('declined');
})->with([
    'feature branches' => fn () => [[tasksG3TestFailure(branch: 'feature/foo'), tasksG3TestFailure(sha: 'sha-b', build: '2', branch: 'feature/bar')], 'flaky_test.below_threshold', 'Below flaky threshold'],
    'no commit' => fn () => [[tasksG3TestFailure(sha: null)], 'flaky_test.no_commit', 'reports no commit'],
]);

it('leaves a test alone while a claim covers it', function (Closure $claim, string $kind, ?string $link): void {
    tasksG3ScanRepository();
    $claim();
    $before = YakTask::count();
    tasksG3Scanner(tasksG3TestFailure(build: '456'));

    tasksG3ScanCi()->assertSuccessful();

    expect(YakTask::count())->toBe($before)
        ->and(Observation::sole())->kind->toBe($kind)->reference_url->toBe($link ?? 'https://ci.example.com/runs/456')
        ->and(Observation::sole()->metadata)->toMatchArray(['test_name' => 'Tests\Feature\LoginTest > it logs in', 'branch' => 'main', 'commit_sha' => 'sha-a']);
})->with([
    'flaky task at work' => [fn () => tasksG3FlakyClaim(['status' => TaskStatus::Pending]), 'flaky_test.already_claimed', null],
    'flaky pull request open' => [fn () => tasksG3FlakyClaim(['status' => TaskStatus::Success, 'pr_url' => 'u']), 'flaky_test.already_claimed', null],
    'fix merged inside the window' => [fn () => tasksG3FlakyClaim(['status' => TaskStatus::Success, 'pr_url' => 'u', 'pr_merged_at' => now()->subHour()]), 'flaky_test.already_claimed', null],
    'skipped for a pull request' => [fn () => FlakyTestClaim::factory()->create(['repo' => 'scan-repo', 'test_class' => 'Tests\Feature\LoginTest', 'skipped_pr_url' => 'https://github.com/org/repo/pull/1']), 'flaky_test.already_claimed', 'https://github.com/org/repo/pull/1'],
    'two claims, the newest one reported' => [fn () => collect([1, 2])->each(fn (int $number) => FlakyTestClaim::factory()->create(['repo' => 'scan-repo', 'test_class' => 'Tests\Feature\LoginTest', 'skipped_pr_url' => "https://github.com/org/repo/pull/{$number}"])), 'flaky_test.already_claimed', 'https://github.com/org/repo/pull/2'],
    'ci-failure task' => [fn () => CiFailureClaim::factory()->create(['repo' => 'scan-repo', 'job_name' => null, 'test_class' => 'Tests\Feature\LoginTest', 'yak_task_id' => YakTask::factory()->pending()->create(['repo' => 'scan-repo', 'source' => 'ci-failure'])->id]), 'flaky_test.ci_failure_in_flight', null],
]);

it('claims a test again once its claim is over', function (Closure $claim): void {
    tasksG3ScanRepository();
    $claim();
    $before = YakTask::count();
    tasksG3Scanner(tasksG3TestFailure());

    tasksG3ScanCi()->assertSuccessful();

    expect(YakTask::count())->toBe($before + 1);
})->with([
    'failed task' => [fn () => tasksG3FlakyClaim(['status' => TaskStatus::Failed])],
    'pull request closed unmerged' => [fn () => tasksG3FlakyClaim(['status' => TaskStatus::Success, 'pr_url' => 'u', 'pr_closed_at' => now()->subDay()])],
    'fix merged before the window' => [fn () => tasksG3FlakyClaim(['status' => TaskStatus::Success, 'pr_url' => 'u', 'pr_merged_at' => now()->subDays(10)])],
    'skip before the window' => [fn () => FlakyTestClaim::factory()->create(['repo' => 'scan-repo', 'test_class' => 'Tests\Feature\LoginTest', 'skipped_pr_url' => 'u', 'created_at' => now()->subHours(49)])],
    'claim for another repository' => [fn () => FlakyTestClaim::factory()->create(['repo' => 'other', 'test_class' => 'Tests\Feature\LoginTest', 'skipped_pr_url' => 'u'])],
    'ci-failure claim live only by its fix commit' => [fn () => CiFailureClaim::factory()->create(['repo' => 'scan-repo', 'job_name' => null, 'test_class' => 'Tests\Feature\LoginTest', 'fix_merge_sha' => 'abc123', 'yak_task_id' => YakTask::factory()->create(['repo' => 'scan-repo', 'source' => 'ci-failure', 'status' => TaskStatus::Failed])->id])],
    'ci-failure claim for another class' => [fn () => CiFailureClaim::factory()->create(['repo' => 'scan-repo', 'job_name' => null, 'test_class' => 'Tests\Feature\OtherTest', 'yak_task_id' => YakTask::factory()->pending()->create(['repo' => 'scan-repo', 'source' => 'ci-failure'])->id])],
]);

it('does not work again on a commit where it found nothing to do, but on another test or a newer commit', function (): void {
    tasksG3ScanRepository();
    tasksG3Scanner(tasksG3TestFailure(sha: 'sha-old'));
    tasksG3ScanCi()->assertSuccessful();
    $finish = fn () => YakTask::query()->update(['status' => TaskStatus::Success, 'completed_at' => now()]);
    $finish();

    // Without a verdict the commit is worked on again.
    tasksG3ScanCi()->assertSuccessful();
    expect(YakTask::count())->toBe(2);
    $finish();
    FlakyTestClaim::query()->update(['settled_at' => now()]);

    tasksG3ScanCi()->expectsOutputToContain('Yak found nothing to do')->assertSuccessful();
    expect(YakTask::count())->toBe(2);

    tasksG3Scanner(tasksG3TestFailure(sha: 'sha-old'), tasksG3TestFailure('BillingTest > a', 'sha-old'));
    tasksG3ScanCi()->assertSuccessful();
    expect(YakTask::count())->toBe(3)
        ->and(FlakyTestClaim::where('yak_task_id', YakTask::latest('id')->first()->id)->pluck('test_class')->all())->toBe(['Tests\Feature\BillingTest']);

    tasksG3Scanner(tasksG3TestFailure(sha: 'sha-new'));
    tasksG3ScanCi()->assertSuccessful();
    expect(YakTask::count())->toBe(4);
});

it('reports what a dry run would do and writes nothing', function (): void {
    tasksG3ScanRepository();
    tasksG3Scanner(tasksG3TestFailure(), tasksG3TestFailure('BillingTest > a', 'sha-b', branch: 'feature/x'), tasksG3TestFailure('CartTest > a', null));

    tasksG3ScanCi(['--dry-run' => true])
        ->expectsOutputToContain('Would create task for commit sha-a: Tests\Feature\LoginTest > it logs in')
        ->expectsOutputToContain('Would have created 1 task')
        ->assertSuccessful();

    expect(YakTask::count() + FlakyTestClaim::count() + Observation::count())->toBe(0);
    Queue::assertNotPushed(RunYakJob::class);
});

it('runs every two hours', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains($event->command ?? '', 'yak:scan-ci'));

    expect($events->pluck('expression')->all())->toBe(['0 */2 * * *']);
});
