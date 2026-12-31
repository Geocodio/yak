<?php

use App\Channels\Contracts\CIBuildScanner;
use App\Channels\GitHub\ActionsBuildScanner;
use App\Channels\GitHub\AppService;
use App\DataTransferObjects\CIBuildFailure;
use App\Models\ClaudeAccount;
use App\Models\FlakyTestClaim;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    config()->set('yak.channels.github.installation_id', 4242);
    Repository::factory()->create(['slug' => 'pr-repo', 'ci_system' => 'github_actions', 'default_branch' => 'main', 'github_full_name' => 'acme/widgets']);
    $scanner = $this->mock(CIBuildScanner::class);
    $scanner->shouldReceive('getRecentFailures')->andReturn(collect([new CIBuildFailure(
        testName: 'Tests\Accounts\UserTest > it registers',
        output: 'boom',
        buildUrl: 'https://ci.example.com/runs/1',
        buildId: '1',
        branch: 'main',
        commitSha: 'sha-a',
    )]));
    app()->instance(ActionsBuildScanner::class, $scanner);
});

/**
 * @param  array<string, mixed>  $attributes
 * @return array<string, mixed>
 */
function tasksG3PullRequest(int $number, array $attributes = []): array
{
    return $attributes + ['number' => $number, 'title' => 'Tweak billing', 'body' => '', 'html_url' => "https://github.com/acme/widgets/pull/{$number}", 'updated_at' => now()->toIso8601String(), 'merged_at' => null];
}

/**
 * @param  list<array<string, mixed>>  $open
 * @param  list<array<string, mixed>>  $merged
 * @param  list<string>|Throwable  $files
 */
function tasksG3PullRequests(array $open, array $merged = [], array|Throwable $files = ['tests/Billing/UserTest.php']): void
{
    $github = test()->mock(AppService::class);
    $github->shouldReceive('listOpenPullRequests')->andReturn($open);
    $github->shouldReceive('listRecentlyMergedPullRequests')->andReturn($merged);
    $listing = $github->shouldReceive('listPullRequestFiles');
    $files instanceof Throwable ? $listing->andThrow($files) : $listing->andReturn(array_map(fn (string $path): array => ['filename' => $path], $files));
}

it('leaves a test to the pull request that already fixes it, and says why', function (array $open, array $merged, array $files, string $reason, bool $isMerged): void {
    tasksG3PullRequests($open, $merged, $files);

    $this->artisan('yak:scan-ci', ['--repo' => 'pr-repo'])->expectsOutputToContain('PR #7 already fixes it')->assertSuccessful();

    expect(YakTask::count())->toBe(0)
        ->and(FlakyTestClaim::sole())->skipped_pr_url->toBe('https://github.com/acme/widgets/pull/7')->yak_task_id->toBeNull()
        ->and(Observation::sole())->kind->toBe('flaky_test.existing_pr')->reference_url->toBe('https://github.com/acme/widgets/pull/7')
        ->and(Observation::sole()->metadata)->toMatchArray(['pr_number' => 7, 'match_reason' => $reason, 'pr_merged' => $isMerged])
        ->and(Observation::sole()->summary)->toContain($isMerged ? 'PR #7 was merged' : 'PR #7 is open');
})->with([
    'changes its file' => fn () => [[tasksG3PullRequest(7)], [], ['tests/Accounts/UserTest.php'], 'changes tests/Accounts/UserTest.php', false],
    'merged inside the window' => fn () => [[], [tasksG3PullRequest(7, ['merged_at' => now()->subHour()->toIso8601String()])], ['tests/Accounts/UserTest.php'], 'changes tests/Accounts/UserTest.php', true],
    'names it in the title' => fn () => [[tasksG3PullRequest(7, ['title' => 'Fix UserTest'])], [], [], 'title names UserTest', false],
    'names it in the description' => fn () => [[tasksG3PullRequest(7, ['body' => 'Makes UserTest stable'])], [], [], 'description names UserTest', false],
]);

it('opens a task when no pull request fixes the test, or GitHub cannot be asked', function (Closure $arrange): void {
    $arrange();

    $this->artisan('yak:scan-ci', ['--repo' => 'pr-repo'])->assertSuccessful();

    expect(YakTask::count())->toBe(1);
})->with([
    'a same named test in another folder' => [fn () => tasksG3PullRequests([tasksG3PullRequest(12)])],
    'listing fails' => [fn () => test()->mock(AppService::class)->shouldReceive('listOpenPullRequests')->andThrow(new RuntimeException('rate limited'))],
    'files fail' => [fn () => tasksG3PullRequests([tasksG3PullRequest(7, ['title' => 'Fix UserTest'])], files: new RuntimeException('rate limited'))],
    'no installation' => [function (): void {
        config()->set('yak.channels.github.installation_id', 0);
        test()->mock(AppService::class)->shouldNotReceive('listOpenPullRequests');
    }],
]);

it('writes nothing about a pull request on a dry run', function (): void {
    tasksG3PullRequests([tasksG3PullRequest(7)], files: ['tests/Accounts/UserTest.php']);

    $this->artisan('yak:scan-ci', ['--repo' => 'pr-repo', '--dry-run' => true])->expectsOutputToContain('already fixes it')->assertSuccessful();

    expect(YakTask::count() + FlakyTestClaim::count() + Observation::count())->toBe(0);
});

it('inspects the most recently updated pull requests up to the limit, each once', function (): void {
    config()->set('yak.ci_scan.max_prs_inspected', 2);
    $github = $this->mock(AppService::class);
    $github->shouldReceive('listOpenPullRequests')->andReturn([
        tasksG3PullRequest(1, ['updated_at' => '2026-01-01T00:00:00Z']),
        tasksG3PullRequest(2, ['updated_at' => '2026-01-03T00:00:00Z']),
        tasksG3PullRequest(3, ['updated_at' => '2026-01-02T00:00:00Z']),
    ]);
    $github->shouldReceive('listRecentlyMergedPullRequests')->once()->with(4242, 'acme/widgets', 48, 2)->andReturn([tasksG3PullRequest(2, ['updated_at' => '2026-01-03T00:00:00Z'])]);
    $inspected = new ArrayObject;
    $github->shouldReceive('listPullRequestFiles')->andReturnUsing(function (int $installationId, string $slug, int $number) use ($inspected): array {
        $inspected[] = $number;

        return [];
    });

    $this->artisan('yak:scan-ci', ['--repo' => 'pr-repo'])->assertSuccessful();

    expect($inspected->getArrayCopy())->toBe([2, 3]);
});
