<?php

use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Enums\ThreadOwnerSide;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Jobs\Threads\SettleCiFailureJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\CiJobFailure;
use App\Models\Repository;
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
        ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'github-webhook-secret'],
    ));
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except(ProcessWebhookJob::class);
});

/** @param  array<string, mixed>  $suite */
function tasksG2CheckSuite(string $branch, string $conclusion = 'failure', array $suite = [], string $repository = 'org/my-repo'): TestResponse
{
    $payload = [
        'action' => 'completed',
        'check_suite' => ['head_branch' => $branch, 'conclusion' => $conclusion, 'head_sha' => 'abc123', ...$suite],
        'repository' => ['full_name' => $repository],
    ];

    return test()->postJson('/webhooks/ci/github', $payload, [
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'github-webhook-secret'),
        'X-GitHub-Event' => 'check_suite',
    ]);
}

/** A repository whose branch `yak/fix` GitHub reports at commit abc123, with a task that waits for CI. */
function tasksG2WaitingTask(string $branch = 'yak/fix'): YakTask
{
    Repository::factory()->create(['slug' => 'org/my-repo', 'ci_system' => 'github_actions', 'default_branch' => 'main']);
    confirmBranchHead('org/my-repo', $branch, 'abc123');

    return YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => $branch]);
}

/** @return array<string, mixed> */
function tasksG2WorkflowRuns(int $attempt): array
{
    return ['workflow_runs' => [
        ['id' => 77, 'name' => 'CI', 'status' => 'completed', 'conclusion' => 'failure', 'run_attempt' => $attempt],
        ['id' => 78, 'name' => 'Lint', 'status' => 'completed', 'conclusion' => 'success', 'run_attempt' => 1],
    ]];
}

/** @param  list<array<string, mixed>>  $checkRuns */
function tasksG2FakeRuns(int $attempt, array $checkRuns = [], int $rerunStatus = 201, string $repository = 'org/my-repo'): void
{
    Http::fake([
        "https://api.github.com/repos/{$repository}/actions/runs/77/rerun-failed-jobs" => Http::response([], $rerunStatus),
        "https://api.github.com/repos/{$repository}/actions/runs*" => Http::response(tasksG2WorkflowRuns($attempt)),
        "https://api.github.com/repos/{$repository}/commits/*/check-runs*" => Http::response(['check_runs' => array_map(
            fn (array $run): array => [...['html_url' => "https://github.com/{$repository}/runs/1", 'output' => ['title' => null, 'summary' => null, 'text' => null]], ...$run],
            $checkRuns,
        )]),
        "https://api.github.com/repos/{$repository}/compare/*" => Http::response(['behind_by' => 0]),
        "https://api.github.com/repos/{$repository}/commits/*/status*" => Http::response(['statuses' => []]),
    ]);
}

/**
 * A failed first attempt of the `tests` check on a branch `$behindBy` commits behind its default branch.
 *
 * @param  array<string, ?string>  $defaultChecks  check name => conclusion on the default branch, null while it runs
 */
function tasksG2FakeStaleBranch(int $behindBy = 2, array $defaultChecks = ['tests' => 'success'], int $compareStatus = 200, string $repository = 'org/my-repo'): void
{
    $checkRuns = fn (array $checks): array => ['check_runs' => array_map(
        fn (string $name, ?string $conclusion): array => ['id' => 1, 'app' => ['slug' => 'github-actions'], 'name' => $name, 'conclusion' => $conclusion, 'html_url' => "https://github.com/{$repository}/runs/1", 'output' => ['title' => null, 'summary' => null, 'text' => null]],
        array_keys($checks),
        array_values($checks),
    )];

    Http::fake([
        "https://api.github.com/repos/{$repository}/actions/jobs/1/logs" => Http::response("npm error\n"),
        "https://api.github.com/repos/{$repository}/actions/runs/77/rerun-failed-jobs" => Http::response([], 201),
        "https://api.github.com/repos/{$repository}/actions/runs*" => Http::response(tasksG2WorkflowRuns(1)),
        "https://api.github.com/repos/{$repository}/commits/main/check-runs*" => Http::response($checkRuns($defaultChecks)),
        "https://api.github.com/repos/{$repository}/commits/*/check-runs*" => Http::response($checkRuns(['tests' => 'failure'])),
        "https://api.github.com/repos/{$repository}/compare/*" => Http::response(['behind_by' => $behindBy], $compareStatus),
        "https://api.github.com/repos/{$repository}/branches/main" => Http::response(['commit' => ['sha' => 'def456']]),
        "https://api.github.com/repos/{$repository}/commits/*/status*" => Http::response(['statuses' => []]),
    ]);
}

