<?php

use App\Actions\RecordPullRequestOutcome;
use App\Channels\GitHub\AppService;
use App\Enums\NotificationType;
use App\Enums\StopKind;
use App\Enums\TaskStatus;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RecordCiJobGreenJob;
use App\Jobs\RetryYakJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\CiJobFailure;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\CiFailure\CiFailureIntake;
use App\Services\DefaultBranchCi;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\Services\Threads\PullRequests\RepositoryTurnPrompts;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    configureFakeGitHubApp();
    config()->set('yak.max_attempts', 2);
    $this->repository = Repository::factory()->create(['slug' => 'org/widgets', 'github_full_name' => 'acme/widgets', 'default_branch' => 'main', 'ci_system' => 'github_actions']);

    // What GitHub answers. A test changes these between the steps of one story.
    $this->github = new ArrayObject([
        'branch' => [], 'default' => [], 'behind' => 0, 'update' => 202, 'rerun' => 201, 'runs' => 200, 'head' => 'default-sha-1', 'broken' => false,
    ], ArrayObject::ARRAY_AS_PROPS);
    $github = $this->github;
    $checkRuns = fn (string $side): array => ['check_runs' => array_map(
        fn (string $name, string $conclusion): array => ['name' => $name, 'conclusion' => $conclusion],
        array_keys($github[$side]),
        array_values($github[$side]),
    )];
    $unlessBroken = fn (Closure $answer): Closure => fn () => $github->broken ? Http::response(['message' => 'boom'], 500) : $answer();

    Http::fake(gitHubTokenFake() + [
        '*commits/yak/fix/check-runs*' => $unlessBroken(fn () => Http::response($checkRuns('branch'))),
        '*commits/main/check-runs*' => $unlessBroken(fn () => Http::response($checkRuns('default'))),
        '*commits/abc/check-runs*' => $unlessBroken(fn () => Http::response($checkRuns('branch'))),
        '*compare/main...*' => $unlessBroken(fn () => Http::response(['behind_by' => $github->behind])),
        '*branches/main' => $unlessBroken(fn () => Http::response(['commit' => ['sha' => $github->head]])),
        '*pulls/7/update-branch' => fn () => Http::response(['message' => 'answer'], $github->update),
        '*merges' => fn () => Http::response(['sha' => 'merge-sha'], 201),
        '*actions/runs/77/rerun-failed-jobs' => fn () => Http::response([], $github->rerun),
        '*actions/runs/55' => Http::response(['head_repository' => ['full_name' => 'acme/widgets'], 'event' => 'push', 'head_sha' => 'default-sha-1']),
        '*check-suites*' => Http::response(['check_suites' => []]),
        '*actions/runs*' => fn () => Http::response(['workflow_runs' => [['id' => 77, 'name' => 'audit', 'head_sha' => 'head-sha', 'status' => 'completed', 'conclusion' => 'failure', 'run_attempt' => 2]]], $github->runs),
        '*branches/yak*fix' => Http::response(['commit' => ['sha' => 'head-sha']]),
    ]);
});

/** @param  array<string, mixed>  $attributes */
function tasksG2BranchTask(array $attributes = []): YakTask
{
    return YakTask::factory()->awaitingCi()->create(['repo' => 'org/widgets', 'branch_name' => 'yak/fix', 'source' => 'manual', 'attempts' => 1, 'pr_number' => 7, 'pr_url' => 'https://github.com/acme/widgets/pull/7', ...$attributes]);
}

/** @param  array<string, mixed>  $attributes */
function tasksG2ParkedTask(array $attributes = []): YakTask
{
    return tasksG2BranchTask(['waiting_on_default_branch_at' => now(), 'default_branch_wait_checks' => ['Security Audit'], ...$attributes]);
}

/**
 * @param  array<string, mixed>  $row
 * @param  array<string, mixed>  $thread
 */
function tasksG2ThreadRow(array $row = [], array $thread = []): ThreadRepository
{
    return ThreadRepository::factory()->for(Thread::factory()->state($thread))->changes()->withPullRequest(7)
        ->create(['repo' => 'org/widgets', 'branch' => 'yak/fix', 'last_pushed_sha' => 'abc', ...$row]);
}

/** A thread branch that waits for the default branch to pass Security Audit. */
function tasksG2WaitingRow(array $thread = []): ThreadRepository
{
    return tasksG2ThreadRow(['waiting_on_default_branch_at' => now(), 'default_branch_wait_checks' => ['Security Audit'], 'ci_status' => 'failing', 'last_commit_sha' => 'abc'], $thread);
}

