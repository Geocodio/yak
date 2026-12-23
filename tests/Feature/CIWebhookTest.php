<?php

use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Enums\ThreadOwnerSide;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Jobs\Threads\SettleCiFailureJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\CiJobFailure;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config()->set('yak.channels.github', array_merge(
        (array) config('yak.channels.github'),
        ['app_id' => '123', 'private_key' => 'key'],
    ));
});

/*
|--------------------------------------------------------------------------
| Helper Functions
|--------------------------------------------------------------------------
*/

/**
 * @param  array<string, mixed>  $payload
 */
function signGitHubPayload(array $payload, string $secret): string
{
    return 'sha256=' . hash_hmac('sha256', json_encode($payload), $secret);
}

function bootGitHubRoutes(): void
{
    (new ChannelServiceProvider(app()))->boot();
}

/*
|--------------------------------------------------------------------------
| GitHub CI Webhook — Route Registration
|--------------------------------------------------------------------------
*/

test('GitHub CI webhook route is always registered', function () {
    config()->set('yak.channels.github.webhook_secret', 'test-secret');
    bootGitHubRoutes();

    // Route exists — returns 403 because no valid signature
    $this->postJson('/webhooks/ci/github')->assertStatus(403);
});

/*
|--------------------------------------------------------------------------
| GitHub CI Webhook — Signature Verification
|--------------------------------------------------------------------------
*/

test('GitHub CI webhook rejects invalid signature', function () {
    config()->set('yak.channels.github.webhook_secret', 'test-secret');
    bootGitHubRoutes();

    $this->postJson('/webhooks/ci/github', [], [
        'X-Hub-Signature-256' => 'sha256=invalid',
        'X-GitHub-Event' => 'check_suite',
    ])->assertStatus(403);
});

/*
|--------------------------------------------------------------------------
| GitHub CI Webhook — check_suite.completed dispatches ProcessCIResultJob
|--------------------------------------------------------------------------
*/

test('GitHub check_suite.completed dispatches ProcessCIResultJob', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $secret = 'github-webhook-secret';
    config()->set('yak.channels.github.webhook_secret', $secret);
    bootGitHubRoutes();

    $repo = Repository::factory()->create([
        'slug' => 'org/my-repo',
        'ci_system' => 'github_actions',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/fix-login',
    ]);

    confirmBranchHead('org/my-repo', 'yak/fix-login', 'abc123');

    $payload = [
        'action' => 'completed',
        'check_suite' => [
            'head_branch' => 'yak/fix-login',
            'conclusion' => 'success',
            'head_sha' => 'abc123',
        ],
        'repository' => [
            'full_name' => 'org/my-repo',
        ],
    ];

    $signature = signGitHubPayload($payload, $secret);

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => $signature,
        'X-GitHub-Event' => 'check_suite',
    ])->assertOk()->assertWebhookJson(['ok' => true, 'dispatched' => true]);

    Queue::assertPushed(ProcessCIResultJob::class, function (ProcessCIResultJob $job) use ($task) {
        return $job->task->id === $task->id && $job->passed === true && $job->output === null;
    });
});

test('GitHub check_suite.completed reports to the newest task on a branch shared with a follow-up', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $secret = 'github-webhook-secret';
    config()->set('yak.channels.github.webhook_secret', $secret);
    bootGitHubRoutes();

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'ci_system' => 'github_actions',
    ]);

    $parent = YakTask::factory()->success()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/fix-login',
    ]);

    $followUp = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/fix-login',
        'parent_task_id' => $parent->id,
    ]);

    confirmBranchHead('org/my-repo', 'yak/fix-login', 'abc123');

    $payload = [
        'action' => 'completed',
        'check_suite' => [
            'head_branch' => 'yak/fix-login',
            'conclusion' => 'success',
            'head_sha' => 'abc123',
        ],
        'repository' => [
            'full_name' => 'org/my-repo',
        ],
    ];

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => signGitHubPayload($payload, $secret),
        'X-GitHub-Event' => 'check_suite',
    ])->assertOk()->assertWebhookJson(['ok' => true, 'dispatched' => true]);

    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => $job->task->id === $followUp->id);
});