/** A second changes repo of a thread, on a branch behind its default branch. */
function tasksG2SiblingRepository(): ThreadRepository
{
    tasksG2WaitingTask();
    Repository::factory()->create(['slug' => 'org/other-repo', 'ci_system' => 'github_actions', 'default_branch' => 'main']);
    $row = ThreadRepository::factory()->changes()->withPullRequest(7)->create(['repo' => 'org/other-repo', 'branch' => 'yak/fix']);
    YakTask::factory()->create(['thread_id' => $row->thread_id]);

    return $row;
}

function tasksG2SiblingCheckSuite(): TestResponse
{
    return tasksG2CheckSuite('yak/fix', suite: ['pull_requests' => [['number' => 7]]], repository: 'org/other-repo');
}

function tasksG2WasRerun(): bool
{
    return Http::recorded(fn ($request) => str_ends_with($request->url(), '/rerun-failed-jobs'))->isNotEmpty();
}

test('both webhook addresses refuse a request without a valid signature', function (string $address) {
    $this->postJson($address, [], ['X-Hub-Signature-256' => 'sha256=invalid', 'X-GitHub-Event' => 'check_suite'])->assertStatus(403);
    $this->postJson($address)->assertStatus(403);
})->with(['/webhooks/ci/github', '/webhooks/github']);

test('a passed check suite reaches the run that waits for CI on the branch', function (?TaskStatus $newer, bool $isForNewer) {
    $task = tasksG2WaitingTask();
    Http::fake(['https://api.github.com/repos/org/my-repo/commits/abc123/*' => Http::response(['check_runs' => [], 'statuses' => [], 'check_suites' => []])]);
    $other = $newer === null ? null : YakTask::factory()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/fix', 'parent_task_id' => $task->id, 'status' => $newer]);

    tasksG2CheckSuite('yak/fix', 'success')->assertOk()->assertWebhookJson(['ok' => true, 'dispatched' => true]);

    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => $job->task->id === ($isForNewer ? $other : $task)->id
        && $job->passed === true && $job->output === null && $job->commitSha === 'abc123');
})->with([
    'the only run' => [null, false],
    'a follow-up that waits too' => [TaskStatus::AwaitingCi, true],
    'not a newer run that has not pushed' => [TaskStatus::Running, false],
    'not a newer run that finished' => [TaskStatus::Success, false],
]);

