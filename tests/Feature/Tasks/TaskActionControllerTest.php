<?php

use App\Enums\NotificationType;
use App\Enums\RunnerState;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TurnMessageKind;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RenderVideoJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\SetupYakJob;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Jobs\Threads\SyncLinearIssuesJob;
use App\Models\ActionRun;
use App\Models\Artifact;
use App\Models\GitHubInstallationToken;
use App\Models\LinearOauthConnection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Tasks\TaskActions;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadSandbox;
use App\Support\TaskPageUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

/**
 * Posts Retry and runs the job it queued, as the queue worker would.
 */
function retryThread(YakTask $task): TestResponse
{
    $response = test()->post(route('threads.retry', $task->thread));
    runPushedJobs(RunThreadTaskActionJob::class);

    return $response;
}

/**
 * A retry that does nothing still queues its own action job; no job that runs the agent follows it.
 */
function assertNoAgentJobPushed(): void
{
    foreach ([RunYakJob::class, RetryYakJob::class, ResearchYakJob::class, SetupYakJob::class, RunYakReviewJob::class, ProcessCIResultJob::class] as $job) {
        Queue::assertNotPushed($job);
    }
}

test('retry re-queues a failed task and dispatches RunYakJob', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['status' => TaskStatus::Failed, 'error_log' => 'boom']);

    retryThread($task)
        ->assertRedirect(TaskPageUrl::forOrLog($task));

    Queue::assertPushed(RunYakJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    expect($task->fresh()->error_log)->toBeNull();
});

test('a retry leaves queued requests queued', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['status' => TaskStatus::Failed, 'description' => 'Update Jane\'s title']);
    $request = PendingSteeringMessage::queueFor($task, 'Update Cory\'s title too', 'slack', authorName: 'Sam Example');

    retryThread($task);

    expect($task->fresh()->description)->toBe('Update Jane\'s title')
        ->and($task->fresh()->original_description_length)->toBeNull()
        ->and(PendingSteeringMessage::query()->whereKey($request->id)->exists())->toBeTrue();
    Queue::assertPushed(RunYakJob::class);
});

test('a retry folds Yak\'s own notes into the fresh run', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['status' => TaskStatus::Failed, 'description' => 'Update Jane\'s title']);
    PendingSteeringMessage::queueFor($task, 'CI failed on an earlier push', 'ci');

    retryThread($task);

    expect($task->fresh()->description)->toBe("Update Jane's title\n\nReplies added in the thread since this request:\n\n- CI failed on an earlier push")
        ->and($task->fresh()->original_description_length)->toBe(mb_strlen("Update Jane's title"))
        ->and(PendingSteeringMessage::count())->toBe(0);
    Queue::assertPushed(RunYakJob::class);
});

test('a second retry keeps where the original description ends', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['source' => 'sentry', 'status' => TaskStatus::Failed, 'description' => 'Boom']);

    foreach (['First note', 'Second note'] as $note) {
        PendingSteeringMessage::queueFor($task, $note, 'ci');
        retryThread($task);
        YakTask::query()->whereKey($task->id)->update(['status' => TaskStatus::Failed]);
        $task->refresh();
    }

    expect($task->original_description_length)->toBe(4)
        ->and($task->description)->toContain('First note')->toContain('Second note');
});

test('retry keeps the reply that restarted it in the conversation under its author', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'is_active' => true]);
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'status' => TaskStatus::Failed, 'pr_url' => null, 'description' => 'Fix the watchdog']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $task->thread_id]);

    app(StoppedTaskReplies::class)->handle($task, 'Try again', 'dashboard', 'Ada Lovelace');

    $reply = ThreadTurnMessage::query()->where('task_run_id', $run->id)->sole();
    expect($reply->text)->toBe('Try again')
        ->and($reply->kind)->toBe(TurnMessageKind::Steer)
        ->and($reply->author_name)->toBe('Ada Lovelace');
});