test('GitHub check_suite.completed reports to the run waiting on CI, not a newer run that has not pushed', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $secret = 'github-webhook-secret';
    config()->set('yak.channels.github.webhook_secret', $secret);
    bootGitHubRoutes();

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'ci_system' => 'github_actions',
    ]);

    $pushed = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/fix-login',
    ]);

    YakTask::factory()->running()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/fix-login',
        'parent_task_id' => $pushed->id,
    ]);

    confirmBranchHead('org/my-repo', 'yak/fix-login', 'abc123');

    $payload = [
        'action' => 'completed',
        'check_suite' => [
            'head_branch' => 'yak/fix-login',
            'conclusion' => 'success',
            'head_sha' => 'abc123',
        ],
        'repository' => [
            'full_name' => 'org/my-repo',
        ],
    ];

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => signGitHubPayload($payload, $secret),
        'X-GitHub-Event' => 'check_suite',
    ])->assertOk()->assertWebhookJson(['ok' => true, 'dispatched' => true]);

    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => $job->task->id === $pushed->id);
});

test('GitHub check_suite.completed with failure fetches check_run output from API', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $secret = 'github-webhook-secret';
    config()->set('yak.channels.github.webhook_secret', $secret);
    config()->set('yak.channels.github.installation_id', 12345);
    bootGitHubRoutes();

    // Pre-populate a cached installation token so we skip JWT generation
    GitHubInstallationToken::create([
        'installation_id' => 12345,
        'token' => 'ghs_fake',
        'expires_at' => now()->addHour(),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'ci_system' => 'github_actions',
    ]);

    $task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/fix-auth',
    ]);

    Http::fake([
        'https://api.github.com/repos/org/my-repo/commits/def456/check-runs*' => Http::response([
            'check_runs' => [
                [
                    'name' => 'tests',
                    'conclusion' => 'failure',
                    'html_url' => 'https://github.com/org/my-repo/runs/1',
                    'output' => [
                        'title' => '3 tests failed',
                        'summary' => 'AuthTest::testLogin failed on line 42',
                        'text' => 'Expected: true, Actual: false',
                    ],
                ],
                [
                    'name' => 'lint',
                    'conclusion' => 'success',
                ],
            ],
        ]),
    ]);

    confirmBranchHead('org/my-repo', 'yak/fix-auth', 'def456');

    $payload = [
        'action' => 'completed',
        'check_suite' => [
            'head_branch' => 'yak/fix-auth',
            'conclusion' => 'failure',
            'head_sha' => 'def456',
        ],
        'repository' => [
            'full_name' => 'org/my-repo',
        ],
    ];

    $signature = signGitHubPayload($payload, $secret);

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => $signature,
        'X-GitHub-Event' => 'check_suite',
    ])->assertOk();

    Queue::assertPushed(ProcessCIResultJob::class, function (ProcessCIResultJob $job) use ($task) {
        return $job->task->id === $task->id
            && $job->passed === false
            && str_contains((string) $job->output, 'tests')
            && str_contains((string) $job->output, '3 tests failed')
            && str_contains((string) $job->output, 'AuthTest::testLogin failed')
            && ! str_contains((string) $job->output, 'lint'); // passed runs excluded
    });
});

/*
|--------------------------------------------------------------------------
| GitHub CI Webhook — failed jobs get one re-run before counting
|--------------------------------------------------------------------------
*/

function setUpFailingGitHubActionsTask(): YakTask
{
    Http::preventStrayRequests();
    config()->set('yak.channels.github.webhook_secret', 'github-webhook-secret');
    config()->set('yak.channels.github.installation_id', 12345);
    bootGitHubRoutes();

    GitHubInstallationToken::create([
        'installation_id' => 12345,
        'token' => 'ghs_fake',
        'expires_at' => now()->addHour(),
    ]);

    Repository::factory()->create([
        'slug' => 'org/my-repo',
        'ci_system' => 'github_actions',
    ]);

    confirmBranchHead('org/my-repo', 'yak/fix-flake', 'abc123');

    return YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/my-repo',
        'branch_name' => 'yak/fix-flake',
    ]);
}

