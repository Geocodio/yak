<?php

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\NotificationType;
use App\Enums\StepHoldAnswer;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Models\ClaudeAccount;
use App\Models\GitHubInstallationToken;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\FollowUpTaskFactory;
use App\Services\Remote\RemoteRead;
use App\Services\Teleport\HeldEvents;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\QueuedMessages;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    freezeTestClock();
    Queue::fake();
});

it('keeps a pull request comment waiting in the queue while a step is held and starts it after the answer', function () {
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    $context = pendingRunYak(['source' => 'dashboard']);
    $thread = $context['thread'];
    $row = ThreadRepository::factory()->for($thread)->changes()->withPullRequest(12)->create(['repo' => 'acme-web', 'branch' => 'yak/x']);
    StepHold::factory()->create(['thread_id' => $thread->id]);

    $job = new StartRepositoryTurnJob($row->id, 'Repository: acme/web. Rename the field.', 5, 'outside-dev');
    $job->withFakeQueueInteractions();
    $job->handle(app(ThreadTurns::class), app(HeldEvents::class));

    $job->assertNotReleased();
    expect(TaskRun::query()->where('thread_id', $thread->id)->exists())->toBeFalse()
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->whereNotNull('held_job')->count())->toBe(1);

    app(QueuedMessageRunner::class)->startNext($thread->refresh());
    Queue::assertNothingPushed();

    app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, null, null, '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    app(QueuedMessageRunner::class)->startNext($thread->refresh());
    Queue::assertNothingPushed();

    // The answer reached Claude: the parked start goes on.
    StepHold::markSentBy('0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    app(QueuedMessageRunner::class)->startNext($thread->refresh());

    $pushed = null;
    Queue::assertPushed(StartRepositoryTurnJob::class, function (StartRepositoryTurnJob $again) use (&$pushed): bool {
        $pushed = $again;

        return true;
    });
    expect(PendingSteeringMessage::queuedRequestsFor($thread)->exists())->toBeFalse();

    $pushed->handle(app(ThreadTurns::class), app(HeldEvents::class));

    $turns = array_values(array_filter($context['sent'], fn (array $sent): bool => $sent['command'] === 'turn'));
    expect(end($turns)['text'])->toContain('Rename the field');
});

it('queues a follow-up job that a held step blocks instead of letting it run out of tries, and runs it after the answer', function () {
    useGitHubAppKey();
    config()->set('yak.channels.github.installation_id', 4242);
    GitHubInstallationToken::create(['installation_id' => 4242, 'token' => 'test-token', 'expires_at' => now()->addHour()]);
    $installation = installationFakes(['contents' => 'write', 'metadata' => 'read', 'issues' => 'write'], ['acme/widgets'], 4242, withTokens: true);
    Http::fake(function (Request $request) use ($installation) {
        foreach ($installation as $pattern => $respond) {
            if (Str::is("*{$pattern}", $request->url())) {
                return $respond instanceof Closure ? $respond($request) : $respond;
            }
        }

        return Http::response([]);
    });
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'path' => '/home/yak/repos/widgets', 'default_branch' => 'main']);
    $dana = User::factory()->create(['name' => 'Dana Scully']);
    $context = pendingRunYak(['repo' => 'acme/widgets', 'source' => 'dashboard', 'started_by_user_id' => $dana->id, 'branch_name' => 'yak/widgets-1', 'pr_url' => 'https://github.com/acme/widgets/pull/9', 'pr_number' => 9]);
    $run = app(ThreadTurns::class)->start($context['task'], 'Add the export', $dana, null);
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    Thread::query()->whereKey($context['thread']->id)->update(['lock_holder' => ThreadLockHolder::None->value, 'lock_turn_id' => null]);
    StepHold::factory()->create(['thread_id' => $context['thread']->id, 'task_run_id' => $run->id]);

    $child = app(FollowUpTaskFactory::class)->create($context['task'], 'Also drop the column', 'slack', authorName: 'Sam Example');
    // The tree still holds the work of the held request, so nothing may prepare it.
    $this->partialMock(ThreadSandbox::class)->shouldNotReceive('ensureAwake');
    $job = new RunFollowUpJob($child);
    $job->withFakeQueueInteractions();
    $job->handle();

    $job->assertNotReleased();
    expect(TaskRun::query()->where('yak_task_id', $child->id)->exists())->toBeFalse()
        ->and(PendingSteeringMessage::queuedRequestsFor($context['thread'])->whereNotNull('held_job')->count())->toBe(1);

    app(StepHolds::class)->closeAll($context['thread'], StepHoldAnswer::AllowOnce, null, null, '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    StepHold::markSentBy('0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01');
    app(QueuedMessageRunner::class)->startNext($context['thread']->refresh());

    Queue::assertPushed(RunFollowUpJob::class, fn (RunFollowUpJob $again): bool => $again->task->is($child));
});