test('a check suite that is no CI result of a Yak branch is skipped', function (string $branch, string $ciSystem, array $suite, string $reason) {
    Repository::factory()->create(['slug' => 'org/my-repo', 'ci_system' => $ciSystem]);
    YakTask::factory()->awaitingCi()->create(['repo' => 'org/my-repo', 'branch_name' => $branch]);

    tasksG2CheckSuite($branch, 'success', $suite)->assertOk()->assertWebhookJson(['skipped' => $reason]);

    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([
    'a branch of a person' => ['feature/my-feature', 'github_actions', [], 'not a yak branch'],
    'a repository on another CI' => ['yak/fix', 'drone', [], 'wrong CI system'],
    "Yak's own check" => ['yak/fix', 'github_actions', ['app' => ['id' => 123, 'slug' => 'yak-app']], 'check suite of Yak itself'],
]);

test('a check suite of an unregistered repository, or one without a commit, still gets its own answer', function () {
    tasksG2CheckSuite('feature/x', 'success', repository: 'org/unknown')->assertOk()->assertWebhookJson(['skipped' => 'not a yak branch']);

    Repository::factory()->create(['slug' => 'org/my-repo', 'ci_system' => 'drone']);
    tasksG2CheckSuite('yak/fix', 'success', ['head_sha' => null])->assertOk()->assertWebhookJson(['skipped' => 'wrong CI system']);
});

test('a check suite without a commit is no answer about a branch that Yak pushed', function () {
    tasksG2WaitingTask();
    Repository::factory()->create(['slug' => 'org/other-repo', 'ci_system' => 'github_actions']);
    ThreadRepository::factory()->changes()->withPullRequest(7)->create(['repo' => 'org/other-repo', 'branch' => 'yak/fix', 'last_pushed_sha' => 'abc123']);

    tasksG2CheckSuite('yak/fix', 'success', ['head_sha' => null, 'pull_requests' => [['number' => 7]]], 'org/other-repo')
        ->assertOk()->assertWebhookJson(['skipped' => 'the branch has another commit now']);
});

test('a failure that cannot run again reports the output of the failed checks only', function () {
    $task = tasksG2WaitingTask();
    tasksG2FakeRuns(2, [
        ['name' => 'tests', 'conclusion' => 'failure', 'html_url' => 'https://github.com/org/my-repo/runs/1', 'output' => ['title' => '3 tests failed', 'summary' => 'AuthTest::testLogin failed', 'text' => 'Expected: true']],
        ['name' => 'lint', 'conclusion' => 'success'],
    ]);

    tasksG2CheckSuite('yak/fix')->assertOk()->assertWebhookJson(['dispatched' => true]);

    expect(tasksG2WasRerun())->toBeFalse();
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => $job->task->id === $task->id && $job->passed === false
        && str_contains((string) $job->output, '## tests') && str_contains((string) $job->output, '3 tests failed')
        && str_contains((string) $job->output, 'AuthTest::testLogin failed') && ! str_contains((string) $job->output, 'lint'));
});

test('a failure that cannot run again carries the excerpt of the job log', function () {
    tasksG2WaitingTask();
    $log = implode("\n", [
        '2026-09-30T08:40:59.0000000Z FAILED  Tests\\Browser\\LoginTest > it logs in',
        '2026-09-30T08:40:59.1000000Z Timed out waiting for [data-testid=dashboard]',
        '2026-09-30T08:41:00.0000000Z ##[error]Process completed with exit code 1.',
        '2026-09-30T08:41:01.0000000Z ##[group]Run docker compose down -v',
        '2026-09-30T08:41:05.0000000Z Container removed',
    ]);
    tasksG2FakeRuns(2, [['id' => 555, 'name' => 'Test (Browser)', 'conclusion' => 'failure', 'app' => ['slug' => 'github-actions']]]);
    Http::fake(['https://api.github.com/repos/org/my-repo/actions/jobs/555/logs' => Http::response($log)]);

    tasksG2CheckSuite('yak/fix')->assertOk();

    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => str_contains((string) $job->output, '## Test (Browser)')
        && str_contains((string) $job->output, 'Timed out waiting for [data-testid=dashboard]')
        && str_contains((string) $job->output, '##[error]Process completed with exit code 1.')
        && ! str_contains((string) $job->output, 'Container removed')
        && ! str_contains((string) $job->output, '2026-09-30T08:40'));
});

test('a first failed attempt runs the failed jobs once more, and a second event waits for that run', function () {
    $task = tasksG2WaitingTask();
    tasksG2FakeRuns(1);
    $this->travel(1)->minutes();

    tasksG2CheckSuite('yak/fix')->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);
    tasksG2CheckSuite('yak/fix')->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect(Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/actions/runs/77/rerun-failed-jobs')))->toHaveCount(1)
        ->and(Http::recorded(fn ($request) => str_contains($request->url(), '/actions/runs/78/')))->toHaveCount(0)
        ->and($task->logs()->where('message', 'like', 'CI failed, re-running%')->count())->toBe(1)
        ->and($task->fresh()->updated_at->equalTo(now()))->toBeTrue();
});

test('a re-run that GitHub refuses reports the failure, and a later event may ask again', function () {
    tasksG2WaitingTask();
    tasksG2FakeRuns(1, rerunStatus: 403);

    tasksG2CheckSuite('yak/fix')->assertOk()->assertWebhookJson(['dispatched' => true]);

    Queue::assertPushed(ProcessCIResultJob::class);
    expect(Cache::has('yak:ci-rerun:77'))->toBeFalse();
});