function postFailedCheckSuite(): TestResponse
{
    $payload = [
        'action' => 'completed',
        'check_suite' => [
            'head_branch' => 'yak/fix-flake',
            'conclusion' => 'failure',
            'head_sha' => 'abc123',
        ],
        'repository' => ['full_name' => 'org/my-repo'],
    ];

    return test()->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => signGitHubPayload($payload, 'github-webhook-secret'),
        'X-GitHub-Event' => 'check_suite',
    ]);
}

/**
 * @return array<string, mixed>
 */
function workflowRunsResponse(int $runAttempt): array
{
    return ['workflow_runs' => [
        ['id' => 77, 'name' => 'CI', 'status' => 'completed', 'conclusion' => 'failure', 'run_attempt' => $runAttempt],
        ['id' => 78, 'name' => 'Lint', 'status' => 'completed', 'conclusion' => 'success', 'run_attempt' => 1],
    ]];
}

test('a first failed attempt re-runs the failed jobs instead of reporting the failure', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $task = setUpFailingGitHubActionsTask();

    Http::fake([
        'https://api.github.com/repos/org/my-repo/actions/runs/77/rerun-failed-jobs' => Http::response([], 201),
        'https://api.github.com/repos/org/my-repo/actions/runs*' => Http::response(workflowRunsResponse(runAttempt: 1)),
        'https://api.github.com/repos/org/my-repo/commits/*/check-runs*' => Http::response(['check_runs' => []]),
    ]);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/actions/runs/77/rerun-failed-jobs'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/actions/runs/78/'));

    expect(TaskLog::where('yak_task_id', $task->id)->where('message', 'like', 'CI failed, re-running%')->exists())->toBeTrue();
});

/**
 * Fakes a failed first attempt of the `tests` check on a branch `$behindBy` commits behind its default branch.
 *
 * @param  array<string, ?string>  $defaultChecks  check name => conclusion on the default branch, null while it runs
 */
function fakeFailureNextToDefaultBranch(string $repoSlug, int $behindBy, int $compareStatus = 200, array $defaultChecks = ['tests' => 'success']): void
{
    $checkRuns = fn (array $checks): array => ['check_runs' => array_map(fn (string $name, ?string $conclusion): array => [
        'id' => 1,
        'app' => ['slug' => 'github-actions'],
        'name' => $name,
        'conclusion' => $conclusion,
        'html_url' => "https://github.com/{$repoSlug}/runs/1",
        'output' => ['title' => null, 'summary' => null, 'text' => null],
    ], array_keys($checks), array_values($checks))];

    Http::fake([
        "https://api.github.com/repos/{$repoSlug}/actions/jobs/1/logs" => Http::response("npm error\n"),
        "https://api.github.com/repos/{$repoSlug}/actions/runs/77/rerun-failed-jobs" => Http::response([], 201),
        "https://api.github.com/repos/{$repoSlug}/actions/runs*" => Http::response(workflowRunsResponse(runAttempt: 1)),
        "https://api.github.com/repos/{$repoSlug}/commits/main/check-runs*" => Http::response($checkRuns($defaultChecks)),
        "https://api.github.com/repos/{$repoSlug}/commits/*/check-runs*" => Http::response($checkRuns(['tests' => 'failure'])),
        "https://api.github.com/repos/{$repoSlug}/compare/*" => Http::response(['behind_by' => $behindBy], $compareStatus),
        "https://api.github.com/repos/{$repoSlug}/branches/main" => Http::response(['commit' => ['sha' => 'def456']]),
    ]);
}

