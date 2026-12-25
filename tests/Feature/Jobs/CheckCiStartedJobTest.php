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

function ciStartTask(string $ciSystem = 'github_actions'): YakTask
{
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'org/nociy', 'github_full_name' => 'org/nociy', 'ci_system' => $ciSystem]);

    return YakTask::factory()->create(['status' => TaskStatus::Running, 'repo' => 'org/nociy', 'branch_name' => 'yak/NOCI', 'attempts' => 1]);
}

function fakeCiStartCommit(int $workflowRuns = 0, array $checkRuns = [], int $statuses = 0): void
{
    Http::fake([
        'api.github.com/repos/org/nociy/branches/*' => Http::response(['commit' => ['sha' => 'abc']]),
        'api.github.com/repos/org/nociy/actions/runs*' => Http::response(['total_count' => $workflowRuns]),
        'api.github.com/repos/org/nociy/commits/abc/check-runs*' => Http::response(['check_runs' => $checkRuns]),
        'api.github.com/repos/org/nociy/commits/abc/status*' => Http::response(['total_count' => $statuses]),
    ]);
}

function runCiStartedCheck(YakTask $task): void
{
    Queue::fake([ProcessCIResultJob::class]);
    (new CheckCiStartedJob($task))->handle(app(AppService::class));
}

it('schedules the check when a GitHub Actions task starts waiting on CI', function () {
    Queue::fake();
    $task = ciStartTask();

    $task->update(['status' => TaskStatus::AwaitingCi]);

    Queue::assertPushed(CheckCiStartedJob::class, fn ($job) => $job->task->id === $task->id && $job->delay !== null);
});

it('does not schedule the check for other CI systems', function (string $ciSystem) {
    Queue::fake();
    $task = ciStartTask($ciSystem);

    $task->update(['status' => TaskStatus::AwaitingCi]);

    Queue::assertNotPushed(CheckCiStartedJob::class);
})->with(['none', 'drone']);

it('opens the pull request when no CI exists for the commit', function () {
    $task = ciStartTask();
    $task->update(['status' => TaskStatus::AwaitingCi]);
    fakeCiStartCommit();

    runCiStartedCheck($task);

    Queue::assertPushed(ProcessCIResultJob::class, fn ($job) => $job->task->id === $task->id && $job->passed && $job->commitSha === 'abc');
    expect(TaskLog::where('yak_task_id', $task->id)->where('message', CheckCiStartedJob::NO_CI_LOG_MESSAGE)->exists())->toBeTrue();
});

it('treats Yak\'s own check runs as no CI', function () {
    config()->set('yak.channels.github.app_id', '4242');
    $task = ciStartTask();
    $task->update(['status' => TaskStatus::AwaitingCi]);
    fakeCiStartCommit(checkRuns: [
        ['name' => 'Yak review', 'status' => 'in_progress', 'app' => ['id' => 4242, 'slug' => 'yak']],
        ['name' => 'yak / config', 'status' => 'completed', 'app' => ['id' => 4242, 'slug' => 'yak']],
    ]);

    runCiStartedCheck($task);

    Queue::assertPushed(ProcessCIResultJob::class);
});

it('does nothing when CI activity exists', function (array $commit) {
    $task = ciStartTask();
    $task->update(['status' => TaskStatus::AwaitingCi]);
    fakeCiStartCommit(...$commit);

    runCiStartedCheck($task);

    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([
    'a workflow run' => [['workflowRuns' => 1]],
    'a check run' => [['checkRuns' => [['name' => 'build', 'status' => 'queued']]]],
    'a commit status' => [['statuses' => 1]],
]);

it('does nothing when the task moved on or a CI result was logged', function () {
    $task = ciStartTask();
    fakeCiStartCommit();

    runCiStartedCheck($task);
    Queue::assertNotPushed(ProcessCIResultJob::class);

    $task->update(['status' => TaskStatus::AwaitingCi]);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE]);

    runCiStartedCheck($task);
    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('does nothing when GitHub cannot be asked', function () {
    $task = ciStartTask();
    $task->update(['status' => TaskStatus::AwaitingCi]);
    Http::fake(['api.github.com/*' => Http::response([], 500)]);

    runCiStartedCheck($task);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

/** @param  list<array<string, mixed>>  $defaultBranchChecks */
function fakePushWorkflows(string $trigger, array $defaultBranchChecks = [], array $pullRequests = []): void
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

function runPushWorkflowCheck(YakTask $task): void
{
    Queue::fake([ProcessCIResultJob::class]);
    app()->call([new OpenWithoutPushCiJob($task), 'handle']);
}

it('never opens a pull request ahead of another CI system', function () {
    $task = ciStartTask('drone');
    $task->update(['status' => TaskStatus::AwaitingCi]);
    fakePushWorkflows('pull_request:', []);

    runPushWorkflowCheck($task);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('looks again when GitHub does not show the pushed branch yet', function () {
    $task = ciStartTask();
    $task->update(['status' => TaskStatus::AwaitingCi]);
    Http::fake(['api.github.com/repos/org/nociy/branches/*' => Http::response(['message' => 'Branch not found'], 404)]);

    $job = (new OpenWithoutPushCiJob($task))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased(10);
});

it('opens the pull request at once when no workflow runs on a push to the branch', function () {
    $task = ciStartTask();
    $task->update(['status' => TaskStatus::AwaitingCi]);
    fakePushWorkflows('pull_request:', [['app' => ['slug' => 'github-actions']]]);

    runPushWorkflowCheck($task);

    Queue::assertPushed(ProcessCIResultJob::class, fn ($job) => $job->passed && $job->commitSha === 'abc');
});

it('keeps the wait when something can start on the push', function (string $trigger, array $checks, array $pullRequests) {
    $task = ciStartTask();
    $task->update(['status' => TaskStatus::AwaitingCi]);
    fakePushWorkflows($trigger, $checks, $pullRequests);

    runPushWorkflowCheck($task);

    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([
    'a push workflow' => ['push:', [], []],
    'another CI service' => ['pull_request:', [['app' => ['slug' => 'other-ci']]], []],
    'an open pull request' => ['pull_request:', [], [['number' => 7]]],
]);

it('keeps the wait when GitHub cannot say', function () {
    $task = ciStartTask();
    $task->update(['status' => TaskStatus::AwaitingCi]);
    Http::fake(['api.github.com/*' => Http::response([], 500)]);

    runPushWorkflowCheck($task);

    Queue::assertNotPushed(ProcessCIResultJob::class);
});
