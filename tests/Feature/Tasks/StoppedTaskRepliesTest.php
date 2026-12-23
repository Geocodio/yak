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

function stoppedTask(array $attributes = []): YakTask
{
    $repository = Repository::factory()->create(['slug' => 'Acme/acme', 'is_active' => true]);

    return YakTask::factory()->create(['repo' => $repository->slug, 'status' => TaskStatus::Failed, 'pr_url' => null, ...$attributes]);
}

it('retries a failed task with the reply as a note', function (): void {
    Queue::fake();
    $task = stoppedTask();

    $reply = app(StoppedTaskReplies::class)->handle($task, 'use the helper', 'linear', 'Sam');

    expect($reply)->toBe('Trying again with your note.')
        ->and($task->fresh()->description)->toContain('use the helper');
    Queue::assertPushed(RunYakJob::class, 1);
});

it('retries an expired clarification task', function (): void {
    Queue::fake();
    $task = stoppedTask(['status' => TaskStatus::Expired]);

    expect(app(StoppedTaskReplies::class)->handle($task, 'go on', 'linear'))->toBe('Trying again with your note.');
    Queue::assertPushed(RunYakJob::class, 1);
});

it('does not dispatch a second time when a reply arrives while retrying', function (): void {
    Queue::fake();
    $task = stoppedTask();

    app(StoppedTaskReplies::class)->handle($task, 'first', 'linear');
    $reply = app(StoppedTaskReplies::class)->handle($task->fresh(), 'second', 'linear');

    expect($reply)->toBe('Yak is already on it. Your note is included.');
    Queue::assertPushed(RunYakJob::class, 1);
    expect(PendingSteeringMessage::where('text', 'second')->exists())->toBeTrue();
});

it('does not retry a cancelled task', function (): void {
    Queue::fake();
    $task = stoppedTask(['status' => TaskStatus::Cancelled]);

    expect(app(StoppedTaskReplies::class)->handle($task, 'again', 'linear'))->toBe('This was stopped. Delegate it to Yak again to start over.')
        ->and(app(StoppedTaskReplies::class)->handle($task, 'again', 'slack'))->toBe('This was stopped. Start a new request to try again.');
    Queue::assertNothingPushed();
});

it('reroutes an unknown-repository task when the reply names an active repository', function (): void {
    Queue::fake();
    Repository::factory()->create(['slug' => 'Acme/widgets', 'is_active' => true]);
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::Failed, 'pr_url' => null]);

    expect(app(StoppedTaskReplies::class)->handle($task, 'widgets', 'linear'))->toBe('Working in Acme/widgets now.');
    expect($task->fresh()->repo)->toBe('Acme/widgets');
});

it('asks which repository when the reply matches none', function (): void {
    Queue::fake();
    Repository::factory()->create(['slug' => 'Acme/widgets', 'is_active' => true]);
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::Failed, 'pr_url' => null]);

    expect(app(StoppedTaskReplies::class)->handle($task, 'hmm', 'linear'))->toBe('Which repository? One of: Acme/widgets.');
    Queue::assertNothingPushed();
    expect($task->fresh()->repo)->toBe('unknown');
});

it('says it cannot retry when the task is not retryable', function (): void {
    Queue::fake();
    $task = stoppedTask(['status' => TaskStatus::Success]);

    expect(app(StoppedTaskReplies::class)->handle($task, 'again', 'linear'))->toBe("Yak can't retry this one. Start a new request and it'll pick it up.");
});

it('answers and leaves no note behind when the retry throws unexpectedly', function (): void {
    Queue::fake();
    Exceptions::fake();
    $task = stoppedTask();
    $this->mock(TaskActions::class)->shouldReceive('retry')->andThrow(new HttpException(503));

    expect(app(StoppedTaskReplies::class)->handle($task, 'again', 'linear'))->toBe("Yak couldn't restart this right now. Reply again in a moment.");

    expect(PendingSteeringMessage::count())->toBe(0);
});

it('reports an unexpected retry failure', function (): void {
    Queue::fake();
    Exceptions::fake();
    $task = stoppedTask();
    $this->mock(TaskActions::class)->shouldReceive('retry')->andThrow(new RuntimeException('boom'));

    app(StoppedTaskReplies::class)->handle($task, 'again', 'linear');

    Exceptions::assertReported(RuntimeException::class);
    expect(PendingSteeringMessage::count())->toBe(0);
});

it('leaves no note behind when the retry is refused', function (): void {
    Queue::fake();
    $task = stoppedTask(['status' => TaskStatus::Success]);

    app(StoppedTaskReplies::class)->handle($task, 'again', 'linear');

    expect(PendingSteeringMessage::count())->toBe(0);
});

it('retries on the existing branch and keeps exactly one queued note', function (): void {
    Queue::fake();
    $task = stoppedTask(['mode' => TaskMode::Fix, 'branch_name' => 'yak/SLACK-1', 'attempts' => 2, 'error_log' => 'CI failed']);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE]);

    expect(app(StoppedTaskReplies::class)->handle($task, 'mind the cache', 'linear'))->toBe('Trying again with your note.');

    Queue::assertPushed(RetryYakJob::class);
    expect(PendingSteeringMessage::count())->toBe(1);
});

