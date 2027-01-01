<?php

use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Jobs\AfterTurn\FinishRetryTurnJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RetryYakJob;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

beforeEach(fn () => Queue::fake());

/** @param array<string, mixed> $attributes */
function tasksG4RetryTask(array $attributes = []): YakTask
{
    Repository::factory()->create(['slug' => 'retry-repo', 'github_full_name' => 'org/flaky']);

    return YakTask::factory()->retrying()->create(['repo' => 'retry-repo', 'branch_name' => 'yak/ISSUE-100', ...$attributes]);
}

function tasksG4FinishRetry(YakTask $task, FakeSandboxManager $sandbox, string|array $result): YakTask
{
    finishTaskTurn(FinishRetryTurnJob::class, $task, $sandbox, $result, TaskRunKind::Retry);

    return $task->fresh();
}

/** GitHub with the app installed and one workflow run on the branch head, or none. */
function tasksG4FakeCi(?string $conclusion, int $rerunStatus = 201): void
{
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
    Http::fake([
        'api.github.com/repos/org/flaky/actions/runs/*/rerun-failed-jobs' => Http::response([], $rerunStatus),
        'api.github.com/repos/org/flaky/branches/*' => Http::response(['commit' => ['sha' => 'abc']]),
        'api.github.com/repos/org/flaky/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/org/flaky/commits/*/check-runs*' => Http::response(['check_runs' => []]),
        'api.github.com/repos/org/flaky/actions/runs*' => Http::response(['workflow_runs' => $conclusion === null ? [] : [
            ['id' => 7, 'head_sha' => 'abc', 'status' => 'completed', 'conclusion' => $conclusion],
        ]]),
    ]);
}

/** @param array<string, string> $onBranch @param array<string, string> $onDefault conclusions by check name */
function tasksG4FakeChecks(array $onBranch, array $onDefault): void
{
    $checks = fn (array $conclusions) => Http::response(['check_runs' => collect($conclusions)->map(fn (string $conclusion, string $name): array => ['name' => $name, 'conclusion' => $conclusion])->values()->all()]);
    Http::fake([
        'api.github.com/repos/org/flaky/commits/yak/ISSUE-100/check-runs*' => $checks($onBranch),
        'api.github.com/repos/org/flaky/commits/main/check-runs*' => $checks($onDefault),
    ]);
}

test('a pushed retry adds to the task totals, keeps the diagnosis apart and drops the old description', function () {
    $task = tasksG4RetryTask(['pushed_nothing' => true, 'cost_usd' => 3.00, 'num_turns' => 20, 'duration_ms' => 150000, 'pr_body_update' => 'Failed rewrite.', 'review_replies' => [1 => 'kept'], 'ci_diagnosis' => ['why' => 'Old.', 'next' => 'Old.']]);
    $task->update(['status' => TaskStatus::AwaitingCi]);
    $task->update(['status' => TaskStatus::Retrying]);
    expect($task->fresh()->ci_diagnosis)->toBeNull();

    $task = tasksG4FinishRetry($task, new FakeSandboxManager, resultEvent(
        "Fixed what I could.\n\n```ci_diagnosis\n{\"why\": \"The audit fails.\", \"next\": \"Upgrade it.\"}\n```",
        ['total_cost_usd' => 0.75, 'num_turns' => 5, 'duration_ms' => 30000],
    ));

    expect($task->status)->toBe(TaskStatus::AwaitingCi)
        ->and((float) $task->cost_usd)->toBe(3.01)
        ->and($task->num_turns)->toBe(22)
        ->and($task->duration_ms)->toBeGreaterThan(150000)
        ->and($task->ci_diagnosis)->toBe(['why' => 'The audit fails.', 'next' => 'Upgrade it.'])
        ->and($task->result_summary)->toBe('Fixed what I could.')
        ->and($task->pushed_nothing)->toBeFalse()
        ->and($task->pr_body_update)->toBeNull()
        ->and($task->review_replies)->toBe([1 => 'kept']);
});