test('retry continues a task that failed CI on its existing branch', function () {
    Queue::fake();
    $task = YakTask::factory()->create([
        'status' => TaskStatus::Failed,
        'mode' => TaskMode::Fix,
        'branch_name' => 'yak/SLACK-1',
        'attempts' => 2,
        'result_summary' => 'Bumped laravel/framework',
        'error_log' => '## Test (Browser) (https://github.com/org/repo/runs/1)',
    ]);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE]);

    retryThread($task)
        ->assertRedirect(TaskPageUrl::forOrLog($task));

    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(RetryYakJob::class, fn (RetryYakJob $job) => $job->task->is($task)
        && $job->failureOutput === '## Test (Browser) (https://github.com/org/repo/runs/1)');

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Retrying)
        ->and($task->attempts)->toBe(3)
        ->and($task->attempts_at_manual_retry)->toBe(2)
        ->and($task->hasCiRetryLeft())->toBeTrue()
        ->and($task->branch_name)->toBe('yak/SLACK-1')
        ->and($task->result_summary)->toBe('Bumped laravel/framework')
        ->and($task->error_log)->toBeNull();
});

test('retry starts over when CI never reported on the branch', function () {
    Queue::fake();
    $task = YakTask::factory()->create([
        'status' => TaskStatus::Failed,
        'mode' => TaskMode::Fix,
        'branch_name' => 'yak/SLACK-2',
        'attempts' => 2,
    ]);

    retryThread($task);

    Queue::assertPushed(RunYakJob::class);
    Queue::assertNotPushed(RetryYakJob::class);
    expect($task->fresh()->attempts_at_manual_retry)->toBe(2);
});

function failedTaskOnThread(array $threadAttributes = [], bool $ran = true, array $taskAttributes = []): array
{
    $thread = Thread::factory()->create($threadAttributes);
    $task = YakTask::factory()->create(['status' => TaskStatus::Failed, 'mode' => TaskMode::Fix, 'thread_id' => $thread->id, ...$taskAttributes]);

    if ($ran) {
        TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    }

    return [$thread, $task];
}

test('retry on a failed task whose thread already ran sets fresh_session_pending and dispatches the job', function () {
    Queue::fake();
    [$thread, $task] = failedTaskOnThread();

    retryThread($task);

    Queue::assertPushed(RunYakJob::class);
    expect($thread->fresh()->fresh_session_pending)->toBeTrue();
});

test('retry on a failed task with a live runner ends the runner without stopping the sandbox', function () {
    Queue::fake();
    [$thread, $task] = failedTaskOnThread(['runner_state' => RunnerState::Idle]);
    $commands = Mockery::mock(ThreadCommands::class);
    $commands->shouldReceive('kill')->once();
    app()->instance(ThreadCommands::class, $commands);
    $sandbox = $this->spy(ThreadSandbox::class);

    retryThread($task);

    $sandbox->shouldNotHaveReceived('stop');
    expect($thread->fresh()->fresh_session_pending)->toBeTrue();
});

test('retry on a failed task whose thread never ran leaves the thread untouched', function () {
    Queue::fake();
    [$thread, $task] = failedTaskOnThread(ran: false);

    retryThread($task);

    expect($thread->fresh()->fresh_session_pending)->toBeFalse();
});

test('retry with a pushed branch still resumes on the branch and does not set the flag', function () {
    Queue::fake();
    [$thread, $task] = failedTaskOnThread(taskAttributes: ['branch_name' => 'yak/x']);
    TaskLog::create(['yak_task_id' => $task->id, 'level' => 'info', 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE]);

    retryThread($task);

    Queue::assertPushed(RetryYakJob::class);
    expect($thread->fresh()->fresh_session_pending)->toBeFalse();
});

