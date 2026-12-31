<?php

use App\Channels\GitHub\AppService;
use App\Jobs\ProcessCIResultJob;
use App\Models\GitHubInstallationToken;
use App\Services\Threads\PullRequests\CiCheckDetails;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.app_bot_login_override', 'yak-app[bot]');
    GitHubInstallationToken::factory()->create(['installation_id' => 42]);
});

it('leaves the own review check out of the CI results, and keeps the same name from another app', function (string $name) {
    $run = fn (string $name, array $app, string $summary, string $status = 'completed', string $conclusion = 'failure'): array => [
        'name' => $name, 'status' => $status, 'conclusion' => $conclusion, 'html_url' => 'https://example.test/1', 'output' => ['summary' => $summary], ...$app,
    ];
    $otherApp = ['app' => ['id' => 5, 'slug' => 'other-ci']];
    $runs = [
        $run('tests', $otherApp, 'boom'),
        $run($name, ['app' => ['id' => 999, 'slug' => 'renamed']], 'own by id', 'in_progress'),
        $run($name, ['app' => ['id' => 1, 'slug' => 'yak-app']], 'own by slug', 'in_progress'),
        $run($name, [], 'without an app', 'in_progress'),
        $run($name, $otherApp, 'theirs', conclusion: 'success'),
        $run('yak / config', ['app' => ['id' => 999, 'slug' => 'yak-app']], 'config', conclusion: 'success'),
    ];
    Http::fake([
        'api.github.com/repos/acme/widgets/commits/abc/check-runs*' => Http::response(['total_count' => 6, 'check_runs' => $runs]),
        'api.github.com/repos/acme/widgets/commits/abc/status*' => Http::response(['total_count' => 0, 'statuses' => []]),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false]]]]]]),
    ]);
    $github = app(AppService::class);
    $kept = ['tests', $name, 'yak / config'];

    expect(array_column($github->listCheckRuns(42, 'acme/widgets', 'abc'), 'name'))->toBe($kept)
        ->and(array_column($github->getCheckRunSummaries(42, 'acme/widgets', 'abc'), 'name'))->toBe($kept)
        ->and(array_column($github->approvalEvidence(42, 'acme/widgets', 7, 'abc', 'main')['check_runs'], 'name'))->toBe($kept)
        ->and($github->allCheckRunsCompleted(42, 'acme/widgets', 'abc'))->toBeTrue()
        ->and($github->getFailedCheckRunOutput(42, 'acme/widgets', 'abc'))->toBe("## tests (https://example.test/1)\n\nboom");
})->with(['Yak check', 'Yak review']);

it('waits for an unfinished run of another app that has the name of the review check', function (string $name) {
    Http::fake(['api.github.com/repos/acme/widgets/commits/abc/check-runs*' => Http::response(['check_runs' => [
        ['name' => $name, 'status' => 'in_progress', 'app' => ['id' => 5, 'slug' => 'other-ci']],
    ]])]);

    expect(app(AppService::class)->allCheckRunsCompleted(42, 'acme/widgets', 'abc'))->toBeFalse();
})->with(['Yak check', 'Yak review']);

it('keeps only the newest check run per name, and a queued run counts as newest', function () {
    Http::fake(['api.github.com/repos/acme/app/commits/main/check-runs*' => Http::response(['check_runs' => [
        ['id' => 1, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'started_at' => '2026-12-01T10:00:00Z'],
        ['id' => 2, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'success', 'started_at' => '2026-12-03T10:00:00Z'],
        ['id' => 3, 'name' => 'lint', 'status' => 'completed', 'conclusion' => 'success', 'started_at' => '2026-12-03T10:00:00Z'],
        ['id' => 4, 'name' => 'lint', 'status' => 'queued', 'conclusion' => null, 'started_at' => null],
    ]])]);

    expect(array_column(app(AppService::class)->listCheckRuns(42, 'acme/app', 'main'), 'conclusion', 'name'))->toBe(['tests' => 'success', 'lint' => null]);
});

