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
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\CiFailure\CiFailureIntake;
use App\Services\DefaultBranchCi;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\Services\Threads\PullRequests\RepositoryTurnPrompts;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 99999);
    config()->set('yak.max_attempts', 2);
    GitHubInstallationToken::factory()->create([
        'installation_id' => 99999,
        'token' => 'ghs_test_token',
        'expires_at' => now()->addHour(),
    ]);

    $this->repository = Repository::factory()->create([
        'slug' => 'org/widgets',
        'github_full_name' => 'acme/widgets',
        'default_branch' => 'main',
        'ci_system' => 'github_actions',
    ]);

    $this->task = YakTask::factory()->awaitingCi()->create([
        'repo' => 'org/widgets',
        'branch_name' => 'yak/fix',
        'source' => 'manual',
        'attempts' => 1,
        'pr_number' => 7,
        'pr_url' => 'https://github.com/acme/widgets/pull/7',
    ]);
});

/**
 * @param  array<string, string>  $checks  check name => conclusion
 * @return array<string, mixed>
 */
function checkRuns(array $checks): array
{
    return ['check_runs' => array_map(
        fn (string $name, string $conclusion): array => ['name' => $name, 'conclusion' => $conclusion],
        array_keys($checks),
        array_values($checks),
    )];
}

/**
 * @param  array<string, string>  $branchChecks
 * @param  array<string, string>  $defaultChecks
 * @param  array<string, mixed>  $extra  more URL patterns
 */
function fakeGitHubChecks(array $branchChecks, array $defaultChecks, int $behindBy = 0, array $extra = []): void
{
    Http::fake($extra + [
        '*commits/yak/fix/check-runs*' => Http::response(checkRuns($branchChecks)),
        '*commits/main/check-runs*' => Http::response(checkRuns($defaultChecks)),
        '*compare/main...*' => Http::response(['behind_by' => $behindBy]),
        '*branches/main' => Http::response(['commit' => ['sha' => 'default-sha-1']]),
        '*pulls/7/update-branch' => Http::response(['message' => 'Updating pull request branch.'], 202),
        '*merges' => Http::response(['sha' => 'merge-sha'], 201),
    ]);
}

function sentTo(string $needle): bool
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), $needle))->isNotEmpty();
}

test('a failure the default branch shares parks the task without a retry and says so', function () {
    Queue::fake();
    fakeGitHubChecks(['Security Audit' => 'failure'], ['Security Audit' => 'failure']);

    (new ProcessCIResultJob($this->task, false, '## Security Audit'))->handle();

    $task = $this->task->fresh();
    expect($task->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->attempts)->toBe(1)
        ->and($task->waiting_on_default_branch_at)->not->toBeNull()
        ->and($task->default_branch_wait_checks)->toBe(['Security Audit']);

    Queue::assertNotPushed(RetryYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Progress
        && str_contains($job->message, 'Security Audit')
        && str_contains($job->message, 'main'));
});

test('a parked task is not failed by yak:timeout-ci', function () {
    Queue::fake();
    $this->task->update([
        'waiting_on_default_branch_at' => now()->subHours(5),
        'default_branch_wait_checks' => ['Security Audit'],
        'updated_at' => now()->subHours(5),
    ]);

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
    Queue::assertNothingPushed();
});

test('a retry after the wait limit waits for CI again and is not failed at once', function () {
    Queue::fake();
    $this->task->update(['waiting_on_default_branch_at' => now()->subHours(25), 'default_branch_wait_checks' => ['Security Audit']]);
    $this->artisan('yak:timeout-ci')->assertSuccessful();

    $task = $this->task->fresh();
    expect($task->status)->toBe(TaskStatus::Failed);
    $task->update(['status' => TaskStatus::Retrying]);
    $task->update(['status' => TaskStatus::AwaitingCi, 'completed_at' => null]);
    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
});

