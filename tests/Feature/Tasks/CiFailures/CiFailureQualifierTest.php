<?php

use App\Ai\Agents\SameCauseCheck;
use App\Channels\GitHub\AppService;
use App\Models\CiDefaultBranchGreen;
use App\Models\CiJobFailure;
use App\Models\Repository;
use App\Services\CiFailure\CiFailureQualifier;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Ai\Ai;

beforeEach(function (): void {
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'default_branch' => 'main']);
    Ai::fakeAgent(SameCauseCheck::class, fn (): array => ['same_cause' => true, 'reason' => 'same']);
});

/**
 * GitHub as the qualifier sees it. Each entry of `$answers` replaces one call: a value, a closure or a Throwable.
 *
 * @param  array<string, mixed>  $answers
 */
function tasksG3QualifierGitHub(array $answers = []): void
{
    $answers += [
        'getBranchHeadSha' => 'default-head',
        'findOpenPullRequestForBranch' => null,
        'compareCommits' => ['status' => 'diverged', 'merge_base_sha' => 'merge-base'],
        'isAncestor' => true,
        'getJobLogExcerpt' => 'boom',
    ];
    $github = test()->mock(AppService::class);

    foreach ($answers as $method => $answer) {
        $expectation = $github->shouldReceive($method);
        match (true) {
            $answer instanceof Throwable => $expectation->andThrow($answer),
            $answer instanceof Closure => $expectation->andReturnUsing($answer),
            default => $expectation->andReturn($answer),
        };
    }
}

/** @param  array<string, mixed>  $attributes */
function tasksG3Failure(string $branch, array $attributes = []): CiJobFailure
{
    return CiJobFailure::factory()->create(['branch' => $branch, 'job_name' => 'Lint', ...$attributes]);
}

/** @return array{0: bool, 1: string, 2: list<int>} */
function tasksG3Qualify(CiJobFailure $failure): array
{
    $result = app(CiFailureQualifier::class)->qualify(test()->repository, $failure);

    return [$result->qualifies, $result->reason, $result->evidence->pluck('id')->sort()->values()->all()];
}

it('qualifies the first red run on the default branch, but leaves a lone test job to the flaky scan', function (): void {
    tasksG3QualifierGitHub();
    $lint = tasksG3Failure('main');
    $tests = tasksG3Failure('main', ['job_name' => 'Test (Main)']);

    expect(tasksG3Qualify($lint))->toBe([true, 'default_branch', [$lint->id]])
        ->and(tasksG3Qualify($tests))->toBe([false, 'deferred_to_flaky_scan', [$tests->id]]);

    $branch = tasksG3Failure('feature/a', ['job_name' => 'Test (Main)']);

    expect(tasksG3Qualify($tests))->toBe([true, 'default_branch', [$tests->id, $branch->id]]);
});

it('counts only an unresolved failure of the same job from another branch and commit inside the window', function (array $other): void {
    config()->set('yak.ci_failure.correlation_window_hours', 72);
    tasksG3QualifierGitHub();
    tasksG3Failure('feature/a', ['head_sha' => 'other', 'actor_login' => 'octocat', ...$other]);
    $failure = tasksG3Failure('feature/b', ['head_sha' => 'same', 'actor_login' => 'octocat']);

    expect(tasksG3Qualify($failure))->toBe([false, 'single_branch', [$failure->id]]);
})->with([
    'resolved' => [['resolved_at' => '2026-01-01 00:00:00']],
    'same branch' => [['branch' => 'feature/b']],
    'same commit' => [['head_sha' => 'same']],
    'another repository' => [['repo' => 'other']],
    'another workflow' => [['workflow_path' => '.github/workflows/other.yml']],
    'older than the window' => [fn () => ['failed_at' => now()->subHours(73)]],
    'another job' => [['job_name' => 'Static Analysis']],
    'another failed step' => [['failed_step' => 'Install']],
]);

it('qualifies the same job and step on two unrelated branches, also by the same author', function (): void {
    tasksG3QualifierGitHub(['findOpenPullRequestForBranch' => ['base' => ['ref' => 'main']]]);
    $other = tasksG3Failure('feature/a', ['actor_login' => 'octocat', 'failed_at' => now()->subHours(71)]);
    $failure = tasksG3Failure('feature/b', ['actor_login' => 'octocat']);

    expect(tasksG3Qualify($failure))->toBe([true, 'cross_branch', [$other->id, $failure->id]]);
});

it('matches test jobs by failing test, or by job name when a side has no test names', function (array $other, array $own, string $reason): void {
    tasksG3QualifierGitHub();
    $this->mock(SameCauseCheck::class)->shouldNotReceive('shareCause');
    tasksG3Failure('feature/a', $other);
    $failure = tasksG3Failure('feature/b', $own);

    expect(tasksG3Qualify($failure)[1])->toBe($reason);
})->with([
    'a shared test in differently named jobs' => [['job_name' => 'Test (Shard 1)', 'test_names' => ['Foo::works', 'Bar::runs']], ['job_name' => 'Test (Shard 2)', 'test_names' => ['Bar::runs']], 'cross_branch'],
    'other tests' => [['job_name' => 'Test (Main)', 'test_names' => ['Foo::a']], ['job_name' => 'Test (Main)', 'test_names' => ['Bar::b']], 'single_branch'],
    'no own names, same job' => [['job_name' => 'Test (Main)', 'test_names' => ['Foo::a']], ['job_name' => 'Test (Main)'], 'cross_branch'],
    'no other names, same job' => [['job_name' => 'Test (Main)'], ['job_name' => 'Test (Main)', 'test_names' => ['Foo::a']], 'cross_branch'],
    'no names, other job' => [['job_name' => 'Test (Other)'], ['job_name' => 'Test (Main)'], 'single_branch'],
    'a job that runs no tests' => [['job_name' => 'Lint', 'test_names' => ['Foo::a']], ['job_name' => 'Test (Main)', 'test_names' => ['Foo::a']], 'single_branch'],
]);