test('retry resumes on a branch GitHub has even when no CI result was ever logged', function () {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'org/pushed', 'github_full_name' => 'org/pushed']);
    Http::fake(['api.github.com/repos/org/pushed/branches/*' => Http::response(['commit' => ['sha' => 'abc123']])]);
    [$thread, $task] = failedTaskOnThread(taskAttributes: ['repo' => 'org/pushed', 'branch_name' => 'yak/pushed', 'pr_url' => null]);

    retryThread($task);

    Queue::assertPushed(RetryYakJob::class);
    Queue::assertNotPushed(RunYakJob::class);
});

test('retry starts over when GitHub does not have the branch', function () {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'org/unpushed', 'github_full_name' => 'org/unpushed']);
    Http::fake(['api.github.com/repos/org/unpushed/branches/*' => Http::response([], 404)]);
    [$thread, $task] = failedTaskOnThread(taskAttributes: ['repo' => 'org/unpushed', 'branch_name' => 'yak/unpushed']);

    retryThread($task);

    Queue::assertPushed(RunYakJob::class);
});

test('retry for Setup, Research and Review modes does not touch the thread', function (TaskMode $mode) {
    Queue::fake();
    [$thread, $task] = failedTaskOnThread(taskAttributes: ['mode' => $mode]);

    retryThread($task);

    expect($thread->fresh()->fresh_session_pending)->toBeFalse();
})->with([TaskMode::Setup, TaskMode::Research, TaskMode::Review]);

test('retry clears a stale pr body update and review replies', function () {
    Queue::fake();
    $task = YakTask::factory()->create([
        'status' => TaskStatus::Failed,
        'pr_body_update' => 'stale description',
        'review_replies' => ['abc' => 'stale reply'],
    ]);

    retryThread($task);

    expect($task->fresh()->pr_body_update)->toBeNull();
    expect($task->fresh()->review_replies)->toBeNull();
});

test('retry does nothing for a task that cannot be retried', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['status' => TaskStatus::Running]);

    retryThread($task)->assertRedirect(TaskPageUrl::forOrLog($task));

    assertNoAgentJobPushed();
    expect($task->fresh()->status)->toBe(TaskStatus::Running);
});

test('retry dispatches ResearchYakJob for research tasks', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['status' => TaskStatus::Failed, 'mode' => TaskMode::Research]);

    retryThread($task);

    Queue::assertPushed(ResearchYakJob::class);
});

test('retry restamps dispatched_at through AgentJobDispatcher', function () {
    Queue::fake();
    $task = YakTask::factory()->create([
        'status' => TaskStatus::Failed,
        'dispatched_at' => now()->subDays(3),
        'queue_job_uuid' => 'stale-uuid',
    ]);

    retryThread($task);

    $task->refresh();
    expect($task->dispatched_at)->not->toBeNull()
        ->and($task->dispatched_at->greaterThan(now()->subMinute()))->toBeTrue();
});

test('cancel destroys the sandbox and marks the task cancelled', function () {
    Queue::fake();
    Process::fake(['*' => Process::result(exitCode: 0)]);
    $task = YakTask::factory()->create(['status' => TaskStatus::Running]);

    $this->post(route('threads.cancel', $task->thread))->assertRedirect(TaskPageUrl::forOrLog($task));

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled);
    Process::assertRan(fn ($p) => str_contains($p->command, 'incus delete'));
});

test('cancel does nothing for a task that cannot be cancelled', function () {
    $task = YakTask::factory()->create(['status' => TaskStatus::Success]);

    $this->post(route('threads.cancel', $task->thread));

    expect($task->fresh()->status)->toBe(TaskStatus::Success);
});

