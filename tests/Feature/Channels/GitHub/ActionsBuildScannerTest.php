<?php

use App\Channels\GitHub\ActionsBuildScanner;
use App\DataTransferObjects\CIBuildFailure;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 42);
    GitHubInstallationToken::factory()->create(['installation_id' => 42]);
});

/**
 * One failed run of acme/app with these jobs. Each log is a status, or the name of the test that failed in it.
 *
 * @param  list<array{id: int, name: string, conclusion?: string}>  $jobs
 * @param  array<int, int|string>  $logs
 * @return Collection<int, CIBuildFailure>
 */
function scanFailedRun(array $jobs, array $logs = [], int $jobsStatus = 200): Collection
{
    $fakes = [
        'api.github.com/repos/acme/app/actions/runs?*' => Http::response(['workflow_runs' => [
            ['id' => 900, 'html_url' => 'https://github.com/acme/app/actions/runs/900', 'head_branch' => 'master', 'head_sha' => 'abc123'],
        ]]),
        'api.github.com/repos/acme/app/actions/runs/900/jobs*' => Http::response(['jobs' => array_map(
            fn (array $job): array => ['conclusion' => 'failure', 'html_url' => "https://github.com/acme/app/actions/runs/900/job/{$job['id']}", ...$job],
            $jobs,
        )], $jobsStatus),
    ];

    foreach ($logs as $id => $log) {
        $fakes["api.github.com/repos/acme/app/actions/jobs/{$id}/logs"] = is_int($log)
            ? Http::response(['message' => 'No'], $log)
            : Http::response("2026-08-27T07:24:34.4244357Z    FAILED  {$log}   RateLimitException\n2026-08-27T07:24:35.0000000Z   Tests:    1 failed, 7 passed");
    }

    Http::fake($fakes);

    return app(ActionsBuildScanner::class)->getRecentFailures(Repository::factory()->create(['slug' => 'acme/app', 'default_branch' => 'master']), 48);
}

it('parses the failed test out of the log of a failed test job on the default branch', function () {
    $failures = scanFailedRun([['id' => 11, 'name' => 'Test (Main)']], [11 => 'Tests\Feature\ReportTest…']);

    expect($failures)->toHaveCount(1)
        ->and($failures[0]->testName)->toBe('Tests\Feature\ReportTest…')
        ->and($failures[0]->output)->toContain('RateLimitException')
        ->and($failures[0]->buildId)->toBe('900')
        ->and($failures[0]->buildUrl)->toBe('https://github.com/acme/app/actions/runs/900/job/11')
        ->and($failures[0]->branch)->toBe('master')
        ->and($failures[0]->commitSha)->toBe('abc123');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'branch=master&status=failure&created=%3E%3D' . rawurlencode(now()->subHours(48)->toIso8601String())));
});

it('reads no log of a job that passed or runs no tests', function () {
    // "Notify Slack (tests)" reports on a test run without running one, so the exclude list has to win.
    $failures = scanFailedRun([
        ['id' => 21, 'name' => 'Build App Images'], ['id' => 22, 'name' => 'Security Audit'], ['id' => 23, 'name' => 'Lint'],
        ['id' => 24, 'name' => 'Deploy staging'], ['id' => 25, 'name' => 'Notify Slack (tests)'], ['id' => 26, 'name' => 'Move the branch tag'],
        ['id' => 31, 'name' => 'Test (Browser)', 'conclusion' => 'success'], ['id' => 32, 'name' => 'Test (Skipped)', 'conclusion' => 'skipped'],
    ]);

    expect($failures)->toBeEmpty();
    Http::assertSentCount(2);
});

it('takes the test jobs from the configured patterns', function () {
    config()->set('yak.ci_scan.test_job_patterns', ['pytest']);

    $failures = scanFailedRun([['id' => 41, 'name' => 'Test (Main)'], ['id' => 42, 'name' => 'pytest suite']], [42 => 'Tests\Feature\PyTest > it runs']);

    expect($failures)->toHaveCount(1);
});

it('skips a job whose log has expired and reads the others', function () {
    $failures = scanFailedRun([['id' => 51, 'name' => 'Go tests'], ['id' => 52, 'name' => 'Tests (Pest)']], [51 => 404, 52 => 'Tests\Feature\ReportTest…']);

    expect($failures->pluck('testName')->all())->toBe(['Tests\Feature\ReportTest…']);
});

it('raises instead of reporting no failures when GitHub refuses the jobs or a log', function (int $jobsStatus, int $logStatus) {
    expect(fn () => scanFailedRun([['id' => 61, 'name' => 'Tests (Pest)']], [61 => $logStatus], $jobsStatus))->toThrow(RequestException::class);
})->with(['jobs not found' => [404, 200], 'log forbidden' => [200, 403]]);
