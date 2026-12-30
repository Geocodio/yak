<?php

use App\Enums\RunnerState;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TurnMessageKind;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RenderVideoJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\ActionRun;
use App\Models\GitHubInstallationToken;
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
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->actingAs(User::factory()->create());
});

/** Posts Retry and runs the job it queued, as the queue worker would. */
function tasksG6Retry(YakTask $task): void
{
    test()->post(route('threads.retry', $task->thread))->assertRedirect();
    runPushedJobs(RunThreadTaskActionJob::class);
}

/** A failed fix task on a thread where Claude has already run once. */
function tasksG6TaskThatRan(array $taskAttributes = [], array $threadAttributes = [], bool $ran = true): array
{
    $thread = Thread::factory()->create($threadAttributes);
    $task = YakTask::factory()->create(['status' => TaskStatus::Failed, 'mode' => TaskMode::Fix, 'thread_id' => $thread->id, ...$taskAttributes]);

    if ($ran) {
        TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    }

    return [$thread, $task];
}

it('starts a failed task again from scratch and clears what the failed run left', function () {
    $task = YakTask::factory()->create([
        'status' => TaskStatus::Failed,
        'mode' => TaskMode::Fix,
        'branch_name' => 'yak/SLACK-2',
        'attempts' => 2,
        'error_log' => 'boom',
        'pr_body_update' => 'stale description',
        'review_replies' => ['abc' => 'stale reply'],
        'dispatched_at' => now()->subDays(3),
        'queue_job_uuid' => 'stale-uuid',
    ]);
    $request = PendingSteeringMessage::queueFor($task, 'Update the other title too', 'slack', authorName: 'Sam Example');
    $description = $task->description;

    $this->post(route('threads.retry', $task->thread))->assertRedirect(TaskPageUrl::forOrLog($task));
    runPushedJobs(RunThreadTaskActionJob::class);

    Queue::assertPushed(RunYakJob::class, 1);
    Queue::assertNotPushed(RetryYakJob::class);
    expect($task->fresh())
        ->status->toBe(TaskStatus::Pending)
        ->error_log->toBeNull()
        ->pr_body_update->toBeNull()
        ->review_replies->toBeNull()
        ->attempts_at_manual_retry->toBe(2)
        ->description->toBe($description)
        ->original_description_length->toBeNull()
        ->and($task->fresh()->dispatched_at->timestamp)->toBe(now()->timestamp)
        ->and(PendingSteeringMessage::query()->whereKey($request->id)->exists())->toBeTrue();

    tasksG6Retry($task->fresh());

    Queue::assertPushed(RunYakJob::class, 1);
});

it('folds Yak own notes into the description and keeps where the original one ends', function () {
    $task = YakTask::factory()->create(['source' => 'sentry', 'status' => TaskStatus::Failed, 'description' => 'Boom']);
    PendingSteeringMessage::queueFor($task, 'CI failed on an earlier push', 'ci');

    tasksG6Retry($task);

    expect($task->fresh()->description)->toBe("Boom\n\nReplies added in the thread since this request:\n\n- CI failed on an earlier push")
        ->and(PendingSteeringMessage::count())->toBe(0);

    YakTask::query()->whereKey($task->id)->update(['status' => TaskStatus::Failed]);
    PendingSteeringMessage::create(['root_task_id' => $task->id, 'text' => 'Also the footer', 'source' => 'system']);
    tasksG6Retry($task->fresh());

    expect($task->fresh()->original_description_length)->toBe(4)
        ->and($task->fresh()->description)->toContain('- CI failed on an earlier push')->toContain('- Also the footer')
        ->and(preg_match('/^\[Yak:/m', $task->fresh()->description))->toBe(0);
});

it('keeps the reply that restarted a task in the conversation under its author', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'is_active' => true]);
    [, $task] = tasksG6TaskThatRan(['repo' => $repository->slug, 'pr_url' => null]);

    app(StoppedTaskReplies::class)->handle($task, 'Try again', 'dashboard', 'Ada Lovelace');

    expect(ThreadTurnMessage::query()->sole())
        ->text->toBe('Try again')
        ->kind->toBe(TurnMessageKind::Steer)
        ->author_name->toBe('Ada Lovelace');
});

it('continues a task that failed CI on its existing branch', function () {
    [$thread, $task] = tasksG6TaskThatRan([
        'branch_name' => 'yak/SLACK-1',
        'attempts' => 2,
        'result_summary' => 'Bumped laravel/framework',
        'error_log' => '## Test (Browser) failed',
    ]);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE]);

    tasksG6Retry($task);

    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(RetryYakJob::class, fn (RetryYakJob $job) => $job->task->is($task) && $job->failureOutput === '## Test (Browser) failed');
    expect($task->fresh())
        ->status->toBe(TaskStatus::Retrying)
        ->attempts->toBe(3)
        ->attempts_at_manual_retry->toBe(2)
        ->branch_name->toBe('yak/SLACK-1')
        ->result_summary->toBe('Bumped laravel/framework')
        ->error_log->toBeNull()
        ->and($task->fresh()->hasCiRetryLeft())->toBeTrue()
        ->and($thread->fresh()->fresh_session_pending)->toBeFalse();
});

