<?php

use App\Enums\RepositoryPermission;
use App\Enums\StopKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunYakJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\TaskLog;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Tasks\TaskActions;
use App\Services\Threads\ThreadFactory;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(fn () => Queue::fake());

function tasksG6ReplyTask(array $attributes = []): YakTask
{
    $repository = Repository::factory()->create(['slug' => 'Acme/acme', 'is_active' => true]);

    return YakTask::factory()->create(['repo' => $repository->slug, 'status' => TaskStatus::Failed, 'pr_url' => null, ...$attributes]);
}

function tasksG6Reply(YakTask $task, string $text, string $source = 'linear'): string
{
    return app(StoppedTaskReplies::class)->handle($task, $text, $source);
}

it('retries a failed or expired task with the reply as a note, and only once', function (TaskStatus $status) {
    $task = tasksG6ReplyTask(['status' => $status]);

    expect(tasksG6Reply($task, 'use the helper'))->toBe('Trying again with your note.')
        ->and($task->fresh()->description)->toContain('use the helper')
        ->and(tasksG6Reply($task->fresh(), 'second'))->toBe('Yak is already on it. Your note is included.')
        ->and(PendingSteeringMessage::where('text', 'second')->exists())->toBeTrue();
    Queue::assertPushed(RunYakJob::class, 1);
})->with([TaskStatus::Failed, TaskStatus::Expired]);

it('retries on the existing branch and keeps exactly one queued note', function () {
    $task = tasksG6ReplyTask(['mode' => TaskMode::Fix, 'branch_name' => 'yak/SLACK-1', 'attempts' => 2, 'error_log' => 'CI failed']);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE]);

    expect(tasksG6Reply($task, 'mind the cache'))->toBe('Trying again with your note.')
        ->and(PendingSteeringMessage::count())->toBe(1);
    Queue::assertPushed(RetryYakJob::class, 1);
});

it('stores the replying person on the note and leaves the requester alone', function () {
    [$requester, $replier] = User::factory()->count(2)->create();
    $task = tasksG6ReplyTask(['started_by_user_id' => $requester->id]);
    $noteAuthorId = null;

    app(StoppedTaskReplies::class)->handle($task, 'use the helper', 'slack', 'Sam', afterNoteQueued: function (PendingSteeringMessage $note) use (&$noteAuthorId): void {
        $noteAuthorId = $note->author_user_id;
    }, authorUserId: $replier->id);

    expect($noteAuthorId)->toBe($replier->id)
        ->and($task->fresh()->started_by_user_id)->toBe($requester->id);
});

it('says how to start over on a cancelled task', function () {
    $task = tasksG6ReplyTask(['status' => TaskStatus::Cancelled]);

    expect(tasksG6Reply($task, 'again'))->toBe('This was stopped. Delegate it to Yak again to start over.')
        ->and(tasksG6Reply($task, 'again', 'slack'))->toBe('This was stopped. Start a new request to try again.');
    Queue::assertNothingPushed();
});

it('leaves neither note nor files behind when the retry is refused', function () {
    $task = tasksG6ReplyTask(['status' => TaskStatus::Success]);

    $reply = app(StoppedTaskReplies::class)->handle(
        $task,
        'again',
        'dashboard',
        afterNoteQueued: fn (PendingSteeringMessage $note) => TaskAttachment::factory()->for($task, 'task')->create(['pending_steering_message_id' => $note->id]),
    );

    expect($reply)->toBe("Yak can't retry this one. Start a new request and it'll pick it up.")
        ->and(PendingSteeringMessage::count())->toBe(0)
        ->and(TaskAttachment::count())->toBe(0);
});

it('answers, reports the fault and leaves no note when the retry breaks', function (Throwable $fault) {
    Exceptions::fake();
    $task = tasksG6ReplyTask();
    $this->mock(TaskActions::class)->shouldReceive('retry')->andThrow($fault);

    expect(tasksG6Reply($task, 'again'))->toBe("Yak couldn't restart this right now. Reply again in a moment.")
        ->and(PendingSteeringMessage::count())->toBe(0);
    if (! $fault instanceof HttpException) {
        Exceptions::assertReported(RuntimeException::class);
    }
})->with([
    'busy' => [fn () => new HttpException(503)],
    'crash' => [fn () => new RuntimeException('boom')],
]);

it('moves a task of an unknown repository, and its thread, to the one the reply names', function () {
    Repository::factory()->create(['slug' => 'Acme/widgets', 'is_active' => true]);
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::Failed, 'pr_url' => null, 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'It stopped.']);
    $thread = Thread::factory()->create(['repo' => Thread::UNKNOWN_REPOSITORY]);
    YakTask::query()->whereKey($task->id)->update(['thread_id' => $thread->id]);

    expect(tasksG6Reply($task->fresh(), 'hmm'))->toBe('Which repository? One of: Acme/widgets.');
    Queue::assertNothingPushed();
    expect($task->fresh()->repo)->toBe('unknown')
        ->and(tasksG6Reply($task->fresh(), 'widgets', 'slack'))->toBe('Working in Acme/widgets now.')
        ->and($task->fresh())->repo->toBe('Acme/widgets')->stop_kind->toBeNull()->stop_summary->toBeNull()
        ->and($thread->fresh())->repo->toBe('Acme/widgets')
        ->and($thread->fresh()->hasRepository())->toBeTrue();
    Queue::assertPushed(RunYakJob::class, 1);
});

it('clears the stop when a task moves from one repository to another', function () {
    Repository::factory()->create(['slug' => 'Acme/widgets', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'Acme/old', 'is_active' => true]);
    $task = YakTask::factory()->create(['repo' => 'Acme/old', 'status' => TaskStatus::Failed, 'pr_url' => null, 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'It stopped.']);

    app(TaskActions::class)->reroute($task, 'Acme/widgets');

    expect($task->fresh())->stop_kind->toBeNull()->stop_summary->toBeNull();
});

it('moves a stopped task only into a repository that the person can open', function () {
    askGitHubWhoOpensRepositories();
    $jane = User::factory()->withGitHub(101, 'jane')->create();
    letOpen(Repository::factory()->create(['slug' => 'acme/api']), RepositoryPermission::Write, $jane);
    Repository::factory()->create(['slug' => 'acme/payroll', 'people_read_at' => now()]);
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::Failed, 'pr_url' => null]);
    $reply = fn (string $text): string => app(StoppedTaskReplies::class)->handle($task->fresh(), $text, 'slack', 'Jane', authorUserId: $jane->id);

    expect($reply('acme/payroll'))->toBe('Which repository? One of: acme/api.')
        ->and($task->fresh()->repo)->toBe('unknown')
        ->and(fn () => app(TaskActions::class)->reroute($task->fresh(), 'acme/payroll', $jane))->toThrow('Repository not found or inactive.')
        ->and($reply('acme/api'))->toBe('Working in acme/api now.')
        ->and($task->fresh()->repo)->toBe('acme/api');
});

it('continues a stopped task of a closed thread in a new thread', function () {
    $task = tasksG6ReplyTask();
    $closed = Thread::factory()->closed()->create(['repo' => $task->repo]);
    YakTask::query()->whereKey($task->id)->update(['thread_id' => $closed->id]);

    expect(tasksG6Reply($task->fresh(), 'try again', 'slack'))->toBe('Trying again with your note.');
    Queue::assertPushed(RunYakJob::class, 1);

    $openThread = app(ThreadFactory::class)->forTask($task->fresh());

    expect($openThread->id)->not->toBe($closed->id)
        ->and($openThread->isOpen())->toBeTrue();
});