test('a task parked past the wait limit is failed with a clear stop', function () {
    Queue::fake();
    $this->task->update([
        'waiting_on_default_branch_at' => now()->subHours(25),
        'default_branch_wait_checks' => ['Security Audit'],
    ]);

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    $task = $this->task->fresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->stop_kind)->toBe(StopKind::YakStopped)
        ->and($task->stop_summary)->toContain('default branch kept failing the same checks')
        ->and($task->stop_summary)->toContain('Security Audit');
});

test('a default branch check going green updates a parked pull request branch and waits for CI', function () {
    Queue::fake();
    $this->task->update([
        'waiting_on_default_branch_at' => now()->subHour(),
        'default_branch_wait_checks' => ['Security Audit'],
    ]);
    fakeGitHubChecks([], ['Security Audit' => 'success'], behindBy: 1, extra: [
        '*actions/runs/55' => Http::response(['head_repository' => ['full_name' => 'acme/widgets'], 'event' => 'push', 'head_sha' => 'default-sha-1']),
    ]);

    (new RecordCiJobGreenJob($this->repository->id, [
        'workflow_job' => ['run_id' => 55, 'head_sha' => 'default-sha-1', 'head_branch' => 'main', 'name' => 'Security Audit', 'workflow_name' => 'CI', 'completed_at' => now()->toIso8601String()],
    ]))->handle(app(AppService::class), app(CiFailureIntake::class), app(DefaultBranchCi::class));

    $task = $this->task->fresh();
    expect($task->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->waiting_on_default_branch_at)->toBeNull()
        ->and($task->default_branch_wait_checks)->toBeNull()
        ->and($task->attempts)->toBe(1)
        ->and(sentTo('pulls/7/update-branch'))->toBeTrue();
    expect($task->logs()->where('message', DefaultBranchCi::RESYNCED_LOG_MESSAGE)->exists())->toBeTrue();
});

test('a parked task without a pull request is updated through a merge', function () {
    Queue::fake();
    $this->task->update([
        'pr_number' => null,
        'pr_url' => null,
        'waiting_on_default_branch_at' => now(),
        'default_branch_wait_checks' => ['Security Audit'],
    ]);
    fakeGitHubChecks([], ['Security Audit' => 'success'], behindBy: 1);

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect(sentTo('/merges'))->toBeTrue()
        ->and($this->task->fresh()->waiting_on_default_branch_at)->toBeNull();
});

test('a parked task stays parked while the default branch still fails its checks', function () {
    Queue::fake();
    $this->task->update(['waiting_on_default_branch_at' => now(), 'default_branch_wait_checks' => ['Security Audit']]);
    fakeGitHubChecks([], ['Security Audit' => 'failure']);

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect($this->task->fresh()->waiting_on_default_branch_at)->not->toBeNull()
        ->and(sentTo('update-branch'))->toBeFalse();
});

test('a merge conflict while unparking sends the task through the normal retry', function () {
    Queue::fake();
    $this->task->update(['waiting_on_default_branch_at' => now(), 'default_branch_wait_checks' => ['Security Audit']]);
    fakeGitHubChecks([], ['Security Audit' => 'success'], behindBy: 1, extra: [
        '*pulls/7/update-branch' => Http::response(['message' => 'merge conflict'], 422),
    ]);

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect(sentTo('pulls/7/update-branch'))->toBeTrue()
        ->and($this->task->fresh()->waiting_on_default_branch_at)->toBeNull();
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->passed === false);
});

test('a behind branch whose failures pass on the default branch is synced once instead of retried', function () {
    Queue::fake();
    fakeGitHubChecks(['Tests' => 'failure'], ['Tests' => 'success'], behindBy: 3);

    (new ProcessCIResultJob($this->task, false, '## Tests'))->handle();

    $task = $this->task->fresh();
    expect($task->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->attempts)->toBe(1)
        ->and($task->default_branch_synced_sha)->toBe('default-sha-1')
        ->and(sentTo('pulls/7/update-branch'))->toBeTrue();
    Queue::assertNotPushed(RetryYakJob::class);
});