test('rerun review dispatches RunYakReviewJob for a review task', function () {
    Queue::fake();

    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 12345);
    linkGitHubPerson();

    $task = YakTask::factory()->create([
        'mode' => TaskMode::Review,
        'status' => TaskStatus::Success,
        'repo' => 'acme/api',
        'context' => json_encode(['pr_number' => 7]),
        'pr_body_update' => 'stale description',
        'review_replies' => ['abc' => 'stale reply'],
        'sandbox_host' => 'local',
    ]);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response([
            'token' => 'tok', 'expires_at' => now()->addHour()->toIso8601String(),
        ]),
        '*' => Http::response([
            'number' => 7,
            'head' => ['sha' => 'abc123', 'ref' => 'feature/x', 'repo' => ['full_name' => 'acme/api']],
            'base' => ['sha' => 'def456', 'ref' => 'main'],
            'user' => ['login' => 'octocat', 'id' => TEST_GITHUB_PERSON_ID],
            'title' => 'A PR',
            'body' => 'Body',
        ]),
    ]);

    app(TaskActions::class)->rerunReview($task);

    Queue::assertPushed(RunYakReviewJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    expect($task->fresh()->sandbox_host)->toBeNull();
    expect($task->fresh()->pr_body_update)->toBeNull();
    expect($task->fresh()->review_replies)->toBeNull();
});

test('a retried review or setup holds no place on a server while it waits', function (TaskMode $mode) {
    Queue::fake();
    $task = YakTask::factory()->failed()->create(['mode' => $mode, 'sandbox_host' => 'local']);

    app(TaskActions::class)->retry($task);

    expect($task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($task->fresh()->sandbox_host)->toBeNull();
})->with([TaskMode::Review, TaskMode::Setup]);

test('rerun review does nothing for a non-review task', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['mode' => TaskMode::Fix]);

    expect(fn () => app(TaskActions::class)->rerunReview($task))->toThrow(ThreadActionRefused::class);

    Queue::assertNothingPushed();
});

test('retry render dispatches RenderVideoJob when raw footage exists', function () {
    Queue::fake();
    $task = YakTask::factory()->create();
    $raw = Artifact::factory()->for($task, 'task')->create(['role' => 'raw', 'type' => 'video']);

    $this->post(route('threads.retry-render', $task->thread))->assertRedirect(TaskPageUrl::forOrLog($task));

    Queue::assertPushed(RenderVideoJob::class, fn (RenderVideoJob $job) => true);
});

test('retry render does nothing without raw footage', function () {
    Queue::fake();
    $task = YakTask::factory()->create();

    $this->post(route('threads.retry-render', $task->thread));

    Queue::assertNothingPushed();
});

test('reroute moves the task to a new repo and restarts it', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'api', 'is_active' => true]);

    $task = YakTask::factory()->create([
        'mode' => TaskMode::Fix,
        'repo' => 'web',
        'pr_url' => null,
        'pr_body_update' => 'stale description',
        'review_replies' => ['abc' => 'stale reply'],
        'resume_after_setup_at' => now(),
    ]);

    $this->post(route('threads.move', $task->thread), ['repo' => 'api'])
        ->assertRedirect(TaskPageUrl::forOrLog($task->fresh()));

    Queue::assertPushed(RunYakJob::class);
    expect($task->fresh()->repo)->toBe('api');
    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    expect($task->fresh()->pr_body_update)->toBeNull();
    expect($task->fresh()->review_replies)->toBeNull();
    expect($task->fresh()->resume_after_setup_at)->toBeNull();
});

test('reroute restamps dispatched_at through AgentJobDispatcher', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'api', 'is_active' => true]);

    $task = YakTask::factory()->create([
        'mode' => TaskMode::Fix,
        'repo' => 'web',
        'pr_url' => null,
        'dispatched_at' => now()->subDays(3),
        'queue_job_uuid' => 'stale-uuid',
    ]);

    $this->post(route('threads.move', $task->thread), ['repo' => 'api'])
        ->assertRedirect(TaskPageUrl::forOrLog($task->fresh()));

    $task->refresh();
    expect($task->dispatched_at)->not->toBeNull()
        ->and($task->dispatched_at->greaterThan(now()->subMinute()))->toBeTrue();
});

test('reroute validates the target repo exists', function () {
    $task = YakTask::factory()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'pr_url' => null]);

    $this->post(route('threads.move', $task->thread), ['repo' => 'does-not-exist'])
        ->assertSessionHas('error', 'Repository not found or inactive.');
});