/** A parked start whose job class no longer exists, as after a deploy that renamed it. */
function holdRewriteUnrestorableStart(Thread $thread): PendingSteeringMessage
{
    return PendingSteeringMessage::query()->forceCreate([
        'root_task_id' => $thread->headTask()->rootTask()->id, 'text' => 'Retry', 'source' => PendingSteeringMessage::HELD_START_SOURCE,
        'mode' => 'queue', 'uuid' => (string) Str::uuid(), 'held_job' => 'O:16:"App\\Jobs\\GoneJob":0:{}',
    ]);
}

it('drops a parked start that cannot be restored, runs the others and goes on with the queue', function () {
    Exceptions::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel')->byDefault();
    [$thread] = threadWithTask();
    $broken = holdRewriteUnrestorableStart($thread);
    $parked = app(ThreadTurns::class)->queueHeldStart($thread, new StartRepositoryTurnJob(1, 'Rename the field.'), 'Comment on acme/web#12');
    $request = app(ThreadTurns::class)->steer($thread, 'Rename the helper', User::factory()->create(), null, null, 'thread', null, true);

    $run = app(QueuedMessageRunner::class)->startNext($thread->refresh());

    Queue::assertPushed(StartRepositoryTurnJob::class, 1);
    Exceptions::assertReported(RuntimeException::class);
    expect(PendingSteeringMessage::query()->whereKey([$broken->id, $parked->id])->exists())->toBeFalse()
        ->and($run)->not->toBeNull()
        ->and(PendingSteeringMessage::query()->whereKey($request->id)->exists())->toBeFalse();
});

it('fails the waiting task of a parked start that cannot be restored, so a person can retry it', function (TaskStatus $status) {
    Exceptions::fake();
    [$thread, $task] = threadWithTask();
    DB::table('tasks')->where('id', $task->id)->update(['status' => $status->value]);
    app(ThreadTurns::class)->queueHeldStart($thread, new RunFollowUpJob($task), 'Follow up');
    PendingSteeringMessage::query()->whereNotNull('held_job')->get()->each(fn (PendingSteeringMessage $row) => $row->forceFill(['held_job' => str_replace('O:23:"App\\Jobs\\RunFollowUpJob"', 'O:16:"App\\Jobs\\GoneJob"', (string) $row->held_job)])->save());

    app(QueuedMessageRunner::class)->startNext($thread->refresh());

    expect(PendingSteeringMessage::query()->whereNotNull('held_job')->exists())->toBeFalse()
        ->and($task->refresh()->status)->toBe(TaskStatus::Failed);
    Queue::assertNotPushed(RunFollowUpJob::class);
})->with([TaskStatus::Pending, TaskStatus::Retrying]);

it('drops a parked start whose task is gone, and the queue goes on', function () {
    Exceptions::fake();
    [$thread] = threadWithTask();
    $gone = YakTask::factory()->create(['thread_id' => $thread->id]);
    app(ThreadTurns::class)->queueHeldStart($thread, new RunFollowUpJob($gone), 'Follow up');
    DB::table('tasks')->where('id', $gone->id)->delete();
    $parked = app(ThreadTurns::class)->queueHeldStart($thread, new StartRepositoryTurnJob(1, 'Rename the field.'), 'Comment on acme/web#12');

    app(QueuedMessageRunner::class)->startNext($thread->refresh());

    Queue::assertPushed(StartRepositoryTurnJob::class, 1);
    expect(PendingSteeringMessage::query()->whereNotNull('held_job')->exists())->toBeFalse();
});

it('runs a parked start again after a failed turn and leaves the other requests waiting', function () {
    [$thread, $task] = threadWithTask();
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Failed]);
    $run = TaskRun::query()->where('thread_id', $thread->id)->sole();
    app(ThreadTurns::class)->queueHeldStart($thread, new StartRepositoryTurnJob(1, 'Rename the field.'), 'Comment on acme/web#12');
    $request = app(ThreadTurns::class)->steer($thread, 'Rename the helper', User::factory()->create(), null, null, 'thread', null, true);

    app(QueuedMessageRunner::class)->afterTurn($run);

    Queue::assertPushed(StartRepositoryTurnJob::class, 1);
    expect(PendingSteeringMessage::query()->whereKey($request->id)->exists())->toBeTrue();
});