test('a failure on a branch behind a passing default branch is reported without a re-run', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    setUpFailingGitHubActionsTask();
    fakeFailureNextToDefaultBranch('org/my-repo', behindBy: 2);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['dispatched' => true]);

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/rerun-failed-jobs'));
    Queue::assertPushed(ProcessCIResultJob::class);
});

test('the reads that decide about the re-run give up before the webhook job does', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $task = setUpFailingGitHubActionsTask();
    $task->update(['default_branch_synced_sha' => 'abc123']);
    fakeFailureNextToDefaultBranch('org/my-repo', behindBy: 2);
    $timeouts = [];
    Http::fake(function ($request, array $options) use (&$timeouts) {
        if (preg_match('#/(check-runs|compare/|branches/main)#', $request->url()) === 1) {
            $timeouts[] = $options['timeout'];
        }
    });

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);

    expect($timeouts)->toBe([3, 3, 3, 3, 3, 3]);
});

test('a failure on a branch current with the default branch still gets its re-run', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    setUpFailingGitHubActionsTask();
    fakeFailureNextToDefaultBranch('org/my-repo', behindBy: 0);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

test('a failure still gets its re-run when the comparison with the default branch cannot be read', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    setUpFailingGitHubActionsTask();
    fakeFailureNextToDefaultBranch('org/my-repo', behindBy: 2, compareStatus: 500);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

test('a stale branch keeps its re-run unless the default branch passed the failing check', function (array $defaultChecks) {
    Queue::fake()->except(ProcessWebhookJob::class);
    setUpFailingGitHubActionsTask();
    fakeFailureNextToDefaultBranch('org/my-repo', behindBy: 2, defaultChecks: $defaultChecks);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);
})->with([
    'the default branch never ran it' => [['lint' => 'success']],
    'it still runs on the default branch' => [['tests' => null, 'lint' => 'success']],
    'the default branch has no checks' => [[]],
]);

test('a stale branch keeps its re-run once the default branch head was synced', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $task = setUpFailingGitHubActionsTask();
    // confirmBranchHead() answers every branch of this repository with the same commit.
    $task->update(['default_branch_synced_sha' => 'abc123']);
    fakeFailureNextToDefaultBranch('org/my-repo', behindBy: 2);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);
});

/**
 * A sibling changes repo of a thread, on a branch behind its default branch.
 */
function staleThreadRepository(): ThreadRepository
{
    setUpFailingGitHubActionsTask();
    Repository::factory()->create(['slug' => 'org/other-repo', 'ci_system' => 'github_actions', 'default_branch' => 'main']);
    $row = ThreadRepository::factory()->changes()->withPullRequest(7)->create(['repo' => 'org/other-repo', 'branch' => 'yak/fix-flake']);
    YakTask::factory()->create(['thread_id' => $row->thread_id]);
    fakeFailureNextToDefaultBranch('org/other-repo', behindBy: 2);

    return $row;
}

function postFailedThreadRepositoryCheckSuite(): TestResponse
{
    $payload = [
        'action' => 'completed',
        'check_suite' => ['head_branch' => 'yak/fix-flake', 'conclusion' => 'failure', 'head_sha' => 'abc123', 'pull_requests' => [['number' => 7]]],
        'repository' => ['full_name' => 'org/other-repo'],
    ];

    return test()->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => signGitHubPayload($payload, 'github-webhook-secret'),
        'X-GitHub-Event' => 'check_suite',
    ]);
}

test('a stale thread repository branch keeps its re-run once the default branch head was synced', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $row = staleThreadRepository();
    Cache::add("default-branch-sync:{$row->id}:def456", true);

    postFailedThreadRepositoryCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);
});

test('a failure on a stale thread repository branch is not re-run', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    staleThreadRepository();

    postFailedThreadRepositoryCheckSuite()->assertOk()->assertWebhookJson(['dispatched' => true]);

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/rerun-failed-jobs'));
    Queue::assertPushed(SettleCiFailureJob::class);
});

test('a stale branch of a device-owned thread keeps its re-run', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $task = setUpFailingGitHubActionsTask();
    $task->update(['thread_id' => Thread::factory()->create(['owner_side' => ThreadOwnerSide::Device])->id]);
    fakeFailureNextToDefaultBranch('org/my-repo', behindBy: 2);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);
});