test('reroute to an inactive repository flashes the reason on the task page', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'old', 'is_active' => false]);
    $task = YakTask::factory()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'pr_url' => null]);

    $this->post(route('threads.move', $task->thread), ['repo' => 'old'])
        ->assertRedirect(TaskPageUrl::forOrLog($task))
        ->assertSessionHas('error', 'Repository not found or inactive.');

    Queue::assertNothingPushed();
    expect($task->fresh()->repo)->toBe('web');
});

function ciTimedOutTask(): YakTask
{
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create([
        'installation_id' => 99999,
        'token' => 'ghs_test_token',
        'expires_at' => now()->addHour(),
    ]);
    Repository::factory()->create(['slug' => 'org/slow', 'github_full_name' => 'org/slow', 'ci_system' => 'github_actions']);

    return YakTask::factory()->create([
        'status' => TaskStatus::Failed,
        'mode' => TaskMode::Fix,
        'repo' => 'org/slow',
        'branch_name' => 'yak/FIX-SLOW',
        'attempts' => 1,
        'error_log' => 'CI timed out after 30 minutes',
        'completed_at' => now(),
    ]);
}

/**
 * @param  list<array{id: int, head_sha: string, status: string, conclusion: ?string}>  $runs
 */
function fakeBranchRuns(array $runs): void
{
    Http::fake([
        'api.github.com/repos/org/slow/actions/runs/*/rerun-failed-jobs' => Http::response([], 201),
        'api.github.com/repos/org/slow/branches/*' => Http::response(['commit' => ['sha' => $runs[0]['head_sha'] ?? 'none']]),
        'api.github.com/repos/org/slow/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/org/slow/actions/runs*' => Http::response(['workflow_runs' => $runs]),
    ]);
}

test('retry after a CI timeout uses a green result without running the agent again', function () {
    Queue::fake();
    $task = ciTimedOutTask();
    fakeBranchRuns([
        ['id' => 2, 'head_sha' => 'new222', 'status' => 'completed', 'conclusion' => 'success'],
        ['id' => 1, 'head_sha' => 'old111', 'status' => 'completed', 'conclusion' => 'failure'],
    ]);

    retryThread($task)->assertRedirect(TaskPageUrl::forOrLog($task));

    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(RetryYakJob::class);
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => $job->passed && $job->commitSha === 'new222');
    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($task->fresh()->error_log)->toBeNull();
});

test('retry after a CI timeout keeps waiting while the run is still going', function () {
    Queue::fake();
    $task = ciTimedOutTask();
    fakeBranchRuns([['id' => 2, 'head_sha' => 'new222', 'status' => 'queued', 'conclusion' => null]]);

    retryThread($task);

    assertNoAgentJobPushed();
    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'rerun-failed-jobs'));
});

test('retry after a CI timeout re-runs the failed jobs of a red run', function () {
    Queue::fake();
    $task = ciTimedOutTask();
    fakeBranchRuns([['id' => 2, 'head_sha' => 'new222', 'status' => 'completed', 'conclusion' => 'failure']]);

    retryThread($task);

    assertNoAgentJobPushed();
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/actions/runs/2/rerun-failed-jobs'));
    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
});

test('retry after a CI timeout falls back to the agent when GitHub cannot say', function () {
    Queue::fake();
    $task = ciTimedOutTask();
    Http::fake(['api.github.com/*' => Http::response(['message' => 'boom'], 500)]);

    retryThread($task);

    Queue::assertPushed(RunYakJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
});

test('cancel sends a Cancelled notice naming who cancelled', function () {
    Queue::fake();
    Process::fake(['*' => Process::result(exitCode: 0)]);
    $canceller = User::factory()->create(['name' => 'Other Person']);
    $this->actingAs($canceller);
    $task = YakTask::factory()->create(['status' => TaskStatus::Running, 'source' => 'dashboard']);

    $this->post(route('threads.cancel', $task->thread));

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $notification): bool => $notification->type === NotificationType::Cancelled
        && $notification->actingUser?->is($canceller) === true
        && str_contains($notification->message, 'Other Person'));
});

