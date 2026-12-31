<?php

use App\Channels\Drone\PollCommand as DronePollCommand;
use App\Console\Commands\TimeoutAwaitingCiCommand;
use App\Enums\StopKind;
use App\Enums\TaskStatus;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\DefaultBranchCi;
use App\Services\Tasks\TaskActions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

/** @param  array<string, mixed>  $attributes */
function tasksG2Stuck(array $attributes = [], ?string $reported = null): YakTask
{
    $task = YakTask::factory()->awaitingCi()->create(['attempts' => 1, 'updated_at' => now()->subMinutes(45), ...$attributes]);

    if ($reported !== null) {
        TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => $reported]);
    }

    return $task;
}

/**
 * A stuck GitHub Actions task whose CI reported once, next to the workflow runs GitHub lists for its branch.
 *
 * @param  list<array<string, mixed>>  $runs
 * @param  array<string, mixed>  $attributes
 */
function tasksG2SlowTask(array $runs, array $attributes = [], int $headStatus = 200, int $runsStatus = 200, string $ciSystem = 'github_actions'): YakTask
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/org/slow/branches/*' => Http::response(['commit' => ['sha' => 'new']], $headStatus),
        'api.github.com/repos/org/slow/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/org/slow/actions/runs*' => Http::response(['workflow_runs' => $runs], $runsStatus),
    ]);
    Repository::factory()->create(['slug' => 'org/slow', 'github_full_name' => 'org/slow', 'ci_system' => $ciSystem]);

    return tasksG2Stuck(['repo' => 'org/slow', 'branch_name' => 'yak/SLOW', ...$attributes], ProcessCIResultJob::RESULT_LOG_MESSAGE);
}

/** @return array<string, mixed> */
function tasksG2Run(string $status, ?string $conclusion = null, string $sha = 'new', int $id = 1): array
{
    return ['id' => $id, 'head_sha' => $sha, 'status' => $status, 'conclusion' => $conclusion];
}

test('a task whose CI never reported goes on to the pull request, whatever the agent wrote in its log', function (array $messages) {
    $task = tasksG2Stuck();
    foreach ($messages as $message) {
        TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => $message]);
    }

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    Queue::assertPushed(ProcessCIResultJob::class, fn ($job) => $job->task->id === $task->id && $job->passed === true);
    Queue::assertNotPushed(SendNotificationJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
})->with([
    'no log' => [[]],
    'lines that mention CI' => [['Run new tests with CI env', 'Check the CI config file', 'Reviewing check_suite wiring in the workflow']],
]);

test('a task whose CI reported and then went quiet fails and says so', function (string $message, array $attributes) {
    $task = tasksG2Stuck($attributes, $message ?: null);

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->completed_at)->not->toBeNull()
        ->and($task->error_log)->toBe('CI timed out after 30 minutes')
        ->and($task->error_log)->toStartWith(TimeoutAwaitingCiCommand::TIMEOUT_ERROR_PREFIX)
        ->and($task->stop_kind)->toBe(StopKind::YakStopped)
        ->and($task->stop_summary)->toBe("CI on Yak's change didn't report back within 30 minutes, so Yak stopped waiting.");
    Queue::assertPushed(SendNotificationJob::class, 1);
    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([
    'a webhook result' => [ProcessCIResultJob::RESULT_LOG_MESSAGE, []],
    'a Drone poll result' => [DronePollCommand::RESULT_LOG_MESSAGE, []],
    'no result after a retry' => ['', ['attempts' => 2]],
]);

test('a task inside the timeout is left alone, and the timeout can be set', function (int $timeout, int $age, TaskStatus $status) {
    config()->set('yak.ci_timeout_minutes', $timeout);
    $task = tasksG2Stuck(['updated_at' => now()->subMinutes($age)], ProcessCIResultJob::RESULT_LOG_MESSAGE);

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->fresh()->status)->toBe($status);
})->with([
    'just inside' => [30, 29, TaskStatus::AwaitingCi],
    'at the limit' => [30, 30, TaskStatus::Failed],
    'a longer timeout' => [60, 45, TaskStatus::AwaitingCi],
]);