test('a second red on the same default branch head retries normally', function () {
    Queue::fake();
    $this->task->update(['default_branch_synced_sha' => 'default-sha-1']);
    fakeGitHubChecks(['Tests' => 'failure'], ['Tests' => 'success'], behindBy: 3);

    (new ProcessCIResultJob($this->task, false, '## Tests'))->handle();

    expect($this->task->fresh()->status)->toBe(TaskStatus::Retrying)
        ->and($this->task->fresh()->attempts)->toBe(2)
        ->and(sentTo('update-branch'))->toBeFalse();
    Queue::assertPushed(RetryYakJob::class);
});

test('a branch that is not behind retries without a sync', function () {
    Queue::fake();
    fakeGitHubChecks(['Tests' => 'failure'], ['Tests' => 'success'], behindBy: 0);

    (new ProcessCIResultJob($this->task, false, '## Tests'))->handle();

    expect($this->task->fresh()->status)->toBe(TaskStatus::Retrying);
    expect(sentTo('update-branch'))->toBeFalse();
});

test('a merge conflict during the sync falls through to the retry', function () {
    Queue::fake();
    fakeGitHubChecks(['Tests' => 'failure'], ['Tests' => 'success'], behindBy: 2, extra: [
        '*pulls/7/update-branch' => Http::response(['message' => 'merge conflict'], 422),
    ]);

    (new ProcessCIResultJob($this->task, false, '## Tests'))->handle();

    expect($this->task->fresh()->status)->toBe(TaskStatus::Retrying);
    Queue::assertPushed(RetryYakJob::class);
});

test('a failure partly shared with the default branch retries as today', function () {
    Queue::fake();
    fakeGitHubChecks(['Tests' => 'failure', 'Security Audit' => 'failure'], ['Security Audit' => 'failure'], behindBy: 2);

    (new ProcessCIResultJob($this->task, false, '## Tests'))->handle();

    expect($this->task->fresh()->status)->toBe(TaskStatus::Retrying)
        ->and($this->task->fresh()->waiting_on_default_branch_at)->toBeNull();
    expect(sentTo('update-branch'))->toBeFalse();
});

test('GitHub read errors fall through to the normal retry', function () {
    Queue::fake();
    Http::fake(['*' => Http::response(['message' => 'boom'], 500)]);

    (new ProcessCIResultJob($this->task, false, '## Tests'))->handle();

    expect($this->task->fresh()->status)->toBe(TaskStatus::Retrying)
        ->and($this->task->fresh()->waiting_on_default_branch_at)->toBeNull();
    Queue::assertPushed(RetryYakJob::class);
});