test('cancel moves a Linear issue to the cancelled state once', function () {
    Process::fake(['*' => Process::result(exitCode: 0)]);
    Http::fake(['api.linear.app/*' => Http::response(['data' => ['success' => true]])]);
    LinearOauthConnection::factory()->create();
    config()->set('yak.channels.linear.webhook_secret', 'linear-secret');
    config()->set('yak.channels.linear.cancelled_state_id', 'cancelled-state');
    $task = YakTask::factory()->create([
        'status' => TaskStatus::Running,
        'source' => 'linear',
        'external_id' => 'LIN-9',
        'linear_agent_session_id' => 'session-cancel',
    ]);
    linkLinearIssue($task);

    $this->post(route('threads.cancel', $task->thread));

    $issueUpdates = Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]['query'] ?? '', 'issueUpdate'));
    expect($issueUpdates)->toHaveCount(1);
});

test('two retries push one job', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['status' => TaskStatus::Failed]);

    retryThread($task);
    retryThread($task);

    Queue::assertPushed(RunYakJob::class, 1);
});

test('two retry renders push one render', function () {
    Queue::fake();
    $task = YakTask::factory()->create();
    Artifact::factory()->for($task, 'task')->create(['role' => 'raw', 'type' => 'video']);

    $this->post(route('threads.retry-render', $task->thread));
    $this->post(route('threads.retry-render', $task->thread));

    Queue::assertPushed(RenderVideoJob::class, 1);
});

test('retry ends its run as failed instead of an error page when the queue refuses the job', function () {
    Queue::fake();
    $task = YakTask::factory()->create([
        'status' => TaskStatus::Failed,
        'mode' => TaskMode::Fix,
        'repo' => 'org/slow',
        'branch_name' => 'yak/FIX-QUEUE',
        'attempts' => 1,
        'error_log' => 'CI failed',
        'stop_kind' => StopKind::YakStopped,
        'stop_summary' => 'The automated checks failed.',
        'completed_at' => now(),
    ]);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE]);
    $this->post(route('threads.retry', $task->thread))->assertRedirect(TaskPageUrl::forOrLog($task));
    $job = Queue::pushed(RunThreadTaskActionJob::class)->sole();
    Queue::shouldReceive('push')->andThrow(new RuntimeException('redis down'));
    Queue::shouldReceive('connection')->andReturnSelf();

    $job->handle();

    expect(ActionRun::query()->where('kind', 'task.retry')->sole())->status->toBe('failed')->message->not->toContain('redis')
        ->and($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->fresh()->stop_kind)->toBe(StopKind::YakStopped)
        ->and($task->fresh()->stop_summary)->toBe('The automated checks failed.');
});

test('setup and continue starts setup and marks the task to continue after it', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['setup_status' => 'failed', 'sandbox_snapshot' => null]);
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'status' => TaskStatus::Failed, 'error_log' => 'not set up']);

    $this->post(route('threads.setup-and-continue', $task->thread))
        ->assertRedirect(TaskPageUrl::forOrLog($task))
        ->assertSessionHas('success');

    Queue::assertPushed(SetupYakJob::class, 1);
    expect($task->fresh()->resume_after_setup_at)->not->toBeNull()
        ->and($repository->fresh()->setup_status)->toBe('pending');
});

test('setup and continue joins a setup that is already running', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['setup_status' => 'running', 'sandbox_snapshot' => null]);
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'status' => TaskStatus::Failed]);

    $this->post(route('threads.setup-and-continue', $task->thread));

    Queue::assertNotPushed(SetupYakJob::class);
    expect($task->fresh()->resume_after_setup_at)->not->toBeNull();
});

test('setup and continue refuses a repository that is already set up', function () {
    Queue::fake();
    $repository = Repository::factory()->create();
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'status' => TaskStatus::Failed]);

    $this->post(route('threads.setup-and-continue', $task->thread))->assertSessionHas('error');

    Queue::assertNotPushed(SetupYakJob::class);
    expect($task->fresh()->resume_after_setup_at)->toBeNull();
});