test('a retry without new commits succeeds and drops the old description', function () {
    $task = tasksG4FinishRetry(tasksG4RetryTask(['pr_body_update' => 'stale rewrite']), (new FakeSandboxManager)->setCommitCount(0), 'No code change needed.');

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->pr_body_update)->toBeNull();
});

test('a retry that leaves the branch unchanged reruns the failed CI jobs', function () {
    $task = tasksG4RetryTask();
    tasksG4FakeCi('failure');
    $sandbox = (new FakeSandboxManager)->setBranchDiffCount(0);

    $task = tasksG4FinishRetry($task, $sandbox, 'Browser failures look like flakes.');

    expect($task->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->pushed_nothing)->toBeTrue()
        ->and($sandbox->commandsMatching('git push'))->toBe([]);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/actions/runs/7/rerun-failed-jobs') && $request->body() === '{}');
});

test('a retry that leaves the branch unchanged fails when no CI job can rerun', function (?string $conclusion, int $rerunStatus, array $onBranch) {
    $task = tasksG4RetryTask();
    if ($onBranch !== []) {
        // One check also fails on the default branch, the other does not.
        tasksG4FakeChecks($onBranch, ['Security Audit' => 'failure', 'browser' => 'success']);
    }
    tasksG4FakeCi($conclusion, $rerunStatus);

    $task = tasksG4FinishRetry($task, (new FakeSandboxManager)->setBranchDiffCount(0), 'Nothing to change.');

    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toContain('Retry made no changes');
    // A refused rerun was still asked for.
    expect(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/rerun-failed-jobs'))->isNotEmpty())->toBe($conclusion !== null);
})->with([
    'there is no run' => [null, 201, []],
    'GitHub refuses the rerun' => ['failure', 403, ['Security Audit' => 'failure', 'browser' => 'failure']],
]);

test('a retry that leaves the branch unchanged finishes when every failing check also fails on the default branch', function () {
    $task = tasksG4RetryTask();
    tasksG4FakeChecks(['Security Audit' => 'failure', 'tests' => 'success'], ['Security Audit' => 'failure']);
    tasksG4FakeCi('failure');

    $task = tasksG4FinishRetry($task, (new FakeSandboxManager)->setBranchDiffCount(0), 'The audit fails on main too.');

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->result_summary)->toBe('The audit fails on main too.');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'rerun-failed-jobs'));
});

test('a retry that leaves a green branch unchanged goes on as passed, with and without a pull request', function (?string $pullRequestUrl) {
    $task = tasksG4RetryTask(['pr_url' => $pullRequestUrl]);
    tasksG4FakeCi('success');

    $task = tasksG4FinishRetry($task, (new FakeSandboxManager)->setBranchDiffCount(0), 'The work is already on the branch.');

    expect($task->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->pushed_nothing)->toBeTrue();
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->passed);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'rerun-failed-jobs'));
})->with([
    'no pull request' => [null],
    'a pull request' => ['https://github.com/org/flaky/pull/7'],
]);

test('a retry that leaves the branch unchanged is done when its pull request has ended, whatever CI says', function (string $conclusion) {
    $task = tasksG4RetryTask(['pr_url' => 'https://github.com/org/flaky/pull/7', 'pr_closed_at' => now()]);
    tasksG4FakeCi($conclusion);

    $task = tasksG4FinishRetry($task, (new FakeSandboxManager)->setBranchDiffCount(0), 'Nothing to change.');

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->result_summary)->toBe('Nothing to change.');
    Queue::assertNotPushed(ProcessCIResultJob::class);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'rerun-failed-jobs'));
})->with(['success', 'failure']);

test('a task on a pull request a person opened is not retried', function () {
    $task = tasksG4RetryTask(['targets_external_pr' => true]);

    (new RetryYakJob($task))->handle();

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->fresh()->thread_id)->toBe($task->thread_id)
        ->and(Thread::query()->count())->toBe(1);
});