test('a shared failure parks the task even with no retries left', function () {
    Queue::fake();
    $this->task->update(['attempts' => 2]);
    fakeGitHubChecks(['Security Audit' => 'failure'], ['Security Audit' => 'failure']);

    (new ProcessCIResultJob($this->task, false, '## Security Audit'))->handle();

    expect($this->task->fresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($this->task->fresh()->waiting_on_default_branch_at)->not->toBeNull();
});

test('only one caller claims a default branch head when green jobs race', function () {
    fakeGitHubChecks([], ['Security Audit' => 'success']);
    $first = YakTask::query()->findOrFail($this->task->id);
    $stale = YakTask::query()->findOrFail($this->task->id);

    $defaultBranchCi = app(DefaultBranchCi::class);

    expect($defaultBranchCi->claimDefaultBranchHead($first, $this->repository))->not->toBeNull()
        ->and($defaultBranchCi->claimDefaultBranchHead($stale, $this->repository))->toBeNull();
});

describe('a thread branch', function () {
    beforeEach(function () {
        $this->row = ThreadRepository::factory()->for(Thread::factory())->withPullRequest(7)->create(['repo' => 'org/widgets', 'branch' => 'yak/fix']);
    });

    test('behind a default branch that passes its failing checks is updated once per default branch head, with no retry', function () {
        Queue::fake();
        fakeGitHubChecks(['Security Audit' => 'failure'], ['Security Audit' => 'success'], behindBy: 18);
        $retry = app(RepositoryCiRetry::class);

        $retry->handleResult($this->row, false, '## Security Audit', 'abc');

        expect(sentTo('pulls/7/update-branch'))->toBeTrue()
            ->and($this->row->refresh()->ci_status)->toBe('running')
            ->and($this->row->ci_retry_count)->toBe(0);
        Queue::assertNotPushed(RetryRepositoryCiJob::class);

        $retry->handleResult($this->row, false, '## Security Audit', 'abd');

        Queue::assertPushed(RetryRepositoryCiJob::class, fn (RetryRepositoryCiJob $job): bool => $job->conflictingDefaultBranch === null);
    });

    test('whose update conflicts gets a fix turn that merges the default branch first', function () {
        Queue::fake();
        fakeGitHubChecks(['Security Audit' => 'failure'], ['Security Audit' => 'success'], behindBy: 3, extra: [
            '*pulls/7/update-branch' => Http::response(['message' => 'merge conflict'], 422),
        ]);

        app(RepositoryCiRetry::class)->handleResult($this->row, false, '## Security Audit', 'abc');

        expect($this->row->refresh()->ci_status)->toBe('failing');
        Queue::assertPushed(RetryRepositoryCiJob::class, fn (RetryRepositoryCiJob $job): bool => $job->conflictingDefaultBranch === 'main');
    });

    test('behind a default branch that fails the same check or has no checks is not updated', function (array $defaultChecks) {
        Queue::fake();
        fakeGitHubChecks(['Security Audit' => 'failure'], $defaultChecks, behindBy: 18);

        app(RepositoryCiRetry::class)->handleResult($this->row, false, '## Security Audit', 'abc');

        expect(sentTo('update-branch'))->toBeFalse();
        Queue::assertPushed(RetryRepositoryCiJob::class);
    })->with([
        'fails the same check' => [['Security Audit' => 'failure']],
        'has no checks' => [[]],
    ]);

    test('that is current with the default branch goes straight to a fix turn', function () {
        Queue::fake();
        fakeGitHubChecks(['Security Audit' => 'failure'], ['Security Audit' => 'success']);

        app(RepositoryCiRetry::class)->handleResult($this->row, false, '## Security Audit', 'abc');

        expect(sentTo('update-branch'))->toBeFalse();
        Queue::assertPushed(RetryRepositoryCiJob::class);
    });
});

test('a parked task whose pull request was merged is never unparked or retried', function () {
    Queue::fake();
    $this->task->update(['waiting_on_default_branch_at' => now(), 'default_branch_wait_checks' => ['Security Audit'], 'pr_merged_at' => now()]);
    fakeGitHubChecks([], ['Security Audit' => 'success'], extra: [
        '*pulls/7/update-branch' => Http::response(['message' => 'merge conflict'], 422),
    ]);

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect(sentTo('update-branch'))->toBeFalse();
    Queue::assertNotPushed(ProcessCIResultJob::class);
});

test('a CI failure on a merged pull request starts no retry', function () {
    Queue::fake();
    $this->task->update(['pr_merged_at' => now()]);
    fakeGitHubChecks(['Tests' => 'failure'], ['Tests' => 'success']);

    (new ProcessCIResultJob($this->task, false, '## Tests'))->handle();

    expect($this->task->fresh()->attempts)->toBe(1);
    Queue::assertNotPushed(RetryYakJob::class);
    expect($this->task->logs()->where('message', 'CI result for a merged or closed pull request ignored')->exists())->toBeTrue();
});

test('merging the pull request settles a task still waiting on the default branch', function () {
    $this->task->update(['waiting_on_default_branch_at' => now(), 'default_branch_wait_checks' => ['Security Audit']]);

    app(RecordPullRequestOutcome::class)->record((string) $this->task->pr_url, merged: true);

    $task = $this->task->fresh();
    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->waiting_on_default_branch_at)->toBeNull()
        ->and($task->default_branch_wait_checks)->toBeNull();
});