test('a finished setup retries the tasks that waited on it', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['setup_status' => 'running', 'sandbox_snapshot' => null]);
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'status' => TaskStatus::Failed, 'resume_after_setup_at' => now()]);

    $repository->update(['setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl-x/ready']);

    Queue::assertPushed(RunYakJob::class);
    expect($task->fresh())
        ->status->toBe(TaskStatus::Pending)
        ->resume_after_setup_at->toBeNull();
});

test('a failed setup clears the wait without retrying', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['setup_status' => 'running', 'sandbox_snapshot' => null]);
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'status' => TaskStatus::Failed, 'resume_after_setup_at' => now()]);

    $repository->update(['setup_status' => 'failed']);

    Queue::assertNotPushed(RunYakJob::class);
    expect($task->fresh())
        ->status->toBe(TaskStatus::Failed)
        ->resume_after_setup_at->toBeNull();
});

test('tells each waiting starter once when setup fails', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['setup_status' => 'running', 'sandbox_snapshot' => null]);
    foreach (['slack', 'linear', 'system'] as $source) {
        YakTask::factory()->create(['repo' => $repository->slug, 'source' => $source, 'status' => TaskStatus::Failed, 'resume_after_setup_at' => now()]);
    }

    $repository->update(['setup_status' => 'failed']);

    Queue::assertPushed(SendNotificationJob::class, 2);
});

test('the setup failure message carries the setup error, or a plain fallback', function (?string $errorLog, string $expected) {
    Queue::fake();
    $setupTask = YakTask::factory()->create(['mode' => TaskMode::Setup, 'source' => 'system', 'error_log' => $errorLog]);
    $repository = Repository::factory()->create(['setup_status' => 'running', 'sandbox_snapshot' => null, 'setup_task_id' => $setupTask->id]);
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'source' => 'slack', 'status' => TaskStatus::Failed, 'resume_after_setup_at' => now()]);

    $repository->update(['setup_status' => 'failed']);

    expect($task->fresh()->error_log)->toBe($expected);
})->with([['composer install exited 1', 'composer install exited 1'], [null, 'Setup failed']]);

test('a waiting task that moved on gets no setup failure message', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['setup_status' => 'running', 'sandbox_snapshot' => null]);
    $task = YakTask::factory()->create(['repo' => $repository->slug, 'source' => 'slack', 'status' => TaskStatus::Cancelled, 'resume_after_setup_at' => now()]);

    $repository->update(['setup_status' => 'failed']);

    Queue::assertNotPushed(SendNotificationJob::class);
    expect($task->fresh()->resume_after_setup_at)->toBeNull();
});

test('a retry writes the folded notes into the description without wrapper lines', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['status' => TaskStatus::Failed, 'description' => 'Update the title']);
    PendingSteeringMessage::create(['root_task_id' => $task->id, 'text' => 'Also the footer', 'source' => 'system']);

    retryThread($task);

    expect(preg_match('/^\[Yak:/m', $task->fresh()->description))->toBe(0)
        ->and($task->fresh()->description)->toContain('- Also the footer');
});

test('cancel queues the Linear sync and makes no Linear call in the request', function () {
    Process::fake(['*' => Process::result(exitCode: 0)]);
    Queue::fake();
    Http::preventStrayRequests();
    LinearOauthConnection::factory()->create();
    $task = YakTask::factory()->create(['status' => TaskStatus::Running, 'source' => 'linear', 'external_id' => 'LIN-9', 'linear_agent_session_id' => 'session-cancel']);
    linkLinearIssue($task);

    $this->post(route('threads.cancel', $task->thread));

    Queue::assertPushed(SyncLinearIssuesJob::class, fn (SyncLinearIssuesJob $job): bool => $job->event === 'cancelled' && $job->subjectId === $task->id);
});