it('stores the replying user on the note and leaves the requester alone', function (): void {
    Queue::fake();
    $requester = User::factory()->create();
    $replier = User::factory()->create();
    $task = stoppedTask(['started_by_user_id' => $requester->id]);

    $noteAuthorId = null;

    app(StoppedTaskReplies::class)->handle($task, 'use the helper', 'slack', 'Sam', afterNoteQueued: function (PendingSteeringMessage $note) use (&$noteAuthorId): void {
        $noteAuthorId = $note->author_user_id;
    }, authorUserId: $replier->id);

    expect($noteAuthorId)->toBe($replier->id)
        ->and($task->fresh()->started_by_user_id)->toBe($requester->id);
});

it('gives the thread of an unknown-repository task its repository when the reply names one', function (): void {
    Queue::fake();
    Repository::factory()->create(['slug' => 'Acme/widgets', 'is_active' => true]);
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::Failed, 'pr_url' => null]);
    $thread = Thread::factory()->create(['repo' => Thread::UNKNOWN_REPOSITORY]);
    YakTask::query()->whereKey($task->id)->update(['thread_id' => $thread->id]);

    expect(app(StoppedTaskReplies::class)->handle($task->fresh(), 'widgets', 'slack'))->toBe('Working in Acme/widgets now.')
        ->and($thread->fresh()->hasRepository())->toBeTrue()
        ->and($thread->fresh()->repo)->toBe('Acme/widgets');
});

it('continues a stopped task of a closed thread in a new thread', function (): void {
    Queue::fake();
    $task = stoppedTask();
    $closed = Thread::factory()->closed()->create(['repo' => $task->repo]);
    YakTask::query()->whereKey($task->id)->update(['thread_id' => $closed->id]);

    expect(app(StoppedTaskReplies::class)->handle($task->fresh(), 'try again', 'slack'))->toBe('Trying again with your note.');
    Queue::assertPushed(RunYakJob::class, 1);

    $openThread = app(ThreadFactory::class)->forTask($task->fresh());

    expect($openThread->id)->not->toBe($closed->id)
        ->and($openThread->isOpen())->toBeTrue();
});

it('clears the stop when a task is rerouted, with or without a thread repository to attach', function (bool $hasNoRepository): void {
    Queue::fake();
    Repository::factory()->create(['slug' => 'Acme/widgets', 'is_active' => true]);
    $task = YakTask::factory()->create(['repo' => $hasNoRepository ? 'unknown' : 'Acme/old', 'status' => TaskStatus::Failed, 'pr_url' => null, 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'It stopped.']);

    if ($hasNoRepository) {
        $thread = Thread::factory()->create(['repo' => Thread::UNKNOWN_REPOSITORY]);
        YakTask::query()->whereKey($task->id)->update(['thread_id' => $thread->id]);
    } else {
        Repository::factory()->create(['slug' => 'Acme/old', 'is_active' => true]);
    }

    app(TaskActions::class)->reroute($task->fresh(), 'Acme/widgets');

    expect($task->fresh()->stop_kind)->toBeNull()->and($task->fresh()->stop_summary)->toBeNull();
})->with([true, false]);

it('removes the files of the note when the retry is refused', function (): void {
    Queue::fake();
    $task = stoppedTask(['status' => TaskStatus::Success]);

    app(StoppedTaskReplies::class)->handle(
        $task,
        'again',
        'dashboard',
        afterNoteQueued: fn (PendingSteeringMessage $note) => TaskAttachment::factory()->for($task, 'task')->create(['pending_steering_message_id' => $note->id]),
    );

    expect(PendingSteeringMessage::count())->toBe(0)->and(TaskAttachment::count())->toBe(0);
});

it('moves a stopped task only into a repository that the person can open', function (): void {
    Queue::fake();
    askGitHubWhoOpensRepositories();
    $jane = User::factory()->withGitHub(101, 'jane')->create();
    letOpen(Repository::factory()->create(['slug' => 'acme/api']), RepositoryPermission::Write, $jane);
    Repository::factory()->create(['slug' => 'acme/payroll', 'people_read_at' => now()]);
    $task = YakTask::factory()->create(['repo' => 'unknown', 'status' => TaskStatus::Failed, 'pr_url' => null]);
    $reply = fn (string $text): string => app(StoppedTaskReplies::class)->handle($task->fresh(), $text, 'slack', 'Jane', authorUserId: $jane->id);

    expect($reply('acme/payroll'))->toBe('Which repository? One of: acme/api.')
        ->and($task->fresh()->repo)->toBe('unknown')
        ->and($reply('acme/api'))->toBe('Working in acme/api now.')
        ->and($task->fresh()->repo)->toBe('acme/api');
});
