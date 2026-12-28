<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Jobs\ProcessCIResultJob;
use App\Services\Threads\PullRequests\CiCheckDetails;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);

    config()->set('yak.channels.github.installation_id', 12345);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.app_bot_login_override', 'yak-app[bot]');

    $yakApp = ['id' => 999, 'slug' => 'yak-app'];
    $runs = [
        ['name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'html_url' => 'https://example.test/1', 'output' => ['title' => 'Tests failed', 'summary' => 'boom'], 'app' => ['id' => 1, 'slug' => 'circle-ci']],
        ['name' => 'Yak review', 'status' => 'in_progress', 'conclusion' => 'failure', 'html_url' => 'https://example.test/2', 'output' => ['title' => 'Reviewing', 'summary' => 'own'], 'app' => $yakApp],
        ['name' => 'Yak review', 'status' => 'completed', 'conclusion' => 'success', 'html_url' => 'https://example.test/3', 'app' => ['id' => 5, 'slug' => 'other-ci']],
        ['name' => 'yak / config', 'status' => 'completed', 'conclusion' => 'success', 'html_url' => 'https://example.test/4', 'app' => $yakApp],
    ];

    Http::swap(new Factory);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/widgets/commits/*/check-runs*' => Http::response(['check_runs' => $runs, 'total_count' => count($runs)]),
    ]);

    $this->github = app(GitHubAppService::class);
});

it('leaves Yak\'s own review check out of the check run list and keeps every other run', function () {
    $names = array_column($this->github->listCheckRuns(12345, 'acme/widgets', 'abc'), 'name');

    expect($names)->toBe(['tests', 'Yak review', 'yak / config'])
        ->and(array_column($this->github->listCheckRuns(12345, 'acme/widgets', 'abc'), 'status'))->toBe(['completed', 'completed', 'completed']);
});

it('leaves Yak\'s own review check out of the check run summaries', function () {
    expect(array_column($this->github->getCheckRunSummaries(12345, 'acme/widgets', 'abc'), 'name'))->toBe(['tests', 'Yak review', 'yak / config']);
});

it('leaves Yak\'s own review check out of the failed check output', function () {
    $output = $this->github->getFailedCheckRunOutput(12345, 'acme/widgets', 'abc');

    expect($output)->toContain('tests')->toContain('boom')->not->toContain('Reviewing')->not->toContain('own');
});

it('does not count Yak\'s own review check as an unfinished check run', function () {
    expect($this->github->allCheckRunsCompleted(12345, 'acme/widgets', 'abc'))->toBeTrue();
});

it('still waits for a run named like the review check from another app', function () {
    Http::swap(new Factory);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/widgets/commits/*/check-runs*' => Http::response(['check_runs' => [
            ['name' => 'Yak review', 'status' => 'in_progress', 'app' => ['id' => 5, 'slug' => 'other-ci']],
        ]]),
    ]);

    expect($this->github->allCheckRunsCompleted(12345, 'acme/widgets', 'abc'))->toBeFalse();
});

it('leaves Yak\'s own review check out of the approval evidence', function () {
    Http::swap(new Factory);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequest' => ['reviewThreads' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false]]]]]]),
        'api.github.com/repos/acme/widgets/commits/*/check-runs*' => Http::response(['total_count' => 2, 'check_runs' => [
            ['name' => 'Yak review', 'status' => 'in_progress', 'app' => ['id' => 999, 'slug' => 'yak-app']],
            ['name' => 'tests', 'status' => 'completed', 'conclusion' => 'success'],
        ]]),
        'api.github.com/repos/acme/widgets/commits/*/status*' => Http::response(['statuses' => [], 'total_count' => 0]),
    ]);

    expect(array_column($this->github->approvalEvidence(12345, 'acme/widgets', 7, 'abc', 'main')['check_runs'], 'name'))->toBe(['tests']);
});

it('names every check that did not pass, not only the ones that failed', function () {
    $runs = array_map(fn (string $conclusion): array => ['name' => "check-{$conclusion}", 'status' => 'completed', 'conclusion' => $conclusion, 'html_url' => 'https://example.test/9', 'app' => ['id' => 1, 'slug' => 'circle-ci']], ['failure', 'cancelled', 'timed_out', 'action_required', 'success', 'skipped']);
    Http::swap(new Factory);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/widgets/commits/*/check-runs*' => Http::response(['check_runs' => $runs]),
    ]);

    $names = ProcessCIResultJob::failedCheckNames((string) $this->github->getFailedCheckRunOutput(12345, 'acme/widgets', 'abc'));

    expect($names)->toBe(['check-failure', 'check-cancelled', 'check-timed_out', 'check-action_required']);
});

it('names the tests that failed far above the excerpt of a job log', function () {
    $log = implode("\n", ['   FAILED  Tests\Feature\OwnTest > it adds', ...array_fill(0, 200, 'more output'), '   FAILED  Tests\Feature\FlakyTest > it waits', '##[error]exit code 1']);
    Http::swap(new Factory);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/widgets/commits/*/check-runs*' => Http::response(['check_runs' => [['id' => 8, 'name' => 'Tests', 'conclusion' => 'failure', 'html_url' => 'https://example.test/8', 'app' => ['slug' => 'github-actions']]]]),
        'api.github.com/repos/acme/widgets/actions/jobs/8/logs' => Http::response($log),
    ]);

    $output = (string) $this->github->getFailedCheckRunOutput(12345, 'acme/widgets', 'abc');

    expect(CiCheckDetails::build([], $output)[0]['testClasses'])->toBe(['Tests\Feature\OwnTest', 'Tests\Feature\FlakyTest'])
        ->and(substr_count($output, 'FlakyTest'))->toBe(1)
        ->and(substr_count($output, 'more output'))->toBe(78);
});