function tasksG2Holder(string $holder): YakTask|ThreadRepository
{
    return $holder === 'thread' ? tasksG2WaitingRow() : tasksG2ParkedTask();
}

/** @return int the number of requests whose address holds `$needle` */
function tasksG2Sent(string $needle): int
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), $needle))->count();
}

function tasksG2Unpark(): void
{
    app(DefaultBranchCi::class)->unparkReadyTasks(Repository::query()->where('slug', 'org/widgets')->sole());
}

test('a failure the default branch has too parks the task without a retry and says so', function (int $attempts, array $default, bool $isRecorded) {
    if ($isRecorded) {
        CiJobFailure::factory()->create(['repo' => 'org/widgets', 'branch' => 'main', 'job_name' => 'Security Audit']);
    }
    $this->github->branch = ['Security Audit' => 'failure'];
    $this->github->default = $default;
    $task = tasksG2BranchTask(['attempts' => $attempts, 'awaited_fix_task_ids' => [999]]);

    (new ProcessCIResultJob($task, false, '## Security Audit'))->handle();

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->attempts)->toBe($attempts)
        ->and($task->waiting_on_default_branch_at)->not->toBeNull()
        ->and($task->default_branch_wait_checks)->toBe(['Security Audit'])
        ->and($task->awaited_fix_task_ids)->toBeNull();
    Queue::assertNotPushed(RetryYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Progress
        && str_contains($job->message, 'Security Audit also fails on main'));
})->with([
    'with tries left' => [1, ['Security Audit' => 'failure'], false],
    'with none left' => [3, ['Security Audit' => 'failure'], false],
    'recorded while the newest commit there is checked' => [1, [], true],
]);

test('a branch behind a default branch that passes its failures is updated instead of retried', function () {
    $this->github->branch = ['Tests' => 'failure'];
    $this->github->default = ['Tests' => 'success'];
    $this->github->behind = 3;
    $task = tasksG2BranchTask();

    (new ProcessCIResultJob($task, false, '## Tests'))->handle();

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->attempts)->toBe(1)
        ->and($task->default_branch_synced_sha)->toBe('default-sha-1')
        ->and(tasksG2Sent('pulls/7/update-branch'))->toBe(1);
    Queue::assertNotPushed(RetryYakJob::class);
});

test('any other failure goes to the normal retry', function (array $github, ?string $synced, int $updates) {
    foreach ([...['branch' => ['Tests' => 'failure'], 'default' => ['Tests' => 'success'], 'behind' => 3], ...$github] as $key => $value) {
        $this->github[$key] = $value;
    }
    $task = tasksG2BranchTask(['default_branch_synced_sha' => $synced]);

    (new ProcessCIResultJob($task, false, '## Tests'))->handle();

    expect($task->refresh()->status)->toBe(TaskStatus::Retrying)
        ->and($task->waiting_on_default_branch_at)->toBeNull()
        ->and(tasksG2Sent('update-branch'))->toBe($updates);
    Queue::assertPushed(RetryYakJob::class);
})->with([
    'the same default branch head was synced' => [[], 'default-sha-1', 0],
    'the branch is current' => [['behind' => 0], null, 0],
    'the update hits a conflict' => [['update' => 422], null, 1],
    'partly shared with the default branch' => [['branch' => ['Tests' => 'failure', 'Audit' => 'failure'], 'default' => ['Audit' => 'failure']], null, 0],
    'the default branch has no checks' => [['default' => []], null, 0],
    'no check failed' => [['branch' => []], null, 0],
    'GitHub cannot be read' => [['broken' => true], null, 0],
]);

test('only one caller claims a default branch head when green jobs race', function () {
    $task = tasksG2BranchTask();
    $stale = YakTask::query()->findOrFail($task->id);
    $defaultBranchCi = app(DefaultBranchCi::class);

    expect($defaultBranchCi->claimDefaultBranchHead($task, $this->repository))->toBe('default-sha-1')
        ->and($defaultBranchCi->claimDefaultBranchHead($stale, $this->repository))->toBeNull();

    $this->github->head = 'default-sha-2';
    expect($defaultBranchCi->claimDefaultBranchHead($task, $this->repository))->toBe('default-sha-2');
});