it('ignores what failed before the job last passed on the default branch', function (): void {
    tasksG3QualifierGitHub();
    CiDefaultBranchGreen::factory()->create(['job_name' => 'Lint', 'completed_at' => now()->subHours(2)]);
    tasksG3Failure('feature/a', ['failed_at' => now()->subHours(5)]);
    $failure = tasksG3Failure('feature/b');
    $stale = tasksG3Failure('feature/c', ['failed_at' => now()->subHours(3)]);

    expect(tasksG3Qualify($failure))->toBe([false, 'single_branch', [$failure->id]])
        ->and(tasksG3Qualify($stale))->toBe([false, 'stale_after_green', [$stale->id]]);
});

it('drops a candidate that only shares a feature branch parent or that GitHub cannot compare', function (array $answers, bool $qualifies, string $reason): void {
    tasksG3QualifierGitHub($answers);
    tasksG3Failure('feature/a');
    $failure = tasksG3Failure('feature/b');

    expect(tasksG3Qualify($failure))->toMatchArray([0 => $qualifies, 1 => $reason]);
})->with([
    'merge base off the default branch' => [['isAncestor' => false], false, 'shared_parent'],
    'unknown default head' => [['getBranchHeadSha' => null, 'isAncestor' => false], true, 'cross_branch'],
    'unknown commit' => fn () => [['compareCommits' => new RequestException(new Response(new GuzzleHttp\Psr7\Response(404)))], false, 'shared_parent'],
    'empty merge base' => [['compareCommits' => ['status' => 'diverged', 'merge_base_sha' => '']], false, 'shared_parent'],
    'no log excerpt' => [['getJobLogExcerpt' => null], true, 'cross_branch'],
]);

it('lets any other comparison error through for a retry', function (): void {
    tasksG3QualifierGitHub(['compareCommits' => new RequestException(new Response(new GuzzleHttp\Psr7\Response(500)))]);
    tasksG3Failure('feature/a');
    $failure = tasksG3Failure('feature/b');

    expect(fn () => tasksG3Qualify($failure))->toThrow(RequestException::class);
});

it('drops a candidate whose pull request targets another branch, and keeps it when the lookup fails', function (): void {
    Exceptions::fake();
    tasksG3QualifierGitHub(['findOpenPullRequestForBranch' => fn (int $installationId, string $slug, string $branch): ?array => match ($branch) {
        'feature/stacked' => ['base' => ['ref' => 'release/1.x']],
        'feature/down' => throw new RuntimeException('GitHub is down'),
        default => null,
    }]);
    $stacked = tasksG3Failure('feature/stacked');
    $failure = tasksG3Failure('feature/b');

    expect(tasksG3Qualify($failure))->toBe([false, 'single_branch', [$failure->id]]);

    $unknown = tasksG3Failure('feature/down');

    expect(tasksG3Qualify($failure))->toBe([true, 'cross_branch', [$failure->id, $unknown->id]]);
    Exceptions::assertReported(RuntimeException::class);
});

it('compares causes with the newest candidate and compares each commit pair once', function (bool $sameCause, string $reason): void {
    $comparisons = 0;
    tasksG3QualifierGitHub([
        'getJobLogExcerpt' => fn (int $installationId, string $slug, int $jobId): string => "log-{$jobId}",
        'compareCommits' => function () use (&$comparisons): array {
            $comparisons++;

            return ['status' => 'diverged', 'merge_base_sha' => 'merge-base'];
        },
    ]);
    $this->mock(SameCauseCheck::class)->shouldReceive('shareCause')->twice()->with('log-300', 'log-200')->andReturn($sameCause);
    tasksG3Failure('feature/old', ['job_id' => 100, 'failed_at' => now()->subHours(10)]);
    tasksG3Failure('feature/new', ['job_id' => 200, 'failed_at' => now()->subHours(2)]);
    $failure = tasksG3Failure('feature/current', ['job_id' => 300]);

    $qualifier = app(CiFailureQualifier::class);

    expect($qualifier->qualify($this->repository, $failure)->reason)->toBe($reason)
        ->and($qualifier->qualify($this->repository, $failure)->reason)->toBe($reason)
        ->and($comparisons)->toBe(2);
})->with([
    'same cause' => [true, 'cross_branch'],
    'different causes' => [false, 'different_causes'],
]);

it('considers the ten newest candidates', function (): void {
    tasksG3QualifierGitHub();

    foreach (range(12, 1) as $hoursAgo) {
        tasksG3Failure("feature/{$hoursAgo}", ['failed_at' => now()->subHours($hoursAgo)]);
    }

    $result = app(CiFailureQualifier::class)->qualify($this->repository, tasksG3Failure('feature/current'));

    expect($result->evidence->pluck('branch')->all())->toBe(['feature/current', ...array_map(fn (int $hoursAgo): string => "feature/{$hoursAgo}", range(1, 10))]);
});
