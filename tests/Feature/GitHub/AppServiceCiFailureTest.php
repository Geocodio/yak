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
        'api.github.com/repos/acme/app/actions/runs*' => Http::response(['workflow_runs' => [$run + ['name' => 'CI', 'created_at' => '2026-05-03T10:00:00Z']]]),
    ]);

    expect(app(AppService::class)->latestCommitWorkflowRunsForBranch(1, 'acme/app', 'yak/x'))->toBe([$run]);
});