test('it keeps waiting while GitHub has a run queued or running, and logs that once', function (string $status, ?string $reported) {
    $task = tasksG2SlowTask([tasksG2Run($status)]);
    if ($reported === null) {
        $task->logs()->delete();
    }
    // A task that waits on GitHub does not stop the sweep for the ones after it.
    $next = tasksG2Stuck([], ProcessCIResultJob::RESULT_LOG_MESSAGE);

    $this->artisan('yak:timeout-ci')->assertSuccessful();
    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->logs()->where('message', 'CI still running on GitHub, waiting')->count())->toBe(1)
        ->and($next->fresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([
    'queued' => ['queued', 'reported'],
    'running' => ['in_progress', 'reported'],
    'queued and never reported' => ['queued', null],
]);

test('a task fails when GitHub cannot show that the newest commit still runs or passed', function (array $runs, int $headStatus, int $runsStatus, string $ciSystem) {
    $task = tasksG2SlowTask($runs, headStatus: $headStatus, runsStatus: $runsStatus, ciSystem: $ciSystem);

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->fresh()->error_log)->toBe('CI timed out after 30 minutes');
    Queue::assertNotPushed(ProcessCIResultJob::class);
    if ($ciSystem === 'drone') {
        Http::assertNothingSent();
    }
})->with([
    'only an older commit still runs' => [[tasksG2Run('completed', 'failure', id: 2), tasksG2Run('queued', sha: 'old')], 200, 200, 'github_actions'],
    'no run' => [[], 200, 200, 'github_actions'],
    'one run failed' => [[tasksG2Run('completed', 'success', id: 2), tasksG2Run('completed', 'failure', id: 3)], 200, 200, 'github_actions'],
    'the runs cannot be read' => [[], 200, 500, 'github_actions'],
    'the branch head cannot be read' => [[tasksG2Run('completed', 'success')], 500, 200, 'github_actions'],
    'success of an older commit only' => [[tasksG2Run('completed', 'success', sha: 'head1')], 200, 200, 'github_actions'],
    'success of a fork on a branch of the same name' => [[[...tasksG2Run('completed', 'success'), 'head_repository' => ['full_name' => 'attacker/slow']]], 200, 200, 'github_actions'],
    'a Drone repository' => [[tasksG2Run('queued')], 200, 200, 'drone'],
]);

test('it opens the pull request when every run on the branch head passed', function (array $runs) {
    $task = tasksG2SlowTask($runs);

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => $job->task->is($task) && $job->passed && $job->commitSha === 'new');
    Queue::assertNotPushed(SendNotificationJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
})->with([
    'success and skipped, an older failure aside' => [[tasksG2Run('completed', 'success', id: 2), tasksG2Run('completed', 'skipped', id: 3), tasksG2Run('completed', 'failure', 'old')]],
    'neutral' => [[tasksG2Run('completed', 'neutral')]],
    'only a run that needs an approval is left' => [[tasksG2Run('completed', 'success', id: 2), tasksG2Run('waiting', id: 3)]],
]);

test('it keeps waiting when the only run needs an approval', function () {
    $task = tasksG2SlowTask([tasksG2Run('waiting')]);

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
    Queue::assertNothingPushed();
});

test('the maximum wait ends even a running workflow, counted from the last agent push', function (int $minutesAgo, TaskStatus $status) {
    $task = tasksG2SlowTask([tasksG2Run('queued')], ['updated_at' => now()->subMinutes(45)]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'agent_finished_at' => now()->subMinutes($minutesAgo)]);

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->refresh()->status)->toBe($status);
    if ($status === TaskStatus::Failed) {
        expect($task->stop_summary)->toContain('within 180 minutes')
            ->and($task->error_log)->toBe('CI timed out after 180 minutes (still queued or running on GitHub, the maximum wait)');
        Queue::assertPushed(SendNotificationJob::class, 1);
    }
})->with([
    'inside' => [100, TaskStatus::AwaitingCi],
    'past it' => [200, TaskStatus::Failed],
]);

test('the maximum wait starts again when the task went back to CI later', function (string $message) {
    $task = tasksG2SlowTask([tasksG2Run('queued')]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'agent_finished_at' => now()->subMinutes(200)]);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => $message, 'created_at' => now()->subMinutes(40)]);

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
})->with([
    'a dashboard retry' => TimeoutAwaitingCiCommand::CI_RESUMED_LOG_MESSAGE,
    'a recovery rerun' => TaskActions::RECOVERY_RERUN_LOG_MESSAGE,
    'a branch update' => DefaultBranchCi::RESYNCED_LOG_MESSAGE,
]);