test('a stale thread repository branch of a device-owned thread keeps its re-run', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $row = staleThreadRepository();
    Thread::query()->withoutGlobalScopes()->whereKey($row->thread_id)->update(['owner_side' => ThreadOwnerSide::Device]);

    postFailedThreadRepositoryCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);
});

test('a stale branch keeps its re-run while a run still works it', function (array $newerRun, array $reporting) {
    Queue::fake()->except(ProcessWebhookJob::class);
    $task = setUpFailingGitHubActionsTask();
    YakTask::query()->whereKey($task->id)->update($reporting);

    if ($newerRun !== []) {
        YakTask::factory()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/fix-flake', 'parent_task_id' => $task->id, ...$newerRun]);
    }

    fakeFailureNextToDefaultBranch('org/my-repo', behindBy: 2);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);
})->with([
    'the run that pushed' => [[], ['status' => TaskStatus::Running]],
    'a newer run' => [['status' => TaskStatus::Running], []],
]);

test('a duplicate failure event while the re-run is pending is not reported', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    setUpFailingGitHubActionsTask();

    Http::fake([
        'https://api.github.com/repos/org/my-repo/actions/runs/77/rerun-failed-jobs' => Http::response([], 201),
        'https://api.github.com/repos/org/my-repo/actions/runs*' => Http::response(workflowRunsResponse(runAttempt: 1)),
        'https://api.github.com/repos/org/my-repo/commits/*/check-runs*' => Http::response(['check_runs' => []]),
    ]);

    postFailedCheckSuite()->assertOk();
    postFailedCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/rerun-failed-jobs')))->toHaveCount(1);
});

test('a failed re-run reports the failure with the job log excerpt', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $task = setUpFailingGitHubActionsTask();

    $log = implode("\n", [
        '2026-09-30T08:40:01.0000000Z ##[group]Run php artisan test tests/Browser',
        '2026-09-30T08:40:59.0000000Z FAILED  Tests\\Browser\\LoginTest > it logs in',
        '2026-09-30T08:40:59.1000000Z Timed out waiting for [data-testid=dashboard]',
        '2026-09-30T08:41:00.0000000Z ##[error]Process completed with exit code 1.',
        '2026-09-30T08:41:01.0000000Z ##[group]Run docker compose down -v',
        '2026-09-30T08:41:05.0000000Z Container removed',
    ]);

    Http::fake([
        'https://api.github.com/repos/org/my-repo/actions/runs*' => Http::response(workflowRunsResponse(runAttempt: 2)),
        'https://api.github.com/repos/org/my-repo/actions/jobs/555/logs' => Http::response($log),
        'https://api.github.com/repos/org/my-repo/commits/abc123/check-runs*' => Http::response(['check_runs' => [[
            'id' => 555,
            'name' => 'Test (Browser)',
            'conclusion' => 'failure',
            'html_url' => 'https://github.com/org/my-repo/actions/runs/77/job/555',
            'app' => ['slug' => 'github-actions'],
            'output' => ['title' => null, 'summary' => null, 'text' => null],
        ]]]),
    ]);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['dispatched' => true]);

    Http::assertNotSent(fn ($request) => $request->method() === 'POST');
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => $job->task->is($task)
        && str_contains((string) $job->output, '## Test (Browser)')
        && str_contains((string) $job->output, 'Timed out waiting for [data-testid=dashboard]')
        && str_contains((string) $job->output, '##[error]Process completed with exit code 1.')
        && ! str_contains((string) $job->output, 'Container removed')
        && ! str_contains((string) $job->output, '2026-09-30T08:40'));
});

