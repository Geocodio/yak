<?php

use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\Tasks\TaskActions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'example/api', 'github_full_name' => 'example/api', 'ci_system' => 'github_actions']);
});

function tasksG6Stopped(array $attributes = []): YakTask
{
    return YakTask::factory()->failed()->create($attributes + [
        'repo' => 'example/api',
        'mode' => TaskMode::Fix,
        'stop_kind' => StopKind::YakStopped,
        'branch_name' => 'yak/upgrade-sdk',
        'pr_url' => null,
        'attempts' => 2,
        'error_log' => 'Push rejected',
        'completed_at' => now()->subHour(),
    ]);
}

/** @param  list<array<string, mixed>>  $runs */
function tasksG6FakeBranch(?string $headSha, array $runs = [], int $branchStatus = 404): void
{
    Http::fake([
        'api.github.com/repos/example/api/branches/*' => $headSha === null ? Http::response([], $branchStatus) : Http::response(['commit' => ['sha' => $headSha]]),
        'api.github.com/repos/example/api/actions/runs/*/rerun-failed-jobs' => Http::response([], 201),
        'api.github.com/repos/example/api/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/example/api/actions/runs*' => Http::response(['workflow_runs' => array_map(
            fn (array $run, int $index): array => $run + ['id' => 10 + $index, 'head_sha' => 'head111', 'status' => 'completed'],
            $runs,
            array_keys($runs),
        )]),
    ]);
}

function tasksG6Sweep(): void
{
    test()->artisan('yak:recover-stopped-tasks')->assertSuccessful();
}

function tasksG6Recovered(YakTask $task, string $message): bool
{
    return TaskLog::where('yak_task_id', $task->id)->where('message', "Recovered automatically: {$message}")->exists();
}

it('opens the pull request without an agent when the branch is on GitHub and CI is green', function () {
    tasksG6FakeBranch('head111', [['conclusion' => 'success']]);
    $task = tasksG6Stopped();

    tasksG6Sweep();

    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => $job->task->is($task) && $job->passed && $job->commitSha === 'head111');
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(RetryYakJob::class);
    expect($task->fresh())->status->toBe(TaskStatus::AwaitingCi)->auto_recovery_count->toBe(1)
        ->and(tasksG6Recovered($task, 'opening the pull request (CI green on head111)'))->toBeTrue();
});

it('reruns a red branch once without spending the budget, then retries once on the branch, then stops', function () {
    tasksG6FakeBranch('head111', [['conclusion' => 'failure']]);
    $task = tasksG6Stopped();
    $stopAgain = fn () => $task->refresh()->update(['status' => TaskStatus::Failed, 'stop_kind' => StopKind::YakStopped, 'completed_at' => now()]);

    tasksG6Sweep();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/actions/runs/10/rerun-failed-jobs'));
    Queue::assertNotPushed(ProcessCIResultJob::class);
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(RetryYakJob::class);
    expect($task->fresh())->status->toBe(TaskStatus::AwaitingCi)->auto_recovery_count->toBe(0)
        ->and(tasksG6Recovered($task, 're-running failed CI jobs'))->toBeTrue();

    $stopAgain();
    tasksG6Sweep();

    Queue::assertPushed(RetryYakJob::class, 1);
    Queue::assertNotPushed(RunYakJob::class);
    expect($task->fresh())->status->toBe(TaskStatus::Retrying)->auto_recovery_count->toBe(1)
        ->and(tasksG6Recovered($task, 'retrying on the branch'))->toBeTrue();

    $stopAgain();
    tasksG6Sweep();

    Queue::assertPushed(RetryYakJob::class, 1);
    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
});

it('starts one fresh retry when the branch is not on GitHub or none was recorded', function (?string $branch) {
    tasksG6FakeBranch(null);
    $task = tasksG6Stopped(['branch_name' => $branch]);

    tasksG6Sweep();

    Queue::assertPushed(RunYakJob::class, 1);
    Queue::assertNotPushed(RetryYakJob::class);
    expect($task->fresh())->status->toBe(TaskStatus::Pending)->auto_recovery_count->toBe(1)
        ->and(tasksG6Recovered($task, 'starting a fresh retry'))->toBeTrue();
    Http::assertSentCount($branch === null ? 0 : 1);

    $task->refresh()->update(['status' => TaskStatus::Failed, 'stop_kind' => StopKind::YakStopped, 'completed_at' => now()]);
    tasksG6Sweep();

    Queue::assertPushed(RunYakJob::class, 1);
})->with(['yak/upgrade-sdk', null]);