it('names every check that did not pass, not only the ones that failed', function () {
    $runs = array_map(
        fn (string $conclusion): array => ['name' => "check-{$conclusion}", 'conclusion' => $conclusion, 'html_url' => 'https://example.test/9', 'app' => ['id' => 1]],
        ['failure', 'cancelled', 'timed_out', 'action_required', 'success', 'skipped'],
    );
    Http::fake(['api.github.com/repos/acme/widgets/commits/abc/check-runs*' => Http::response(['check_runs' => $runs])]);

    $names = ProcessCIResultJob::failedCheckNames((string) app(AppService::class)->getFailedCheckRunOutput(42, 'acme/widgets', 'abc'));

    expect($names)->toBe(['check-failure', 'check-cancelled', 'check-timed_out', 'check-action_required']);
});

it('names the tests that failed far above the excerpt of a job log', function () {
    $log = implode("\n", ['   FAILED  Tests\Feature\OwnTest > it adds', ...array_fill(0, 200, 'more output'), '   FAILED  Tests\Feature\FlakyTest > it waits', '##[error]exit code 1']);
    Http::fake([
        'api.github.com/repos/acme/widgets/commits/abc/check-runs*' => Http::response(['check_runs' => [['id' => 8, 'name' => 'Tests', 'conclusion' => 'failure', 'html_url' => 'https://example.test/8', 'app' => ['slug' => 'github-actions']]]]),
        'api.github.com/repos/acme/widgets/actions/jobs/8/logs' => Http::response($log),
    ]);

    $output = (string) app(AppService::class)->getFailedCheckRunOutput(42, 'acme/widgets', 'abc');

    expect(CiCheckDetails::build([], $output)[0]['testClasses'])->toBe(['Tests\Feature\FlakyTest', 'Tests\Feature\OwnTest'])
        ->and(substr_count($output, 'FlakyTest'))->toBe(1)
        ->and(substr_count($output, 'more output'))->toBe(78);
});

it('clears the review threads for an approval only when all of them are there and resolved', function (?array $nodes, bool $hasNextPage, bool $isClear) {
    Http::fake([
        'api.github.com/repos/acme/api/commits/sha/check-runs*' => Http::response(['total_count' => 0, 'check_runs' => []]),
        'api.github.com/repos/acme/api/commits/sha/status*' => Http::response(['total_count' => 0, 'statuses' => []]),
        'api.github.com/graphql' => Http::response($nodes === null ? [] : [
            'data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => $nodes, 'pageInfo' => ['hasNextPage' => $hasNextPage]]]]],
        ]),
    ]);

    $evidence = app(AppService::class)->approvalEvidence(42, 'acme/api', 42, 'sha', 'main');

    expect($evidence['threads_clear'])->toBe($isClear)->and($evidence)->not->toHaveKey('dismiss_stale_reviews');
})->with([
    'all resolved' => [[['isResolved' => true]], false, true],
    'one unresolved' => [[['isResolved' => false], ['isResolved' => true]], false, false],
    'more pages' => [[], true, false],
    'no answer' => [null, false, false],
]);

it('patches a check run', function () {
    Http::fake(['api.github.com/repos/acme/widgets/check-runs/55' => Http::response(['id' => 55])]);

    expect(app(AppService::class)->updateCheckRun(42, 'acme/widgets', 55, ['status' => 'completed', 'conclusion' => 'neutral']))->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && $request['conclusion'] === 'neutral');
});

it('answers false and does not throw when a check run or review update fails', function (?int $status) {
    Http::fake(['api.github.com/repos/acme/widgets/*' => $status === null ? fn () => throw new ConnectionException('timed out') : Http::response('', $status)]);

    expect(app(AppService::class)->updateCheckRun(42, 'acme/widgets', 55, ['status' => 'in_progress']))->toBeFalse()
        ->and(app(AppService::class)->updatePullRequestReview(42, 'acme/widgets', 42, 77, 'New body.'))->toBeFalse();
})->with(['refusal' => 422, 'server error' => 500, 'lost connection' => null]);

it('creates a check run, or warns and returns null without the Checks permission', function () {
    Http::fake(['api.github.com/repos/acme/api/check-runs' => Http::sequence()->push(['id' => 42], 201)->push(['message' => 'Resource not accessible by integration'], 403)]);
    Log::spy();

    expect(app(AppService::class)->createCheckRun(42, 'acme/api', ['name' => 'yak / config']))->toBe(42)
        ->and(app(AppService::class)->createCheckRun(42, 'acme/api', ['name' => 'yak / config']))->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'Checks'))->once();
});