test('a failure is not run again when the default branch explains it or the branch is stale', function (int $behindBy, array $defaultChecks) {
    tasksG2WaitingTask();
    tasksG2FakeStaleBranch($behindBy, $defaultChecks);

    tasksG2CheckSuite('yak/fix')->assertOk()->assertWebhookJson(['dispatched' => true]);

    expect(tasksG2WasRerun())->toBeFalse();
    Queue::assertPushed(ProcessCIResultJob::class);
})->with([
    'behind a default branch that passes' => [2, ['tests' => 'success']],
    'the default branch fails it now' => [0, ['tests' => 'failure']],
]);

test('a failure keeps its one re-run when nothing shows that it would only fail again', function (Closure $arrange) {
    $task = tasksG2WaitingTask();
    $behindBy = $arrange($task) ?? [];
    tasksG2FakeStaleBranch(...$behindBy);

    tasksG2CheckSuite('yak/fix')->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);

    expect(tasksG2WasRerun())->toBeTrue();
    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([
    'the branch is current' => fn () => ['behindBy' => 0],
    'the comparison cannot be read' => fn () => ['compareStatus' => 500],
    'the default branch never ran the check' => fn () => ['defaultChecks' => ['lint' => 'success']],
    'the check still runs on the default branch' => fn () => ['defaultChecks' => ['tests' => null, 'lint' => 'success']],
    'the default branch has no checks' => fn () => ['defaultChecks' => []],
    'the default branch head was synced before' => function (YakTask $task) {
        $task->update(['default_branch_synced_sha' => 'abc123']);
    },
    'a thread on a computer' => function (YakTask $task) {
        $task->update(['thread_id' => Thread::factory()->create(['owner_side' => ThreadOwnerSide::Device])->id]);
    },
    'the run that pushed still works' => function (YakTask $task) {
        YakTask::query()->whereKey($task->id)->update(['status' => TaskStatus::Running]);
    },
    'a newer run works the branch' => function (YakTask $task) {
        YakTask::factory()->running()->create(['repo' => 'org/my-repo', 'branch_name' => 'yak/fix', 'parent_task_id' => $task->id]);
    },
]);

test('the reads that decide about the re-run give up before the webhook job does', function () {
    $task = tasksG2WaitingTask();
    $task->update(['default_branch_synced_sha' => 'abc123']);
    tasksG2FakeStaleBranch();
    $timeouts = [];
    Http::fake(function ($request, array $options) use (&$timeouts) {
        if (preg_match('#/(check-runs|compare/|branches/main)#', $request->url()) === 1) {
            $timeouts[] = $options['timeout'];
        }
    });

    tasksG2CheckSuite('yak/fix')->assertOk();

    expect($timeouts)->toBe([3, 3, 3, 3, 3, 3]);
});

test('a failed test that fails on the default branch too is not run again, and any other one is', function (string $failed, array $defaultChecks, string $recordedJob, bool $isRepeated) {
    tasksG2WaitingTask();
    CiJobFailure::factory()->create(['repo' => 'org/my-repo', 'branch' => 'main', 'job_name' => $recordedJob, 'test_names' => ['Tests\Feature\MoneyTest > it rounds']]);
    Http::fake(['https://api.github.com/repos/org/my-repo/actions/jobs/1/logs' => Http::response("  FAILED  {$failed}\n  Tests:    1 failed\n")]);
    tasksG2FakeStaleBranch(0, $defaultChecks);

    tasksG2CheckSuite('yak/fix')->assertOk();

    expect(tasksG2WasRerun())->toBe($isRepeated);
})->with([
    'the same test, default still running' => ['Tests\Feature\MoneyTest > it rounds', ['tests' => null], 'tests', false],
    'another test in the same job' => ['Tests\Feature\MoneyTest > it adds', ['tests' => 'failure'], 'tests', true],
    'the default branch passes the job again' => ['Tests\Feature\MoneyTest > it rounds', ['tests' => 'success'], 'tests', true],
    'a split run puts it in another job' => ['Tests\Feature\MoneyTest > it rounds', ['tests' => 'success', 'tests 3' => 'failure'], 'tests 3', false],
]);

test('a stale sibling repository is not run again and settles its failure in a job', function () {
    tasksG2SiblingRepository();
    tasksG2FakeStaleBranch(repository: 'org/other-repo');

    tasksG2SiblingCheckSuite()->assertOk()->assertWebhookJson(['dispatched' => true]);

    expect(tasksG2WasRerun())->toBeFalse();
    Queue::assertPushed(SettleCiFailureJob::class);
});

test('a stale sibling repository keeps its re-run after a sync or in a thread on a computer', function (Closure $arrange) {
    $row = tasksG2SiblingRepository();
    $arrange($row);
    tasksG2FakeStaleBranch(repository: 'org/other-repo');

    tasksG2SiblingCheckSuite()->assertOk()->assertWebhookJson(['skipped' => 'rerunning failed jobs']);
})->with([
    'the head was synced' => fn (ThreadRepository $row) => Cache::add("default-branch-sync:{$row->id}:def456", true),
    'a thread on a computer' => fn (ThreadRepository $row) => Thread::query()->withoutGlobalScopes()->whereKey($row->thread_id)->update(['owner_side' => ThreadOwnerSide::Device]),
]);

test('a failed check suite stores each check on the thread repository it belongs to', function (bool $isSibling) {
    $task = tasksG2WaitingTask();
    $repository = $isSibling ? 'org/other-repo' : 'org/my-repo';
    if ($isSibling) {
        Repository::factory()->create(['slug' => 'org/other-repo', 'ci_system' => 'github_actions']);
        $row = ThreadRepository::factory()->changes()->withPullRequest(7)->create(['repo' => 'org/other-repo', 'branch' => 'yak/fix']);
    } else {
        $task->update(['thread_id' => Thread::factory()->create()->id]);
        $row = ThreadRepository::factory()->create(['thread_id' => $task->thread_id, 'repo' => 'org/my-repo']);
    }
    tasksG2FakeRuns(2, [
        ['id' => 1, 'name' => 'tests', 'conclusion' => 'failure', 'html_url' => 'https://github.com/org/my-repo/runs/1', 'started_at' => '2026-11-11T10:00:00Z', 'completed_at' => '2026-11-11T10:02:05Z', 'output' => ['title' => '3 tests failed', 'summary' => 'AuthTest::testLogin failed', 'text' => null]],
        ['id' => 2, 'name' => 'lint', 'conclusion' => 'success'],
    ], repository: $repository);

    tasksG2CheckSuite('yak/fix', suite: $isSibling ? ['pull_requests' => [['number' => 7]]] : [], repository: $repository)->assertOk()->assertWebhookJson(['dispatched' => true]);

    $checks = collect($row->refresh()->ci_checks)->keyBy('name');
    expect($checks)->toHaveCount(2)
        ->and($checks['tests']['state'])->toBe('failing')
        ->and($checks['tests']['durationSeconds'])->toBe(125)
        ->and($checks['tests']['url'])->toBe('https://github.com/org/my-repo/runs/1')
        ->and($checks['tests']['excerpt'])->toContain('3 tests failed')->toContain('AuthTest::testLogin failed')
        ->and($checks['lint']['state'])->toBe('passing')
        ->and($checks['lint']['excerpt'])->toBeNull();
})->with(['the primary repository' => false, 'a sibling repository' => true]);

test('the required checks of a failed changes repository are asked in a job, not in the request', function () {
    tasksG2WaitingTask();
    Repository::factory()->create(['slug' => 'org/other-repo', 'ci_system' => 'github_actions', 'default_branch' => 'main']);
    $row = ThreadRepository::factory()->changes()->withPullRequest(7)->create(['repo' => 'org/other-repo', 'branch' => 'yak/fix', 'sandbox_path' => '/workspace/other']);
    tasksG2FakeRuns(2, [
        ['id' => 1, 'name' => 'tests', 'conclusion' => 'success'],
        ['id' => 2, 'name' => 'lint', 'conclusion' => 'failure', 'output' => ['title' => 'lint failed', 'summary' => 'style', 'text' => null]],
    ], repository: 'org/other-repo');

    tasksG2SiblingCheckSuite()->assertOk();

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