it('waits or leaves the task alone when CI gives no answer for this head', function (?string $headSha, array $runs, int $branchStatus) {
    tasksG6FakeBranch($headSha, $runs, $branchStatus);
    $task = tasksG6Stopped();

    tasksG6Sweep();

    Queue::assertNothingPushed();
    expect($task->fresh())->status->toBe(TaskStatus::Failed)->auto_recovery_count->toBe(0);
})->with([
    'CI still running' => ['head111', [['status' => 'in_progress', 'conclusion' => null]], 404],
    'the branch lookup fails' => [null, [], 500],
    'no CI runs' => ['head111', [], 404],
    'only a fork run passed' => ['head111', [['conclusion' => 'success', 'head_repository' => ['full_name' => 'attacker/api']]], 404],
    'only an older commit passed' => ['head222', [['conclusion' => 'success', 'head_sha' => 'head111']], 404],
]);

it('leaves the task alone when GitHub cannot list the CI runs', function () {
    Http::fake([
        'api.github.com/repos/example/api/branches/*' => Http::response(['commit' => ['sha' => 'head111']]),
        'api.github.com/repos/example/api/actions/runs*' => Http::response([], 502),
    ]);
    $task = tasksG6Stopped();

    tasksG6Sweep();

    Queue::assertNothingPushed();
    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
});

it('treats a red run of the repository as red even when a fork run on the same branch passed', function () {
    tasksG6FakeBranch('head111', [
        ['conclusion' => 'success', 'head_repository' => ['full_name' => 'attacker/api']],
        ['conclusion' => 'failure', 'head_repository' => ['full_name' => 'example/api']],
    ]);
    $task = tasksG6Stopped();

    tasksG6Sweep();

    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
});

it('leaves a task alone when a person retries it before the claim', function () {
    tasksG6FakeBranch('head111', [['conclusion' => 'success']]);
    $task = tasksG6Stopped();
    $task->newQuery()->whereKey($task->id)->update(['status' => TaskStatus::Retrying->value]);

    expect(app(TaskActions::class)->recoverStoppedTask($task))->toBe('skipped');
    Queue::assertNothingPushed();
});

it('skips a task that is not a candidate', function (array $attributes) {
    tasksG6FakeBranch('head111', [['conclusion' => 'success']]);
    $task = tasksG6Stopped($attributes);

    tasksG6Sweep();

    Queue::assertNothingPushed();
    Http::assertNothingSent();
    expect($task->fresh()->auto_recovery_count)->toBe($attributes['auto_recovery_count'] ?? 0);
})->with([
    'needs you' => [['stop_kind' => StopKind::NeedsYou]],
    'yak retrying' => [['stop_kind' => StopKind::YakRetrying]],
    'cancelled' => [['status' => TaskStatus::Cancelled]],
    'success' => [['status' => TaskStatus::Success]],
    'expired' => [['status' => TaskStatus::Expired]],
    'has a pull request' => [['pr_url' => 'https://github.com/example/api/pull/9']],
    'targets an external pull request' => [['targets_external_pr' => true]],
    'research task' => [['mode' => TaskMode::Research]],
    'older than the window' => [fn () => ['completed_at' => now()->subHours(25)]],
    'budget spent' => [['auto_recovery_count' => 1]],
]);

it('uses the last update when a task has no completion time and honours the configured window', function () {
    $recent = tasksG6Stopped(['completed_at' => null, 'branch_name' => null]);
    $old = tasksG6Stopped(['completed_at' => now()->subHours(30), 'branch_name' => null]);

    tasksG6Sweep();

    expect($recent->fresh()->auto_recovery_count)->toBe(1)->and($old->fresh()->auto_recovery_count)->toBe(0);

    config()->set('yak.self_recovery.window_hours', 48);
    tasksG6Sweep();

    expect($old->fresh()->auto_recovery_count)->toBe(1);
});

it('skips the sweep while a deploy is draining', function () {
    $task = tasksG6Stopped();
    Cache::put(PausesDuringDrain::CACHE_KEY, true, now()->addMinutes(5));

    tasksG6Sweep();

    Queue::assertNothingPushed();
    Http::assertNothingSent();
    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
});

it('runs every fifteen minutes without overlapping', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'yak:recover-stopped-tasks'));

    expect($event?->expression)->toBe('*/15 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('runs a follow-up that stopped before its turn again, but only once and never after its turn ran', function (array $attributes, bool $turnRan, int $runs) {
    $task = tasksG6Stopped($attributes + ['claimed_job_class' => RunFollowUpJob::class, 'pr_url' => 'https://github.com/example/api/pull/7']);
    if ($turnRan) {
        TaskRun::factory()->create(['yak_task_id' => $task->id]);
    }

    tasksG6Sweep();

    Queue::assertPushed(RunFollowUpJob::class, $runs);
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(RetryYakJob::class);

    if ($runs === 1) {
        expect($task->fresh())->status->toBe(TaskStatus::Pending)->auto_recovery_count->toBe(1)->error_log->toBeNull()->stop_kind->toBeNull()
            ->and(tasksG6Recovered($task, 'running the follow-up again'))->toBeTrue();
    } else {
        expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    }
})->with([
    'stopped before the turn' => [[], false, 1],
    'its turn ran' => [[], true, 0],
    'already recovered once' => [['auto_recovery_count' => 1], false, 0],
]);