test('a parked task is not failed by the CI timeout, and is after the wait limit with a clear stop', function () {
    $task = tasksG2ParkedTask(['waiting_on_default_branch_at' => now()->subHours(23), 'updated_at' => now()->subHours(23)]);
    $this->github->default = ['Security Audit' => 'failure'];

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingCi);
    Queue::assertNothingPushed();

    $this->travel(1)->hours();
    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->completed_at)->not->toBeNull()
        ->and($task->stop_kind)->toBe(StopKind::YakStopped)
        ->and($task->stop_summary)->toContain('default branch kept failing the same CI')->toContain('Security Audit')
        ->and($task->waiting_on_default_branch_at)->toBeNull()
        ->and($task->default_branch_wait_checks)->toBeNull();

    // A retry that waits for CI again is not overdue at once.
    $task->update(['status' => TaskStatus::Retrying]);
    $task->update(['status' => TaskStatus::AwaitingCi, 'completed_at' => null]);
    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingCi);
});

test('a green job on the default branch updates a parked pull request branch and waits for CI', function () {
    $task = tasksG2ParkedTask();
    $this->github->default = ['Security Audit' => 'success'];
    $this->github->behind = 1;

    (new RecordCiJobGreenJob($this->repository->id, [
        'workflow_job' => ['run_id' => 55, 'head_sha' => 'default-sha-1', 'head_branch' => 'main', 'name' => 'Security Audit', 'workflow_name' => 'CI', 'completed_at' => now()->toIso8601String()],
    ]))->handle(app(AppService::class), app(CiFailureIntake::class), app(DefaultBranchCi::class));

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->waiting_on_default_branch_at)->toBeNull()
        ->and($task->default_branch_wait_checks)->toBeNull()
        ->and($task->attempts)->toBe(1)
        ->and($task->default_branch_synced_sha)->toBe('default-sha-1')
        ->and(tasksG2Sent('pulls/7/update-branch'))->toBe(1)
        ->and($task->logs()->where('message', DefaultBranchCi::RESYNCED_LOG_MESSAGE)->exists())->toBeTrue();
});

test('a parked task without a pull request is updated through a merge', function () {
    $task = tasksG2ParkedTask(['pr_number' => null, 'pr_url' => null]);
    $this->github->default = ['Security Audit' => 'success'];
    $this->github->behind = 1;

    tasksG2Unpark();

    expect(tasksG2Sent('/merges'))->toBe(1)
        ->and($task->refresh()->waiting_on_default_branch_at)->toBeNull();
});

test('a branch stays parked until every check it waits for passes', function (string $holder) {
    $waiting = tasksG2Holder($holder);
    $waiting->forceFill(['default_branch_wait_checks' => ['Security Audit', 'Lint']])->save();
    $this->github->default = ['Security Audit' => 'success', 'Lint' => 'failure'];
    $this->github->behind = 1;

    tasksG2Unpark();

    expect($waiting->refresh()->waiting_on_default_branch_at)->not->toBeNull()
        ->and(tasksG2Sent('update-branch'))->toBe(0);
})->with(['thread', 'task']);

test('a merge conflict while unparking ends the wait and goes back to the agent', function (string $holder) {
    $waiting = tasksG2Holder($holder);
    $this->github->default = ['Security Audit' => 'success'];
    $this->github->behind = 1;
    $this->github->update = 422;

    tasksG2Unpark();

    expect($waiting->refresh()->waiting_on_default_branch_at)->toBeNull()
        ->and($waiting->default_branch_wait_checks)->toBeNull();
    $waiting instanceof YakTask
        ? Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->passed === false && str_contains((string) $job->output, 'merge conflict'))
        : Queue::assertPushed(RetryRepositoryCiJob::class, fn (RetryRepositoryCiJob $job): bool => $job->threadRepositoryId === $waiting->id && $job->conflictingDefaultBranch === 'main');
})->with(['thread', 'task']);

test('a waiting branch that is up to date gets its failed jobs again, or the agent when GitHub refuses', function (string $holder, int $status, bool $isRepeated) {
    $waiting = tasksG2Holder($holder);
    $this->github->default = ['Security Audit' => 'success'];
    $this->github->rerun = $status;

    // Several jobs can turn green at once.
    tasksG2Unpark();
    tasksG2Unpark();

    expect(tasksG2Sent('update-branch'))->toBe(0)
        ->and(tasksG2Sent('/rerun-failed-jobs'))->toBe(1)
        ->and($waiting->refresh()->waiting_on_default_branch_at)->toBeNull();
    if ($waiting instanceof YakTask) {
        Queue::assertPushed(ProcessCIResultJob::class, $isRepeated ? 0 : 1);
    } else {
        Queue::assertPushed(RetryRepositoryCiJob::class, $isRepeated ? 0 : 1);
        expect($waiting->ci_status)->toBe($isRepeated ? 'running' : 'failing');
    }
})->with(['thread', 'task'])->with(['repeated' => [201, true], 'refused' => [403, false]]);