test('a failure recorded on the default branch parks the task while the newest commit there is still being checked', function () {
    Queue::fake();
    CiJobFailure::factory()->create(['repo' => 'org/widgets', 'branch' => 'main', 'job_name' => 'Security Audit']);
    fakeGitHubChecks(['Security Audit' => 'failure'], []);

    (new ProcessCIResultJob($this->task, false, '## Security Audit'))->handle();

    expect($this->task->fresh()->default_branch_wait_checks)->toBe(['Security Audit']);
    Queue::assertNotPushed(RetryYakJob::class);
});

/**
 * A thread branch that waits for main to pass Security Audit.
 *
 * @param  array<string, mixed>  $thread
 */
function waitingThreadBranch(array $thread = []): ThreadRepository
{
    $row = ThreadRepository::factory()->for(Thread::factory()->state($thread))->changes()->withPullRequest(7)->create(['repo' => 'org/widgets', 'branch' => 'yak/fix', 'pull_request_state' => 'open', 'last_pushed_sha' => 'yak/fix']);
    fakeGitHubChecks(['Security Audit' => 'failure'], ['Security Audit' => 'failure']);
    app(RepositoryCiRetry::class)->handleResult($row, false, '## Security Audit', 'yak/fix');
    Http::swap(new Factory);

    return $row->refresh();
}

test('a thread branch with a failure from the default branch waits without a turn and is updated once it passes there', function () {
    Queue::fake();
    $row = waitingThreadBranch();

    expect($row->default_branch_wait_checks)->toBe(['Security Audit'])
        ->and($row->waiting_on_default_branch_at)->not->toBeNull()
        ->and($row->ci_status)->toBe('failing')
        ->and($row->ci_retry_count)->toBe(0);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);

    fakeGitHubChecks([], ['Security Audit' => 'success'], behindBy: 1);
    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect($row->refresh()->waiting_on_default_branch_at)->toBeNull()
        ->and($row->default_branch_wait_checks)->toBeNull()
        ->and($row->ci_status)->toBe('running')
        ->and(sentTo('pulls/7/update-branch'))->toBeTrue();
});

test('a thread hears that its branch waits for the default branch', function () {
    Queue::fake();
    $row = ThreadRepository::factory()->for(Thread::factory())->changes()->withPullRequest(7)->create(['repo' => 'org/widgets', 'branch' => 'yak/fix', 'pull_request_state' => 'open']);
    YakTask::factory()->success()->create(['thread_id' => $row->thread_id, 'repo' => 'org/widgets']);
    fakeGitHubChecks(['Security Audit' => 'failure'], ['Security Audit' => 'failure']);

    app(RepositoryCiRetry::class)->handleResult($row, false, '## Security Audit', 'yak/fix');

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Progress && str_contains($job->message, 'Security Audit also fails on main'));
});

test('a merge conflict on a waiting thread branch ends the wait and goes to the agent', function () {
    Queue::fake();
    $row = waitingThreadBranch();
    fakeGitHubChecks([], ['Security Audit' => 'success'], behindBy: 1, extra: ['*pulls/7/update-branch' => Http::response(['message' => 'merge conflict'], 422)]);

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect($row->refresh()->waiting_on_default_branch_at)->toBeNull();
    Queue::assertPushed(RetryRepositoryCiJob::class, fn (RetryRepositoryCiJob $job): bool => $job->threadRepositoryId === $row->id && $job->conflictingDefaultBranch === 'main');
});

/** A waiting thread branch, or null when the parked task of this test waits. */
function waitingHolder(string $holder): ?ThreadRepository
{
    if ($holder === 'thread') {
        return waitingThreadBranch();
    }

    test()->task->update(['waiting_on_default_branch_at' => now(), 'default_branch_wait_checks' => ['Security Audit']]);

    return null;
}

