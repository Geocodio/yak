<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->actingAs(User::factory()->create());
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'org/slow', 'github_full_name' => 'org/slow', 'ci_system' => 'github_actions']);
});

/** Retries, through the thread route, a fix that failed only because CI took too long. */
function tasksG6RetryAfterCiTimeout(): YakTask
{
    $task = YakTask::factory()->failed()->create([
        'mode' => TaskMode::Fix,
        'repo' => 'org/slow',
        'branch_name' => 'yak/FIX-SLOW',
        'attempts' => 1,
        'error_log' => 'CI timed out after 30 minutes',
    ]);
    test()->post(route('threads.retry', $task->thread));
    runPushedJobs(RunThreadTaskActionJob::class);

    return $task;
}

function tasksG6FakeRuns(array $runs, int $rerunStatus = 201): void
{
    Http::fake([
        'api.github.com/repos/org/slow/actions/runs/*/rerun-failed-jobs' => Http::response([], $rerunStatus),
        'api.github.com/repos/org/slow/branches/*' => Http::response(['commit' => ['sha' => $runs[0]['head_sha']]]),
        'api.github.com/repos/org/slow/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/org/slow/actions/runs*' => Http::response(['workflow_runs' => $runs]),
    ]);
}

it('uses a green result without running the agent again', function () {
    tasksG6FakeRuns([
        ['id' => 2, 'head_sha' => 'new222', 'status' => 'completed', 'conclusion' => 'success'],
        ['id' => 1, 'head_sha' => 'old111', 'status' => 'completed', 'conclusion' => 'failure'],
    ]);

    $task = tasksG6RetryAfterCiTimeout();

    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(RetryYakJob::class);
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => $job->passed && $job->commitSha === 'new222');
    expect($task->fresh())->status->toBe(TaskStatus::AwaitingCi)->error_log->toBeNull();
});

it('waits for a running result, and reruns only the failed jobs of a red one', function (array $run, int $reruns) {
    tasksG6FakeRuns([['id' => 2, 'head_sha' => 'new222', ...$run]]);

    $task = tasksG6RetryAfterCiTimeout();

    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(RetryYakJob::class);
    Queue::assertNotPushed(ProcessCIResultJob::class);
    expect(Http::recorded(fn ($request) => str_ends_with($request->url(), '/actions/runs/2/rerun-failed-jobs')))->toHaveCount($reruns)
        ->and($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
})->with([
    'still queued' => [['status' => 'queued', 'conclusion' => null], 0],
    'red' => [['status' => 'completed', 'conclusion' => 'failure'], 1],
]);

it('continues on the branch when GitHub will never rerun the jobs', function () {
    tasksG6FakeRuns([['id' => 2, 'head_sha' => 'new222', 'status' => 'completed', 'conclusion' => 'failure']], rerunStatus: 403);

    $task = tasksG6RetryAfterCiTimeout();

    Queue::assertPushed(RetryYakJob::class, fn (RetryYakJob $job) => $job->failureOutput === 'CI timed out after 30 minutes');
    expect($task->fresh())->status->toBe(TaskStatus::Retrying)->attempts->toBe(2)->attempts_at_manual_retry->toBe(1);
});

it('falls back to the agent when GitHub cannot say', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'boom'], 500)]);

    $task = tasksG6RetryAfterCiTimeout();

    Queue::assertPushed(RunYakJob::class, 1);
    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
});
