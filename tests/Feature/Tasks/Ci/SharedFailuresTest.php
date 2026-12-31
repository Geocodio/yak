<?php

use App\Models\CiJobFailure;
use App\Models\Repository;
use App\Services\DefaultBranchCi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    configureFakeGitHubApp();
    $this->repository = Repository::factory()->create(['slug' => 'org/widgets', 'github_full_name' => 'acme/widgets', 'default_branch' => 'main']);
});

/**
 * The branch's failed GitHub Actions jobs with their logs, next to the recorded and current failures of main.
 *
 * @param  array<string, string|null>  $logs  failed job => its log, null when GitHub does not return it
 * @param  array<string, list<string>|null>  $recorded  failing job on main => the tests recorded for it
 * @param  array<string, string>  $defaultChecks
 */
function tasksG2FakeJobLogs(array $logs, array $recorded, array $defaultChecks, ?Closure $beforeLog = null): void
{
    foreach ($recorded as $job => $tests) {
        CiJobFailure::factory()->create(['repo' => 'org/widgets', 'branch' => 'main', 'job_name' => $job, 'test_names' => $tests]);
    }

    $runs = [];
    $fakes = [];

    foreach (array_keys($logs) as $index => $job) {
        $id = $index + 1;
        $runs[] = ['id' => $id, 'app' => ['slug' => 'github-actions'], 'name' => $job, 'conclusion' => 'failure'];
        $fakes["*actions/jobs/{$id}/logs"] = function () use ($logs, $job, $beforeLog) {
            $beforeLog?->__invoke();

            return $logs[$job] === null ? Http::response(['message' => 'Not Found'], 404) : Http::response($logs[$job]);
        };
    }

    Http::fake(gitHubTokenFake() + $fakes + [
        '*commits/yak/fix/check-runs*' => Http::response(['check_runs' => $runs]),
        '*commits/main/check-runs*' => Http::response(['check_runs' => array_map(
            fn (string $name, string $conclusion): array => ['name' => $name, 'conclusion' => $conclusion],
            array_keys($defaultChecks),
            array_values($defaultChecks),
        )]),
    ]);
}

function tasksG2FailedTestLog(string ...$tests): string
{
    return implode('', array_map(fn (string $test): string => "  FAILED  {$test}\n", $tests)) . "  Tests:    1 failed\n";
}

test('a failure counts as shared only when the default branch explains every failed test of it', function (array $logs, array $recorded, array $defaultChecks, ?array $shared) {
    tasksG2FakeJobLogs($logs, $recorded, $defaultChecks);

    expect(app(DefaultBranchCi::class)->failuresSharedWithDefaultBranch($this->repository, 'yak/fix'))->toBe($shared);
})->with([
    'the same test' => [['tests' => tasksG2FailedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests' => ['Tests\Feature\MoneyTest > it rounds']], ['tests' => 'failure'], ['tests']],
    'the same test in a job with another name there' => [['tests 2' => tasksG2FailedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests 5' => ['Tests\Feature\MoneyTest > it rounds']], ['tests 5' => 'failure'], ['tests 5']],
    'no test on either side' => [['tests' => "npm error\n"], ['tests' => null], ['tests' => 'failure'], ['tests']],
    'a job failing there now, with nothing recorded' => [['lint' => "error\n"], [], ['lint' => 'failure'], ['lint']],
    'a test, where the default branch recorded none' => [['tests' => tasksG2FailedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests' => null], ['tests' => 'failure'], null],
    'a name cut down to its class' => [['tests' => tasksG2FailedTestLog("Tests\Feature\MoneyTest\u{2026}")], ['tests' => ['Tests\Feature\MoneyTest']], ['tests' => 'failure'], null],
    'a name cut in its description' => [['tests' => tasksG2FailedTestLog("Tests\Feature\MoneyTest > it ro\u{2026}")], ['tests' => ['Tests\Feature\MoneyTest > it ro']], ['tests' => 'failure'], null],
    'a test that moved from a shard passing there' => [['tests 2' => tasksG2FailedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests 5' => ['Tests\Feature\MoneyTest > it rounds']], ['tests 2' => 'success', 'tests 5' => 'failure'], ['tests 5']],
    'a job without test names that passes there' => [['tests' => "npm error\n"], ['lint' => null], ['tests' => 'success', 'lint' => 'failure'], null],
    'an outdated record of a job that passes there' => [['tests' => tasksG2FailedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests' => ['Tests\Feature\MoneyTest > it rounds']], ['tests' => 'success'], null],
    'an outdated record under another job name' => [['tests 2' => tasksG2FailedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests 5' => ['Tests\Feature\MoneyTest > it rounds']], ['tests 2' => 'failure', 'tests 5' => 'success'], null],
    'a log GitHub does not return' => [['tests' => null], ['tests' => ['Tests\Feature\MoneyTest > it rounds']], ['tests' => 'failure'], null],
    'one new failure beside a shared one' => [['tests' => tasksG2FailedTestLog('Tests\Feature\MoneyTest > it rounds'), 'lint' => "error\n"], ['tests' => ['Tests\Feature\MoneyTest > it rounds']], ['tests' => 'failure', 'lint' => 'success'], null],
    'nothing failed' => [[], [], ['tests' => 'failure'], null],
]);

test('reading job logs stops when its time is up, and the failure then counts as new', function () {
    $test = 'Tests\Feature\MoneyTest > it rounds';
    $jobs = ['tests 1', 'tests 2', 'tests 3', 'tests 4'];
    tasksG2FakeJobLogs(array_fill_keys($jobs, tasksG2FailedTestLog($test)), array_fill_keys($jobs, [$test]), array_fill_keys($jobs, 'failure'), fn () => $this->travel(5)->seconds());

    expect(app(DefaultBranchCi::class)->failuresSharedWithDefaultBranch($this->repository, 'yak/fix'))->toBeNull()
        ->and(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/logs')))->toHaveCount(2);
});

test('nothing counts as shared without a GitHub installation', function () {
    config()->set('yak.channels.github.installation_id', 0);

    expect(app(DefaultBranchCi::class)->failuresSharedWithDefaultBranch($this->repository, 'yak/fix'))->toBeNull();
    Http::assertNothingSent();
});