it('asks GitHub whether the branch is there when CI never reported', function (int $status, string $job) {
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'org/pushed', 'github_full_name' => 'org/pushed']);
    Http::fake(['api.github.com/repos/org/pushed/branches/*' => Http::response($status === 200 ? ['commit' => ['sha' => 'abc123']] : [], $status)]);
    [, $task] = tasksG6TaskThatRan(['repo' => 'org/pushed', 'branch_name' => 'yak/pushed', 'pr_url' => null]);

    tasksG6Retry($task);

    Queue::assertPushed($job, 1);
})->with([
    'the branch is there' => [200, RetryYakJob::class],
    'no such branch' => [404, RunYakJob::class],
]);

it('starts a new Claude session on a thread that ran, and ends a live runner without stopping the sandbox', function () {
    [$thread, $task] = tasksG6TaskThatRan(threadAttributes: ['runner_state' => RunnerState::Idle]);
    $this->mock(ThreadCommands::class)->shouldReceive('kill')->once();
    $sandbox = $this->spy(ThreadSandbox::class);

    tasksG6Retry($task);

    $sandbox->shouldNotHaveReceived('stop');
    expect($thread->fresh()->fresh_session_pending)->toBeTrue();
});

it('leaves the thread alone when it never ran or the task is not a fix', function (TaskMode $mode, bool $ran) {
    [$thread, $task] = tasksG6TaskThatRan(['mode' => $mode], ran: $ran);

    tasksG6Retry($task);

    expect($thread->fresh()->fresh_session_pending)->toBeFalse()
        ->and($task->fresh()->status)->toBe(TaskStatus::Pending);
})->with([
    'never ran' => [TaskMode::Fix, false],
    'setup' => [TaskMode::Setup, true],
    'research' => [TaskMode::Research, true],
    'review' => [TaskMode::Review, true],
]);

it('queues the research job for a research task', function () {
    $task = YakTask::factory()->create(['status' => TaskStatus::Failed, 'mode' => TaskMode::Research]);

    tasksG6Retry($task);

    Queue::assertPushed(ResearchYakJob::class, 1);
    Queue::assertNotPushed(RunYakJob::class);
});

it('frees the server place of a retried review or setup while it waits', function (TaskMode $mode) {
    $task = YakTask::factory()->failed()->create(['mode' => $mode, 'sandbox_host' => 'local']);

    app(TaskActions::class)->retry($task);

    expect($task->fresh())->status->toBe(TaskStatus::Pending)->sandbox_host->toBeNull();
})->with([TaskMode::Review, TaskMode::Setup]);

it('does not retry a task that is running', function () {
    $task = YakTask::factory()->create(['status' => TaskStatus::Running]);

    tasksG6Retry($task);

    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertNotPushed(RetryYakJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::Running);
});

it('ends the run as failed and keeps the stop when the queue refuses the job', function () {
    $task = YakTask::factory()->failed()->create([
        'mode' => TaskMode::Fix,
        'branch_name' => 'yak/FIX-QUEUE',
        'attempts' => 1,
        'error_log' => 'CI failed',
        'stop_kind' => 'yak_stopped',
        'stop_summary' => 'The automated CI failed.',
    ]);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE]);
    $this->post(route('threads.retry', $task->thread));
    $job = Queue::pushed(RunThreadTaskActionJob::class)->sole();
    Queue::shouldReceive('push')->andThrow(new RuntimeException('redis down'));
    Queue::shouldReceive('connection')->andReturnSelf();

    $job->handle();

    expect(ActionRun::query()->where('kind', 'task.retry')->sole())->status->toBe('failed')->message->not->toContain('redis')
        ->and($task->fresh())
        ->status->toBe(TaskStatus::Failed)
        ->attempts->toBe(1)
        ->error_log->toBe('CI failed')
        ->stop_summary->toBe('The automated CI failed.');
});

it('renders the walkthrough again once, and only when there is raw footage', function () {
    $task = YakTask::factory()->create();
    $this->post(route('threads.retry-render', $task->thread));
    Queue::assertNothingPushed();

    $raw = $task->artifacts()->create(['type' => 'video', 'role' => 'raw', 'filename' => 'raw.webm', 'disk_path' => 'raw.webm']);
    $this->post(route('threads.retry-render', $task->thread))->assertRedirect(TaskPageUrl::forOrLog($task));
    $this->post(route('threads.retry-render', $task->thread));

    Queue::assertPushed(RenderVideoJob::class, 1);
    Queue::assertPushed(RenderVideoJob::class, fn (RenderVideoJob $job) => $job->rawVideoArtifactId === $raw->id);
});