test('a re-run GitHub refuses falls through to reporting the failure', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    setUpFailingGitHubActionsTask();

    Http::fake([
        'https://api.github.com/repos/org/my-repo/actions/runs/77/rerun-failed-jobs' => Http::response(['message' => 'Forbidden'], 403),
        'https://api.github.com/repos/org/my-repo/actions/runs*' => Http::response(workflowRunsResponse(runAttempt: 1)),
        'https://api.github.com/repos/org/my-repo/commits/*/check-runs*' => Http::response(['check_runs' => []]),
    ]);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['dispatched' => true]);

    Queue::assertPushed(ProcessCIResultJob::class);
});

/*
|--------------------------------------------------------------------------
| GitHub CI Webhook — Non-yak branch ignored
|--------------------------------------------------------------------------
*/

test('GitHub CI webhook ignores non-yak branches', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $secret = 'github-webhook-secret';
    config()->set('yak.channels.github.webhook_secret', $secret);
    bootGitHubRoutes();

    $payload = [
        'action' => 'completed',
        'check_suite' => [
            'head_branch' => 'feature/my-feature',
            'conclusion' => 'success',
        ],
        'repository' => [
            'full_name' => 'org/my-repo',
        ],
    ];

    $signature = signGitHubPayload($payload, $secret);

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => $signature,
        'X-GitHub-Event' => 'check_suite',
    ])->assertOk()->assertWebhookJson(['skipped' => 'not a yak branch']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

/*
|--------------------------------------------------------------------------
| GitHub CI Webhook — Wrong CI system ignored
|--------------------------------------------------------------------------
*/

test('GitHub CI webhook ignores task when repo uses different CI system', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $secret = 'github-webhook-secret';
    config()->set('yak.channels.github.webhook_secret', $secret);
    bootGitHubRoutes();

    Repository::factory()->create([
        'slug' => 'org/drone-repo',
        'ci_system' => 'drone',
    ]);

    YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/drone-repo',
        'branch_name' => 'yak/fix-drone-thing',
    ]);

    $payload = [
        'action' => 'completed',
        'check_suite' => [
            'head_branch' => 'yak/fix-drone-thing',
            'conclusion' => 'success',
        ],
        'repository' => [
            'full_name' => 'org/drone-repo',
        ],
    ];

    $signature = signGitHubPayload($payload, $secret);

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => $signature,
        'X-GitHub-Event' => 'check_suite',
    ])->assertOk()->assertWebhookJson(['skipped' => 'wrong CI system']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

/*
|--------------------------------------------------------------------------
| GitHub CI Webhook -- per-check details stored on the thread repository row
|--------------------------------------------------------------------------
*/

/**
 * @return array<string, mixed>
 */
function checkRunsWithOneFailure(): array
{
    return ['check_runs' => [
        [
            'id' => 1,
            'name' => 'tests',
            'conclusion' => 'failure',
            'html_url' => 'https://github.com/org/my-repo/runs/1',
            'started_at' => '2026-11-11T10:00:00Z',
            'completed_at' => '2026-11-11T10:02:05Z',
            'output' => ['title' => '3 tests failed', 'summary' => 'AuthTest::testLogin failed', 'text' => null],
        ],
        ['id' => 2, 'name' => 'lint', 'conclusion' => 'success', 'started_at' => '2026-11-11T10:00:00Z', 'completed_at' => '2026-11-11T10:00:30Z'],
    ]];
}

test('a failed check_suite stores each check on the primary thread repository row', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    $task = setUpFailingGitHubActionsTask();
    $thread = Thread::factory()->create();
    $task->update(['thread_id' => $thread->id]);
    $row = ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'org/my-repo']);

    Http::fake([
        'https://api.github.com/repos/org/my-repo/actions/runs*' => Http::response(workflowRunsResponse(runAttempt: 2)),
        'https://api.github.com/repos/org/my-repo/commits/abc123/check-runs*' => Http::response(checkRunsWithOneFailure()),
    ]);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['dispatched' => true]);

    $checks = collect($row->refresh()->ci_checks)->keyBy('name');

    expect($checks)->toHaveCount(2)
        ->and($checks['tests']['state'])->toBe('failing')
        ->and($checks['tests']['durationSeconds'])->toBe(125)
        ->and($checks['tests']['url'])->toBe('https://github.com/org/my-repo/runs/1')
        ->and($checks['tests']['excerpt'])->toContain('3 tests failed')->toContain('AuthTest::testLogin failed')
        ->and($checks['lint']['state'])->toBe('passing')
        ->and($checks['lint']['excerpt'])->toBeNull();
});

