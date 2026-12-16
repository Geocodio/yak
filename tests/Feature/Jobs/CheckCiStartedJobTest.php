<?php

use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Jobs\CheckCiStartedJob;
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
