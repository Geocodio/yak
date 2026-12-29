<?php

use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Jobs\CheckCiStartedJob;
use App\Jobs\OpenWithoutPushCiJob;
use App\Jobs\ProcessCIResultJob;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 99999);
    config()->set('yak.channels.github.app_id', '4242');
});

function infraCiTask(string $ciSystem = 'github_actions', TaskStatus $status = TaskStatus::AwaitingCi): YakTask
{
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'org/nociy', 'github_full_name' => 'org/nociy', 'ci_system' => $ciSystem]);

    return YakTask::factory()->create(['status' => $status, 'repo' => 'org/nociy', 'branch_name' => 'yak/NOCI', 'attempts' => 1]);
}

function infraCommitCi(int $workflowRuns = 0, array $checkRuns = [], int $statuses = 0): void
{
    Http::fake([
        'api.github.com/repos/org/nociy/branches/*' => Http::response(['commit' => ['sha' => 'abc']]),
        'api.github.com/repos/org/nociy/actions/runs*' => Http::response(['total_count' => $workflowRuns]),
        'api.github.com/repos/org/nociy/commits/abc/check-runs*' => Http::response(['check_runs' => $checkRuns]),
        'api.github.com/repos/org/nociy/commits/abc/status*' => Http::response(['total_count' => $statuses]),
    ]);
}

function infraPushWorkflow(string $trigger, array $defaultBranchChecks = [], array $pullRequests = []): void
{
    Http::fake([
        'api.github.com/repos/org/nociy/branches/*' => Http::response(['commit' => ['sha' => 'abc']]),
        'api.github.com/repos/org/nociy/pulls?*' => Http::response($pullRequests),
        'api.github.com/repos/org/nociy/contents/.github/workflows?*' => Http::response([['type' => 'file', 'name' => 'ci.yml', 'path' => '.github/workflows/ci.yml', 'sha' => sha1($trigger)]]),
        'api.github.com/repos/org/nociy/contents/.github/workflows/ci.yml*' => Http::response("name: CI\non:\n  {$trigger}\njobs: {}\n"),
        'api.github.com/repos/org/nociy/commits/main/check-runs*' => Http::response(['check_runs' => $defaultBranchChecks]),
        'api.github.com/repos/org/nociy/commits/*/status*' => Http::response(['total_count' => 0]),
        'api.github.com/repos/org/nociy/actions/runs*' => Http::response(['total_count' => 0]),
        'api.github.com/repos/org/nociy/commits/abc/check-runs*' => Http::response(['check_runs' => []]),
    ]);
}

function infraCheckCiStarted(YakTask $task): void
{
    (new CheckCiStartedJob($task))->handle(app(AppService::class));
}

function infraAssertOpensPullRequest(YakTask $task): void
{
    Queue::assertPushed(ProcessCIResultJob::class, fn ($job): bool => $job->task->id === $task->id && $job->passed && $job->commitSha === 'abc');
    expect(TaskLog::where('yak_task_id', $task->id)->where('message', CheckCiStartedJob::NO_CI_LOG_MESSAGE)->count())->toBe(1);
}

it('checks three minutes after a GitHub Actions task starts to wait on CI', function () {
    $task = infraCiTask(status: TaskStatus::Running);

    $task->update(['status' => TaskStatus::AwaitingCi]);

    Queue::assertPushed(CheckCiStartedJob::class, fn ($job): bool => $job->task->id === $task->id && $job->delay->getTimestamp() === now()->getTimestamp() + 180);
});

it('does not schedule the check for another CI system', function (string $ciSystem) {
    $task = infraCiTask($ciSystem, TaskStatus::Running);

    $task->update(['status' => TaskStatus::AwaitingCi]);

    Queue::assertNotPushed(CheckCiStartedJob::class);
})->with(['none', 'drone']);

it('opens the pull request when nothing but Yak reports on the commit', function (array $checkRuns) {
    $task = infraCiTask();
    infraCommitCi(checkRuns: $checkRuns);

    infraCheckCiStarted($task);

    infraAssertOpensPullRequest($task);
})->with([
    'no checks at all' => [[]],
    'only checks of Yak' => [[
        ['name' => 'Yak review', 'status' => 'in_progress', 'app' => ['id' => 4242, 'slug' => 'yak']],
        ['name' => 'yak / config', 'status' => 'completed', 'app' => ['id' => 4242, 'slug' => 'yak']],
    ]],
]);

it('keeps waiting when the commit has CI activity', function (array $commit) {
    $task = infraCiTask();
    infraCommitCi(...$commit);

    infraCheckCiStarted($task);

    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([
    'a workflow run' => [['workflowRuns' => 1]],
    'a check run' => [['checkRuns' => [['name' => 'build', 'status' => 'queued']]]],
    'a commit status' => [['statuses' => 1]],
]);

it('asks GitHub nothing when the task moved on or a CI result arrived', function (TaskStatus $status, bool $hasResult) {
    $task = infraCiTask(status: $status);
    if ($hasResult) {
        TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE]);
    }

    infraCheckCiStarted($task);

    Queue::assertNotPushed(ProcessCIResultJob::class);
    Http::assertNothingSent();
})->with([
    'the task runs again' => [TaskStatus::Running, false],
    'a result was logged' => [TaskStatus::AwaitingCi, true],
]);

it('keeps waiting when GitHub cannot be asked', function (string $job) {
    $task = infraCiTask();
    Http::fake(['api.github.com/*' => Http::response([], 500)]);

    app()->call([new $job($task), 'handle']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([CheckCiStartedJob::class, OpenWithoutPushCiJob::class]);

it('never opens a pull request ahead of another CI system after a push', function () {
    $task = infraCiTask('drone');

    app()->call([new OpenWithoutPushCiJob($task), 'handle']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
    Http::assertNothingSent();
});

it('looks again in ten seconds when GitHub does not show the pushed branch yet', function () {
    $task = infraCiTask();
    Http::fake(['api.github.com/repos/org/nociy/branches/*' => Http::response(['message' => 'Branch not found'], 404)]);
    $job = (new OpenWithoutPushCiJob($task))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    $job->assertReleased(10);
    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('opens the pull request at once when no workflow runs on a push to the branch', function () {
    $task = infraCiTask();
    infraPushWorkflow('pull_request:', [['app' => ['slug' => 'github-actions']]]);

    app()->call([new OpenWithoutPushCiJob($task), 'handle']);

    infraAssertOpensPullRequest($task);
});

it('keeps the wait when something can start on the push', function (string $trigger, array $checks, array $pullRequests) {
    $task = infraCiTask();
    infraPushWorkflow($trigger, $checks, $pullRequests);

    app()->call([new OpenWithoutPushCiJob($task), 'handle']);

    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([
    'a push workflow' => ['push:', [], []],
    'another CI service' => ['pull_request:', [['app' => ['slug' => 'other-ci']]], []],
    'an open pull request' => ['pull_request:', [], [['number' => 7]]],
]);