test('a failed check_suite on a sibling changes repo stores its checks on that row', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    setUpFailingGitHubActionsTask();
    Repository::factory()->create(['slug' => 'org/other-repo', 'ci_system' => 'github_actions']);
    $row = ThreadRepository::factory()->changes()->withPullRequest(7)->create(['repo' => 'org/other-repo', 'branch' => 'yak/fix-flake']);

    Http::fake([
        'https://api.github.com/repos/org/other-repo/actions/runs*' => Http::response(workflowRunsResponse(runAttempt: 2)),
        'https://api.github.com/repos/org/other-repo/commits/abc123/check-runs*' => Http::response(checkRunsWithOneFailure()),
    ]);

    $payload = [
        'action' => 'completed',
        'check_suite' => ['head_branch' => 'yak/fix-flake', 'conclusion' => 'failure', 'head_sha' => 'abc123', 'pull_requests' => [['number' => 7]]],
        'repository' => ['full_name' => 'org/other-repo'],
    ];

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => signGitHubPayload($payload, 'github-webhook-secret'),
        'X-GitHub-Event' => 'check_suite',
    ])->assertOk()->assertWebhookJson(['dispatched' => true]);

    $checks = collect($row->refresh()->ci_checks)->keyBy('name');

    expect($checks['tests']['state'])->toBe('failing')
        ->and($checks['tests']['excerpt'])->toContain('3 tests failed')
        ->and($checks['lint']['state'])->toBe('passing');
});

test('a failed check_suite on a changes repo asks GitHub for the required checks in a job, not in the request', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::preventStrayRequests();
    config()->set('yak.channels.github.installation_id', 99);
    setUpFailingGitHubActionsTask();
    $repository = Repository::factory()->create(['slug' => 'org/other-repo', 'ci_system' => 'github_actions', 'default_branch' => 'main']);
    $row = ThreadRepository::factory()->changes()->withPullRequest(7)->create(['repo' => 'org/other-repo', 'branch' => 'yak/fix-flake', 'sandbox_path' => '/workspace/other']);

    Http::fake([
        'https://api.github.com/repos/org/other-repo/actions/runs*' => Http::response(workflowRunsResponse(runAttempt: 2)),
        'https://api.github.com/repos/org/other-repo/commits/abc123/check-runs*' => Http::response(['check_runs' => [
            ['id' => 1, 'name' => 'tests', 'conclusion' => 'success', 'html_url' => 'https://github.com/org/other-repo/runs/1'],
            ['id' => 2, 'name' => 'lint', 'conclusion' => 'failure', 'html_url' => 'https://github.com/org/other-repo/runs/2', 'output' => ['title' => 'lint failed', 'summary' => 'style', 'text' => null]],
        ]]),
    ]);

    $payload = [
        'action' => 'completed',
        'check_suite' => ['head_branch' => 'yak/fix-flake', 'conclusion' => 'failure', 'head_sha' => 'abc123', 'pull_requests' => [['number' => 7]]],
        'repository' => ['full_name' => 'org/other-repo'],
    ];

    $this->postJson('/webhooks/ci/github', $payload, ['X-Hub-Signature-256' => signGitHubPayload($payload, 'github-webhook-secret'), 'X-GitHub-Event' => 'check_suite'])->assertOk();

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/branches/') || str_contains($request->url(), '/pulls/') || str_contains($request->url(), '/rules/'));
    Queue::assertPushed(SettleCiFailureJob::class);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);

    $github = $this->mock(AppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(['base' => ['ref' => 'main']]);
    $github->shouldReceive('requiredStatusChecks')->andReturn(['present' => true, 'names' => ['tests']]);
    Queue::pushed(SettleCiFailureJob::class)->each(fn ($job) => app()->call([$job, 'handle']));

    Queue::assertNotPushed(RetryRepositoryCiJob::class);
    expect($row->refresh()->ci_status)->toBe('passing');
});