test('a branch keeps waiting when GitHub fails for a moment, and goes on at the next look', function (string $holder, int $rerun, int $runs) {
    $waiting = tasksG2Holder($holder);
    $this->github->default = ['Security Audit' => 'success'];
    $this->github->rerun = $rerun;
    $this->github->runs = $runs;

    tasksG2Unpark();

    expect($waiting->refresh()->waiting_on_default_branch_at)->not->toBeNull();
    Queue::assertNotPushed(ProcessCIResultJob::class);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);

    $this->github->rerun = 201;
    $this->github->runs = 200;
    tasksG2Unpark();

    expect($waiting->refresh()->waiting_on_default_branch_at)->toBeNull();
})->with(['thread', 'task'])->with(['the runs cannot be read' => [201, 500], 'the repeat gets an error' => [502, 200]]);

test('a task already updated from this default branch commit gets its failed jobs again', function () {
    $task = tasksG2ParkedTask(['default_branch_synced_sha' => 'default-sha-1']);
    $this->github->default = ['Security Audit' => 'success'];

    tasksG2Unpark();

    expect(tasksG2Sent('rerun-failed-jobs'))->toBe(1)
        ->and($task->refresh()->waiting_on_default_branch_at)->toBeNull();
});

test('a branch is not updated while a turn works on it', function (string $holder) {
    $thread = Thread::factory()->create();
    $waiting = $holder === 'thread' ? tasksG2WaitingRow() : tasksG2ParkedTask(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['thread_id' => $waiting->thread_id, 'turn_state' => 'running']);
    $this->github->default = ['Security Audit' => 'success'];
    $this->github->behind = 1;

    tasksG2Unpark();

    expect(tasksG2Sent('update-branch'))->toBe(0)
        ->and($waiting->refresh()->waiting_on_default_branch_at)->not->toBeNull();
})->with(['thread', 'task']);

test('a branch Yak may not work on is left alone', function (string $holder, array $attributes) {
    $waiting = $holder === 'task' ? tasksG2ParkedTask($attributes) : tasksG2WaitingRow($attributes);
    $this->github->default = ['Security Audit' => 'success'];
    $this->github->behind = 1;

    tasksG2Unpark();

    expect(tasksG2Sent('update-branch'))->toBe(0);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
    Queue::assertNotPushed(ProcessCIResultJob::class);
})->with([
    'a closed thread' => ['thread', ['status' => 'closed', 'closed_at' => '2026-12-20 10:00:00']],
    'a thread on a computer' => ['thread', ['owner_side' => 'device']],
    'a task with a merged pull request' => ['task', ['pr_merged_at' => '2026-12-20 10:00:00']],
    'a task with a closed pull request' => ['task', ['pr_closed_at' => '2026-12-20 10:00:00']],
]);

test('merging the pull request settles a task still waiting on the default branch', function () {
    $task = tasksG2ParkedTask();

    app(RecordPullRequestOutcome::class)->record((string) $task->pr_url, merged: true);

    expect($task->refresh()->status)->toBe(TaskStatus::Success)
        ->and($task->waiting_on_default_branch_at)->toBeNull()
        ->and($task->default_branch_wait_checks)->toBeNull();
});

test('the CI timeout wakes a branch that no webhook woke', function (string $holder) {
    $waiting = tasksG2Holder($holder);
    $this->github->default = ['Security Audit' => 'success'];
    $this->github->behind = 1;

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect(tasksG2Sent('pulls/7/update-branch'))->toBe(1)
        ->and($waiting->refresh()->waiting_on_default_branch_at)->toBeNull();
})->with(['thread', 'task']);

test('the checks of the default branch are read once for all waiting branches', function () {
    tasksG2WaitingRow();
    tasksG2WaitingRow();
    $this->github->default = ['Security Audit' => 'success'];
    $this->github->behind = 1;

    tasksG2Unpark();

    expect(tasksG2Sent('commits/main/check-runs'))->toBe(1)
        ->and(ThreadRepository::query()->where('ci_status', 'running')->count())->toBe(2);
});