/** GitHub's answers about an up to date branch whose one failed workflow run is asked to run again. */
function fakeRepeatableRun(int $rerunStatus, int $runsStatus = 200): void
{
    fakeGitHubChecks([], ['Security Audit' => 'success'], behindBy: 0, extra: [
        '*actions/runs/77/rerun-failed-jobs' => Http::response([], $rerunStatus),
        '*check-suites*' => Http::response(['check_suites' => []]),
        '*actions/runs*' => Http::response(['workflow_runs' => [['id' => 77, 'name' => 'audit', 'head_sha' => 'head-sha', 'status' => 'completed', 'conclusion' => 'failure', 'run_attempt' => 2]]], $runsStatus),
        '*branches/yak*fix' => Http::response(['commit' => ['sha' => 'head-sha']]),
    ]);
}

test('a waiting branch that is up to date gets its failed jobs again, or the agent when GitHub refuses', function (string $holder, int $status, bool $isRepeated) {
    Queue::fake();
    $row = waitingHolder($holder);
    fakeRepeatableRun($status);

    // Several jobs can turn green at once.
    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);
    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect(sentTo('update-branch'))->toBeFalse()
        ->and(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/rerun-failed-jobs')))->toHaveCount(1)
        ->and(($row ?? $this->task)->refresh()->waiting_on_default_branch_at)->toBeNull();
    $row === null
        ? Queue::assertPushed(ProcessCIResultJob::class, $isRepeated ? 0 : 1)
        : Queue::assertPushed(RetryRepositoryCiJob::class, $isRepeated ? 0 : 1);
    if ($row !== null) {
        expect($row->ci_status)->toBe($isRepeated ? 'running' : 'failing');
    }
})->with(['thread', 'task'])->with(['repeated' => [201, true], 'refused' => [403, false]]);

test('a branch keeps waiting when GitHub fails for a moment, and goes on at the next look', function (string $holder, int $rerunStatus, int $runsStatus) {
    Queue::fake();
    $row = waitingHolder($holder);
    fakeRepeatableRun($rerunStatus, $runsStatus);

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect(($row ?? $this->task)->refresh()->waiting_on_default_branch_at)->not->toBeNull();
    Queue::assertNotPushed(ProcessCIResultJob::class);
    Queue::assertNotPushed(RetryRepositoryCiJob::class);

    Http::swap(new Factory);
    fakeRepeatableRun(201);
    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect(($row ?? $this->task)->refresh()->waiting_on_default_branch_at)->toBeNull()
        ->and(sentTo('rerun-failed-jobs'))->toBeTrue();
})->with(['thread', 'task'])->with(['the runs cannot be read' => [201, 500], 'the repeat gets an error' => [502, 200]]);

test('a task already updated from this default branch commit gets its failed jobs again', function () {
    Queue::fake();
    waitingHolder('task');
    $this->task->update(['default_branch_synced_sha' => 'default-sha-1']);
    fakeRepeatableRun(201);

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect(sentTo('rerun-failed-jobs'))->toBeTrue()
        ->and($this->task->fresh()->waiting_on_default_branch_at)->toBeNull();
});

test('a branch is not updated while a turn works on it', function (string $holder) {
    Queue::fake();
    $row = waitingHolder($holder);
    TaskRun::factory()->create(['thread_id' => $row->thread_id ?? $this->task->thread_id, 'turn_state' => 'running']);
    fakeGitHubChecks([], ['Security Audit' => 'success'], behindBy: 1);

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect(sentTo('update-branch'))->toBeFalse()
        ->and(($row ?? $this->task)->refresh()->waiting_on_default_branch_at)->not->toBeNull();
})->with(['thread', 'task']);

test('any newer answer about the branch ends its wait', function (Closure $answer) {
    Queue::fake();
    $row = waitingThreadBranch();
    $answer($row);
    fakeGitHubChecks([], ['Security Audit' => 'success'], behindBy: 1);

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect($row->refresh()->waiting_on_default_branch_at)->toBeNull()
        ->and($row->default_branch_wait_checks)->toBeNull();
    expect(Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->all())->toBe([]);
})->with([
    'a new result' => fn (ThreadRepository $row) => app(RepositoryCiRetry::class)->handleResult($row, true, null, 'other-sha'),
    'a new push' => fn (ThreadRepository $row) => $row->recordPush($row->thread, 'other-sha'),
    'a failure of a newer commit, recorded by the task' => fn (ThreadRepository $row) => $row->recordChecks('failing', 'other-sha'),
]);