it('lists a parked start by its label, lets a person only remove it, and cancels its waiting task then', function () {
    [$thread] = threadWithTask();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Pending]);
    $viewer = User::factory()->create();
    $thread->forceFill(['owner_user_id' => $viewer->id])->save();
    $parked = app(ThreadTurns::class)->queueHeldStart($thread, new RunFollowUpJob($task), 'Follow Up');

    $row = collect(ThreadQueuedMessagesData::for($thread->refresh(), $viewer))->firstWhere('id', $parked->id);
    expect($row)->text->toBe('Follow Up')->canSwitch->toBeFalse()->canEditText->toBeFalse()->canRaise->toBeFalse()->canSteer->toBeFalse();

    app(QueuedMessages::class)->withdraw($thread->messagesRootTask(), $parked->id, $viewer);

    expect($task->refresh()->status)->toBe(TaskStatus::Cancelled);
});

it('restores a parked job only as a class that can be parked', function () {
    $task = YakTask::factory()->create();
    $parked = (new PendingSteeringMessage)->forceFill(['held_job' => serialize(new RunYakJob($task))]);
    $other = (new PendingSteeringMessage)->forceFill(['held_job' => serialize(new SendNotificationJob($task, NotificationType::Progress, 'x'))]);

    expect($parked->heldJob())->toBeInstanceOf(RunYakJob::class)
        ->and($parked->heldJob()->task->is($task))->toBeTrue()
        ->and($other->heldJob())->toBeNull();
});

it('keeps a parked start whose dispatch fails, for the next try', function () {
    Exceptions::fake();
    [$thread] = threadWithTask();
    $parked = app(ThreadTurns::class)->queueHeldStart($thread, new StartRepositoryTurnJob(1, 'Rename the field.'), 'Comment on acme/web#12');
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('Redis is down'));

    app(QueuedMessageRunner::class)->startNext($thread->refresh());

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Redis is down');
    expect(PendingSteeringMessage::query()->whereKey($parked->id)->exists())->toBeTrue();
});

it('claims the task again when a parked start runs', function () {
    [$thread] = threadWithTask();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Pending]);
    $job = new RunYakJob($task);
    expect($job->claimTask())->toBeTrue();
    $task->update(['status' => TaskStatus::Pending]);

    $restored = app(ThreadTurns::class)->queueHeldStart($thread, $job, 'Work')->refresh()->heldJob();

    expect($restored->claimTask())->toBeTrue()
        ->and($task->refresh()->status)->toBe(TaskStatus::Running);
});

/** A thread with a writer, a task that takes follow-ups and a completed turn. */
function holdRewriteQueueWorld(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel');
    $fakes['resolver']->shouldReceive('forNewThread')->andReturn(new ResolvedAccount(ClaudeAccount::factory()->create(), 'sonnet'));
    [$thread, $task] = threadWithTask();
    DB::table('tasks')->where('id', $task->id)->update(['mode' => TaskMode::Research->value, 'status' => TaskStatus::Success->value]);
    $repository = Repository::factory()->create(['slug' => $thread->repo]);
    $dana = User::factory()->create(['github_id' => 801]);
    $thread->forceFill(['owner_user_id' => $dana->id])->save();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $dana), 'write');

    return [$thread, $task, $dana];
}

it('starts no channel /clear or follow-up task from the queue while a step is held', function (string $text, ?string $startsAs) {
    [$thread, $task] = holdRewriteQueueWorld();
    $row = PendingSteeringMessage::queueFor($task, $text, 'slack', authorName: 'Sam Example');
    $row->forceFill(['starts_as' => $startsAs])->save();
    StepHold::factory()->create(['thread_id' => $thread->id]);

    expect(app(QueuedMessageRunner::class)->startNext($thread->refresh()))->toBeNull()
        ->and($row->fresh())->not->toBeNull()
        ->and(YakTask::query()->count())->toBe(1)
        ->and(Thread::query()->where('continued_from_thread_id', $thread->id)->exists())->toBeFalse();
})->with([
    'a /clear' => ['/clear', null],
    'a reply that becomes a follow-up task' => ['Please rename it', PendingSteeringMessage::STARTS_AS_FOLLOW_UP_TASK],
]);

it('still starts a queued hold answer and a queued taken-back allowance while the gate is closed', function (bool $isAnswer) {
    [$thread, , $dana] = holdRewriteQueueWorld();
    StepHold::factory()->create(['thread_id' => $thread->id]);
    $uuid = (string) Str::uuid();
    $isAnswer && app(StepHolds::class)->closeAll($thread, StepHoldAnswer::AllowOnce, $dana, null, $uuid);
    app(ThreadTurns::class)->steer($thread, 'Go on', $dana, null, source: 'thread', isQueueOnly: true, intent: $isAnswer ? 'held_step' : 'allowed_list', uuid: $isAnswer ? $uuid : null);

    expect(app(QueuedMessageRunner::class)->startNext($thread->refresh())?->prompt)->toContain('Go on');
})->with(['the answer' => true, 'the taken-back allowance' => false]);