test('a thread branch with a failure from the default branch waits without a turn and hears it', function () {
    $this->github->branch = ['Security Audit' => 'failure'];
    $this->github->default = ['Security Audit' => 'failure'];
    $row = tasksG2ThreadRow(['pull_request_state' => 'open']);
    YakTask::factory()->success()->create(['thread_id' => $row->thread_id, 'repo' => 'org/widgets']);

    app(RepositoryCiRetry::class)->handleResult($row, false, '## Security Audit', 'abc');

    expect($row->refresh()->default_branch_wait_checks)->toBe(['Security Audit'])
        ->and($row->waiting_on_default_branch_at)->not->toBeNull()
        ->and($row->ci_status)->toBe('failing')
        ->and($row->ci_retry_count)->toBe(0);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Progress && str_contains($job->message, 'Security Audit also fails on main'));
});

test('a thread branch behind a passing default branch is updated once for each head of it, with no retry', function () {
    $this->github->branch = ['Security Audit' => 'failure'];
    $this->github->default = ['Security Audit' => 'success'];
    $this->github->behind = 18;
    $row = tasksG2ThreadRow();
    $retry = app(RepositoryCiRetry::class);

    $retry->handleResult($row, false, '## Security Audit', 'abc');

    expect(tasksG2Sent('pulls/7/update-branch'))->toBe(1)
        ->and($row->refresh()->ci_status)->toBe('running')
        ->and($row->ci_retry_count)->toBe(0);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);

    $retry->handleResult($row, false, '## Security Audit', 'abc');

    Queue::assertPushed(RetryRepositoryCiJob::class, fn (RetryRepositoryCiJob $job): bool => $job->conflictingDefaultBranch === null);
    expect(tasksG2Sent('pulls/7/update-branch'))->toBe(1);
});

test('a thread branch that cannot be updated gets a fix turn', function (array $default, int $behind, int $updates, ?string $conflicting) {
    $this->github->branch = ['Security Audit' => 'failure'];
    $this->github->default = $default;
    $this->github->behind = $behind;
    $this->github->update = 422;
    $row = tasksG2ThreadRow();

    app(RepositoryCiRetry::class)->handleResult($row, false, '## Security Audit', 'abc');

    expect(tasksG2Sent('update-branch'))->toBe($updates)
        ->and($row->refresh()->ci_status)->toBe('failing');
    Queue::assertPushed(RetryRepositoryCiJob::class, fn (RetryRepositoryCiJob $job): bool => $job->conflictingDefaultBranch === $conflicting);
})->with([
    'the update conflicts, so the turn merges first' => [['Security Audit' => 'success'], 3, 1, 'main'],
    'the branch is current' => [['Security Audit' => 'success'], 0, 0, null],
    'the default branch has no checks' => [[], 18, 0, null],
]);

test('a thread branch stops waiting after the limit and says so', function () {
    $row = tasksG2WaitingRow();
    YakTask::factory()->success()->create(['thread_id' => $row->thread_id, 'repo' => 'org/widgets']);
    $this->github->default = ['Security Audit' => 'failure'];
    $this->travel(25)->hours();

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($row->refresh()->waiting_on_default_branch_at)->toBeNull();
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => str_contains($job->message, '24 hours of waiting for main'));
});

test('any newer answer about the branch ends its wait', function (Closure $answer) {
    $row = tasksG2WaitingRow();
    $answer($row);
    $this->github->default = ['Security Audit' => 'success'];
    $this->github->behind = 1;

    tasksG2Unpark();

    expect($row->refresh()->waiting_on_default_branch_at)->toBeNull()
        ->and($row->default_branch_wait_checks)->toBeNull()
        ->and(Http::recorded())->toHaveCount(0);
})->with([
    'a new result' => fn (ThreadRepository $row) => app(RepositoryCiRetry::class)->handleResult($row, true, null, 'abc'),
    'a new push' => fn (ThreadRepository $row) => $row->recordPush($row->thread, 'other-sha'),
    'a failure of a newer commit, recorded by the task' => fn (ThreadRepository $row) => $row->recordChecks('failing', 'other-sha'),
]);

test('a CI turn that changed nothing gives up on its own branch, not on one that waits for the default branch', function (bool $isWaiting) {
    $row = $isWaiting ? tasksG2WaitingRow() : tasksG2ThreadRow(['ci_status' => 'failing']);
    $task = YakTask::factory()->success()->create(['thread_id' => $row->thread_id, 'repo' => 'org/widgets']);
    $run = TaskRun::factory()->create(['thread_id' => $row->thread_id, 'yak_task_id' => $task->id, 'prompt' => RepositoryTurnPrompts::ciFailure($row, 'output')]);

    app(RepositoryCiRetry::class)->afterTurn($run);

    Queue::assertPushed(SendNotificationJob::class, $isWaiting ? 0 : 1);
})->with(['waiting' => true, 'not waiting' => false]);