test('GitHub check_suite.completed of Yak\'s own app is not a CI result', function () {
    Queue::fake()->except(ProcessWebhookJob::class);

    $secret = 'github-webhook-secret';
    config()->set('yak.channels.github.webhook_secret', $secret);
    bootGitHubRoutes();

    Repository::factory()->create(['slug' => 'org/my-repo', 'ci_system' => 'github_actions']);
    YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/fix-login']);

    $payload = [
        'action' => 'completed',
        'check_suite' => [
            'head_branch' => 'yak/fix-login',
            'conclusion' => 'neutral',
            'head_sha' => 'abc123',
            'app' => ['id' => 123, 'slug' => 'yak-app'],
        ],
        'repository' => ['full_name' => 'org/my-repo'],
    ];

    $this->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => signGitHubPayload($payload, $secret),
        'X-GitHub-Event' => 'check_suite',
    ])->assertOk()->assertWebhookJson(['ok' => true, 'skipped' => 'check suite of Yak itself']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

test('a failure the default branch has now is not repeated', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    setUpFailingGitHubActionsTask();
    fakeFailureNextToDefaultBranch('org/my-repo', behindBy: 0, defaultChecks: ['tests' => 'failure']);

    postFailedCheckSuite()->assertOk()->assertWebhookJson(['dispatched' => true]);

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/rerun-failed-jobs'));
    Queue::assertPushed(ProcessCIResultJob::class);
});

test('a failed job is repeated unless its failed tests are the ones failing on the default branch', function (string $failedOnBranch, bool $isRepeated, array $defaultChecks) {
    Queue::fake()->except(ProcessWebhookJob::class);
    setUpFailingGitHubActionsTask();
    CiJobFailure::factory()->create(['repo' => 'org/my-repo', 'branch' => 'main', 'job_name' => 'tests', 'test_names' => ['Tests\Feature\MoneyTest > it rounds']]);
    Http::fake(['https://api.github.com/repos/org/my-repo/actions/jobs/1/logs' => Http::response("  FAILED  {$failedOnBranch}\n  Tests:    1 failed\n")]);
    fakeFailureNextToDefaultBranch('org/my-repo', behindBy: 0, defaultChecks: $defaultChecks);

    postFailedCheckSuite()->assertOk();

    $sent = Http::recorded(fn ($request) => str_ends_with($request->url(), '/rerun-failed-jobs'))->isNotEmpty();
    expect($sent)->toBe($isRepeated);
})->with([
    'the same test, default still running' => ['Tests\Feature\MoneyTest > it rounds', false, ['tests' => null]],
    'another test in the same job' => ['Tests\Feature\MoneyTest > it adds', true, ['tests' => 'failure']],
    'the default branch passes the job again' => ['Tests\Feature\MoneyTest > it rounds', true, ['tests' => 'success']],
]);

test('a test failing on the default branch is not repeated when a split run puts it in another job', function () {
    Queue::fake()->except(ProcessWebhookJob::class);
    setUpFailingGitHubActionsTask();
    CiJobFailure::factory()->create(['repo' => 'org/my-repo', 'branch' => 'main', 'job_name' => 'tests 3', 'test_names' => ['Tests\Feature\MoneyTest > it rounds']]);
    Http::fake(['https://api.github.com/repos/org/my-repo/actions/jobs/1/logs' => Http::response("  FAILED  Tests\\Feature\\MoneyTest > it rounds\n  Tests:    1 failed\n")]);
    fakeFailureNextToDefaultBranch('org/my-repo', behindBy: 0, defaultChecks: ['tests' => 'success', 'tests 3' => 'failure']);

    postFailedCheckSuite()->assertOk();

    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/rerun-failed-jobs'));
});