test('a branch Yak may not work on is left alone', function (array $thread) {
    Queue::fake();
    $row = waitingThreadBranch();
    $row->thread->update($thread);
    fakeGitHubChecks([], ['Security Audit' => 'success'], behindBy: 1);

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect(sentTo('update-branch'))->toBeFalse();
    Queue::assertNotPushed(RetryRepositoryCiJob::class);
})->with([
    'a closed thread' => [['status' => 'closed', 'closed_at' => '2026-12-20 10:00:00']],
    'a thread on a computer' => [['owner_side' => 'device']],
]);

test('a CI turn that changed nothing gives up on its own branch, not on one that waits for the default branch', function (bool $isWaiting) {
    Queue::fake();
    $row = waitingThreadBranch();
    if (! $isWaiting) {
        $row->update(['waiting_on_default_branch_at' => null, 'default_branch_wait_checks' => null]);
    }
    $task = YakTask::factory()->success()->create(['thread_id' => $row->thread_id, 'repo' => 'org/widgets']);
    $run = TaskRun::factory()->create(['thread_id' => $row->thread_id, 'yak_task_id' => $task->id, 'prompt' => RepositoryTurnPrompts::ciFailure($row, 'output')]);

    app(RepositoryCiRetry::class)->afterTurn($run);

    Queue::assertPushed(SendNotificationJob::class, $isWaiting ? 0 : 1);
})->with(['waiting' => true, 'not waiting' => false]);

test('yak:timeout-ci wakes a branch that no webhook woke', function (string $holder) {
    Queue::fake();
    $row = waitingHolder($holder);
    fakeGitHubChecks([], ['Security Audit' => 'success'], behindBy: 1);

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect(sentTo('pulls/7/update-branch'))->toBeTrue()
        ->and(($row ?? $this->task)->refresh()->waiting_on_default_branch_at)->toBeNull();
})->with(['thread', 'task']);

test('a thread branch stops waiting after the limit and says so', function () {
    Queue::fake();
    $row = waitingThreadBranch();
    YakTask::factory()->success()->create(['thread_id' => $row->thread_id, 'repo' => 'org/widgets']);
    fakeGitHubChecks([], ['Security Audit' => 'failure']);
    $this->travel(25)->hours();

    $this->artisan('yak:timeout-ci')->assertSuccessful();

    expect($row->refresh()->waiting_on_default_branch_at)->toBeNull();
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => str_contains($job->message, '24 hours of waiting for main'));
});

test('the checks of the default branch are read once for all waiting branches', function () {
    Queue::fake();
    waitingThreadBranch();
    waitingThreadBranch();
    fakeGitHubChecks([], ['Security Audit' => 'success'], behindBy: 1);

    app(DefaultBranchCi::class)->unparkReadyTasks($this->repository);

    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'commits/main/check-runs')))->toHaveCount(1)
        ->and(ThreadRepository::query()->where('ci_status', 'running')->count())->toBe(2);
});

/**
 * The branch's failed GitHub Actions jobs with their logs, next to the recorded and current failures of main.
 *
 * @param  array<string, string|null>  $logs  failed job => its log, null when GitHub does not return it
 * @param  array<string, list<string>|null>  $recorded  failing job on main => the tests recorded for it
 * @param  array<string, string>  $defaultChecks
 */
function fakeJobLogs(array $logs, array $recorded, array $defaultChecks, ?Closure $beforeLog = null): void
{
    foreach ($recorded as $job => $tests) {
        CiJobFailure::factory()->create(['repo' => 'org/widgets', 'branch' => 'main', 'job_name' => $job, 'test_names' => $tests]);
    }

    $runs = [];
    $fakes = [];

    foreach (array_keys($logs) as $index => $job) {
        $id = $index + 1;
        $runs[] = ['id' => $id, 'app' => ['slug' => 'github-actions'], 'name' => $job, 'conclusion' => 'failure'];
        $fakes["*actions/jobs/{$id}/logs"] = function () use ($logs, $job, $beforeLog) {
            $beforeLog?->__invoke();

            return $logs[$job] === null ? Http::response(['message' => 'Not Found'], 404) : Http::response($logs[$job]);
        };
    }

    Http::fake($fakes + [
        '*commits/yak/fix/check-runs*' => Http::response(['check_runs' => $runs]),
        '*commits/main/check-runs*' => Http::response(checkRuns($defaultChecks)),
    ]);
}

