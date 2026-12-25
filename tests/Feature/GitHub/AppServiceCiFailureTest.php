<?php

use App\Channels\GitHub\AppService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    configureFakeGitHubApp();
    Cache::flush();
});

it('reads the workflow path and head repository of a run', function () {
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/actions/runs/99' => Http::response([
            'path' => '.github/workflows/ci.yml',
            'name' => 'CI',
            'event' => 'push',
            'head_repository' => ['full_name' => 'fork/app'],
            'head_branch' => 'feature',
            'head_sha' => 'abc123',
        ]),
    ]);

    expect(app(AppService::class)->getWorkflowRun(1, 'acme/app', 99))->toBe([
        'path' => '.github/workflows/ci.yml',
        'name' => 'CI',
        'event' => 'push',
        'head_repository_full_name' => 'fork/app',
        'head_branch' => 'feature',
        'head_sha' => 'abc123',
    ]);
});

it('reports ancestry from the compare status', function (string $status, bool $expected) {
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/compare/*' => Http::response([
            'status' => $status,
            'merge_base_commit' => ['sha' => 'base1'],
        ]),
    ]);

    expect(app(AppService::class)->isAncestor(1, 'acme/app', 'aaa', 'bbb'))->toBe($expected);
})->with([
    'ahead' => ['ahead', true],
    'identical' => ['identical', true],
    'behind' => ['behind', false],
    'diverged' => ['diverged', false],
]);

it('caches ancestry per sha pair', function () {
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/compare/*' => Http::response([
            'status' => 'ahead',
            'merge_base_commit' => ['sha' => 'base1'],
        ]),
    ]);
    $service = app(AppService::class);

    $service->isAncestor(1, 'acme/app', 'aaa', 'bbb');
    $service->isAncestor(1, 'acme/app', 'aaa', 'bbb');

    expect(Http::recorded(fn ($request) => str_contains($request->url(), '/compare/aaa...bbb')))->toHaveCount(1);
});

it('throws when the run lookup fails', function () {
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/actions/runs/99' => Http::response([], 500),
    ]);

    app(AppService::class)->getWorkflowRun(1, 'acme/app', 99);
})->throws(RequestException::class);

it('throws when GitHub answers the pull request commits with an error', function () {
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/pulls/7/commits*' => Http::response(['message' => 'Not Found', 'documentation_url' => 'https://docs.github.com'], 404),
    ]);

    app(AppService::class)->listPullRequestCommits(1, 'acme/app', 7);
})->throws(RequestException::class);

it('lists no review comments when GitHub answers with an error', function () {
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/pulls/7/reviews/3/comments*' => Http::response(['message' => 'Not Found', 'documentation_url' => 'https://docs.github.com'], 404),
    ]);

    expect(app(AppService::class)->listReviewComments(1, 'acme/app', 7, 3))->toBe([]);
});

it('reads up to 100 workflow runs of the branch head', function () {
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/branches/*' => Http::response(['commit' => ['sha' => 'abc']]),
        'api.github.com/repos/acme/app/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/acme/app/actions/runs*' => fn (Request $request) => Http::response(['workflow_runs' => array_slice([
            ...array_fill(0, 99, ['id' => 1, 'check_suite_id' => 71, 'head_sha' => 'abc', 'status' => 'completed', 'conclusion' => 'success']),
            ['id' => 2, 'check_suite_id' => 72, 'head_sha' => 'abc', 'status' => 'queued'],
        ], 0, (int) $request['per_page'])]),
    ]);

    expect(app(AppService::class)->hasUnfinishedWorkflowRunsForBranch(1, 'acme/app', 'yak/x'))->toBeTrue();
});

it('reads what Yak needs of a workflow run', function () {
    $run = ['id' => 11, 'check_suite_id' => 71, 'workflow_id' => 5, 'head_sha' => 'abc', 'status' => 'completed', 'conclusion' => 'cancelled', 'run_started_at' => '2026-05-04T10:00:00Z'];
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/branches/*' => Http::response(['commit' => ['sha' => 'abc']]),
        'api.github.com/repos/acme/app/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/acme/app/actions/runs*' => Http::response(['workflow_runs' => [$run + ['name' => 'CI', 'created_at' => '2026-05-03T10:00:00Z']]]),
    ]);

    expect(app(AppService::class)->latestCommitWorkflowRunsForBranch(1, 'acme/app', 'yak/x'))->toBe([$run]);
});

/**
 * GitHub's list of runs next to the check suites of the commit. `$origins` names the repository each suite's run came from, by suite id.
 *
 * @param  list<array<string, mixed>>  $runs
 * @param  list<array<string, mixed>>  $suites
 * @param  array<int, string>  $origins
 */
function fakeWorkflowRunsAndSuites(array $runs, array $suites, array $origins = []): void
{
    $runsById = [];
    $jobs = [];

    foreach ($origins as $suiteId => $repository) {
        $runId = $suiteId + 1000;
        $runsById["api.github.com/repos/acme/app/actions/runs/{$runId}"] = Http::response(['id' => $runId, 'workflow_id' => 5, 'head_repository' => ['full_name' => $repository]]);
        $jobs[] = ['check_suite' => ['id' => $suiteId], 'details_url' => "https://github.com/acme/app/actions/runs/{$runId}/job/9"];
    }

    Http::fake(gitHubTokenFake() + $runsById + [
        'api.github.com/repos/acme/app/branches/*' => Http::response(['commit' => ['sha' => 'abc']]),
        'api.github.com/repos/acme/app/actions/runs*' => Http::response(['workflow_runs' => array_map(fn (array $run): array => ['id' => 11, 'workflow_id' => 5, 'head_sha' => 'abc', 'conclusion' => null, ...$run], $runs)]),
        'api.github.com/repos/acme/app/commits/abc/check-suites*' => Http::response(['check_suites' => array_map(fn (array $suite): array => ['head_branch' => 'yak/x', 'app' => ['slug' => 'github-actions'], 'conclusion' => null, 'created_at' => '2026-05-04T10:00:00Z', ...$suite], $suites)]),
        'api.github.com/repos/acme/app/commits/abc/check-runs*' => Http::response(['check_runs' => $jobs]),
    ]);
}

it('adds the workflow runs that the list of GitHub leaves out', function () {
    fakeWorkflowRunsAndSuites([], [
        ['id' => 71, 'status' => 'in_progress'],
        ['id' => 72, 'status' => 'completed', 'conclusion' => 'failure'],
        ['id' => 73, 'status' => 'queued', 'app' => ['slug' => 'vercel']],
        ['id' => 74, 'status' => 'queued', 'head_branch' => 'yak/other'],
    ], [71 => 'acme/app', 72 => 'Acme/App']);
    $read = fn (): array => app(AppService::class)->latestCommitWorkflowRunsForBranch(1, 'acme/app', 'yak/x');

    expect($read())->toBe([
        ['id' => 1071, 'check_suite_id' => 71, 'workflow_id' => 5, 'head_sha' => 'abc', 'status' => 'in_progress', 'conclusion' => null, 'run_started_at' => '2026-05-04T10:00:00Z'],
        ['id' => 1072, 'check_suite_id' => 72, 'workflow_id' => 5, 'head_sha' => 'abc', 'status' => 'completed', 'conclusion' => 'failure', 'run_started_at' => '2026-05-04T10:00:00Z'],
    ]);

    // Where a run came from never changes, so the next read does not ask again.
    $read();
    expect(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/actions/runs/1071')))->toHaveCount(1);
});

it('leaves out the run of a fork with the same branch name and commit', function (array $listed, array $origins) {
    fakeWorkflowRunsAndSuites($listed, [['id' => 71, 'status' => 'completed', 'conclusion' => 'success'], ['id' => 72, 'status' => 'completed', 'conclusion' => 'failure']], $origins);

    expect(array_column(app(AppService::class)->latestCommitWorkflowRunsForBranch(1, 'acme/app', 'yak/x'), 'check_suite_id'))->toBe([71]);
})->with([
    'the list shows it' => [[['check_suite_id' => 72, 'status' => 'completed', 'head_repository' => ['full_name' => 'mallory/app']]], [71 => 'acme/app']],
    'the list leaves it out' => [[], [71 => 'acme/app', 72 => 'mallory/app']],
]);

it('never takes a suite of unknown origin as an answer', function () {
    fakeWorkflowRunsAndSuites([], [['id' => 71, 'status' => 'completed', 'conclusion' => 'success'], ['id' => 72, 'status' => 'queued']]);

    expect(app(AppService::class)->latestCommitWorkflowRunsForBranch(1, 'acme/app', 'yak/x'))->toHaveCount(1)->{0}->toMatchArray(['id' => 0, 'check_suite_id' => 72, 'status' => 'queued']);
});

it('cannot say how a commit did when a failed suite has an unknown origin', function () {
    fakeWorkflowRunsAndSuites([], [['id' => 71, 'status' => 'completed', 'conclusion' => 'action_required']]);

    app(AppService::class)->latestCommitWorkflowRunsForBranch(1, 'acme/app', 'yak/x');
})->throws(RuntimeException::class);

it('takes the newer answer of the list and the check suite', function (string $runStatus, string $suiteUpdatedAt, string $expected) {
    fakeWorkflowRunsAndSuites(
        [['check_suite_id' => 71, 'status' => $runStatus, 'updated_at' => '2026-05-04T10:05:00Z']],
        [['id' => 71, 'status' => 'completed', 'conclusion' => 'success', 'updated_at' => $suiteUpdatedAt]],
    );

    expect(app(AppService::class)->latestCommitWorkflowRunsForBranch(1, 'acme/app', 'yak/x'))->toHaveCount(1)->{0}->toMatchArray(['id' => 11, 'status' => $expected]);
})->with([
    'the list still shows a finished run as running' => ['in_progress', '2026-05-04T10:09:00Z', 'completed'],
    'the run started again after the suite ended' => ['queued', '2026-05-04T10:01:00Z', 'queued'],
    'the run waits for an approval' => ['waiting', '2026-05-04T10:09:00Z', 'waiting'],
]);