function failedTestLog(string ...$tests): string
{
    return implode('', array_map(fn (string $test): string => "  FAILED  {$test}\n", $tests)) . "  Tests:    1 failed\n";
}

test('a failure counts as shared only when the default branch explains every failed test of it', function (array $logs, array $recorded, array $defaultChecks, ?array $shared) {
    fakeJobLogs($logs, $recorded, $defaultChecks);

    expect(app(DefaultBranchCi::class)->failuresSharedWithDefaultBranch($this->repository, 'yak/fix'))->toBe($shared);
})->with([
    'the same test' => [['tests' => failedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests' => ['Tests\Feature\MoneyTest > it rounds']], ['tests' => 'failure'], ['tests']],
    'the same test in a job with another name there' => [['tests 2' => failedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests 5' => ['Tests\Feature\MoneyTest > it rounds']], ['tests 5' => 'failure'], ['tests 5']],
    'no test on either side' => [['tests' => "npm error\n"], ['tests' => null], ['tests' => 'failure'], ['tests']],
    'a test, where the default branch recorded none' => [['tests' => failedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests' => null], ['tests' => 'failure'], null],
    'a name cut down to its class' => [['tests' => failedTestLog("Tests\Feature\MoneyTest\u{2026}")], ['tests' => ['Tests\Feature\MoneyTest']], ['tests' => 'failure'], null],
    'a name cut in its description' => [['tests' => failedTestLog("Tests\Feature\MoneyTest > it ro\u{2026}")], ['tests' => ['Tests\Feature\MoneyTest > it ro']], ['tests' => 'failure'], null],
    'a test that moved from a shard passing there' => [['tests 2' => failedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests 5' => ['Tests\Feature\MoneyTest > it rounds']], ['tests 2' => 'success', 'tests 5' => 'failure'], ['tests 5']],
    'a job without test names that passes there' => [['tests' => "npm error\n"], ['lint' => null], ['tests' => 'success', 'lint' => 'failure'], null],
    'an outdated record of a job that passes there' => [['tests' => failedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests' => ['Tests\Feature\MoneyTest > it rounds']], ['tests' => 'success'], null],
    'an outdated record under another job name' => [['tests 2' => failedTestLog('Tests\Feature\MoneyTest > it rounds')], ['tests 5' => ['Tests\Feature\MoneyTest > it rounds']], ['tests 2' => 'failure', 'tests 5' => 'success'], null],
    'a log GitHub does not return' => [['tests' => null], ['tests' => ['Tests\Feature\MoneyTest > it rounds']], ['tests' => 'failure'], null],
    'one new failure beside a shared one' => [['tests' => failedTestLog('Tests\Feature\MoneyTest > it rounds'), 'lint' => "error\n"], ['tests' => ['Tests\Feature\MoneyTest > it rounds']], ['tests' => 'failure', 'lint' => 'success'], null],
]);

test('reading job logs stops when its time is up, and the failure then counts as new', function () {
    $test = 'Tests\Feature\MoneyTest > it rounds';
    $jobs = ['tests 1', 'tests 2', 'tests 3', 'tests 4'];
    fakeJobLogs(array_fill_keys($jobs, failedTestLog($test)), array_fill_keys($jobs, [$test]), array_fill_keys($jobs, 'failure'), fn () => $this->travel(4)->seconds());

    expect(app(DefaultBranchCi::class)->failuresSharedWithDefaultBranch($this->repository, 'yak/fix'))->toBeNull()
        ->and(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/logs')))->toHaveCount(2);
});
