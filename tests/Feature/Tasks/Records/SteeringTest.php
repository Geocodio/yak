<?php

use App\DataTransferObjects\ThreadEntry;
use App\Enums\SteeringMode;
use App\Enums\TaskStatus;
use App\Jobs\FlushSteeringMessagesJob;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\TaskLog;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use App\Services\ThreadBuilder;
use Illuminate\Support\Facades\Queue;

/**
 * Flushes the queued messages of a finished conversation and returns what the follow-up factory was asked to make.
 *
 * @param  bool  $isRefused  the factory cannot make the follow-up
 * @return list<array<int|string, mixed>>
 */
function tasksG5Flush(YakTask $root, bool $isRefused = false): array
{
    $asked = [];
    $factory = Mockery::mock(FollowUpTaskFactory::class);
    app()->instance(FollowUpTaskFactory::class, $factory);
    $factory->shouldReceive('create')->andReturnUsing(function (...$arguments) use (&$asked, $root, $isRefused): ?YakTask {
        $asked[] = $arguments;

        return $isRefused ? null : YakTask::factory()->create(['parent_task_id' => $root->id]);
    });

    (new FlushSteeringMessagesJob($root->id))->handle($factory);

    return $asked;
}

function tasksG5Finished(): YakTask
{
    return YakTask::factory()->create(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/widgets/pull/1']);
}

it('queues a message on the root of the chain, with the reviewer of a review', function () {
    $root = YakTask::factory()->create();
    $child = YakTask::factory()->create(['parent_task_id' => $root->id]);

    expect(PendingSteeringMessage::queueFor($child, 'off by one', 'github_review', reviewerLogin: 'alice'))
        ->root_task_id->toBe($root->id)
        ->reviewer_login->toBe('alice');
});

it('flushes the notes of Yak into one follow-up and clears them, also a note steered too late', function () {
    $root = tasksG5Finished();
    PendingSteeringMessage::queueFor($root, 'first note', 'system');
    PendingSteeringMessage::queueFor($root, 'second note', 'ci', mode: SteeringMode::Steer);

    $asked = tasksG5Flush($root);

    expect($asked)->toHaveCount(1)
        ->and($asked[0][1])->toContain("- first note\n- second note")
        ->and($asked[0][1])->not->toContain('[Yak:')
        ->and($asked[0][2])->toBe('steering')
        ->and(PendingSteeringMessage::count())->toBe(0);
});

it('keeps the notes when the follow-up cannot be made', function () {
    $root = tasksG5Finished();
    PendingSteeringMessage::queueFor($root, 'note', 'system');

    tasksG5Flush($root, isRefused: true);

    expect(PendingSteeringMessage::count())->toBe(1);
});

it('starts a waiting review as its own follow-up and leaves the notes of Yak for that turn', function () {
    $root = tasksG5Finished();
    PendingSteeringMessage::queueFor($root, 'plain note', 'system');
    PendingSteeringMessage::queueFor($root, "> Quoted summary\n\nInline comments:", 'github_review', reviewerLogin: 'alice');

    $asked = tasksG5Flush($root);

    expect($asked)->toHaveCount(1)
        ->and($asked[0][1])->toBe("> Quoted summary\n\nInline comments:")
        ->and($asked[0][2])->toBe('github')
        ->and($asked[0][4])->toBe(['alice'])
        ->and(PendingSteeringMessage::pluck('source')->all())->toBe(['system']);
});

it('flushes when a task succeeds with messages waiting on its chain, and at no other save', function () {
    Queue::fake([FlushSteeringMessagesJob::class]);
    $quiet = YakTask::factory()->running()->create();
    $root = YakTask::factory()->running()->create();
    PendingSteeringMessage::queueFor($root, 'a note', 'dashboard');

    $quiet->update(['status' => TaskStatus::Success]);
    $root->update(['description' => 'updated description']);
    Queue::assertNotPushed(FlushSteeringMessagesJob::class);

    $root->update(['status' => TaskStatus::Success]);
    Queue::assertPushed(FlushSteeringMessagesJob::class, fn (FlushSteeringMessagesJob $job) => $job->rootTaskId === $root->id);
});

it('hands steered messages to the run and records them in the thread', function () {
    $root = YakTask::factory()->create(['status' => TaskStatus::Success]);
    $run = YakTask::factory()->create(['parent_task_id' => $root->id, 'status' => TaskStatus::Running]);
    $steered = PendingSteeringMessage::queueFor($run, 'use the v2 endpoint', 'slack', mode: SteeringMode::Steer, authorName: 'Ada');
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => null, 'pending_steering_message_id' => $steered->id]);
    PendingSteeringMessage::queueFor($run, 'later, add docs', 'dashboard');

    $sent = [];
    $delivered = PendingSteeringMessage::deliverSteeredFor($run, PendingSteeringMessage::steeredFor($run), function (PendingSteeringMessage $message) use (&$sent): bool {
        $sent[] = [$message->text, $message->attachments->pluck('id')->all()];

        return true;
    });

    expect($delivered)->toBe(1)
        ->and($sent)->toBe([['use the v2 endpoint', [$attachment->id]]])
        ->and(PendingSteeringMessage::pluck('text')->all())->toBe(['later, add docs'])
        ->and($attachment->fresh())
        ->yak_task_id->toBe($run->id)
        ->pending_steering_message_id->toBeNull()
        ->context->toBe(TaskAttachment::CONTEXT_STEERING);

    expect(app(ThreadBuilder::class)->build($run)->first(fn (ThreadEntry $entry) => $entry->text === 'use the v2 endpoint'))
        ->kind->toBe('user')
        ->authorName->toBe('Ada')
        ->source->toBe('slack')
        ->attachmentIds->toBe([$attachment->id]);
});

it('keeps a steered message the run could not send, and those after it', function () {
    $run = YakTask::factory()->create(['status' => TaskStatus::Running]);
    foreach (['first', 'second', 'third'] as $text) {
        PendingSteeringMessage::queueFor($run, $text, 'dashboard', mode: SteeringMode::Steer);
    }

    $delivered = PendingSteeringMessage::deliverSteeredFor($run, PendingSteeringMessage::steeredFor($run), fn (PendingSteeringMessage $message): bool => $message->text === 'first');

    expect($delivered)->toBe(1)
        ->and(PendingSteeringMessage::orderBy('id')->pluck('text')->all())->toBe(['second', 'third'])
        ->and(TaskLog::where('message', ThreadBuilder::STEERING_MESSAGE_LOG)->count())->toBe(1);
});

it('does not send a steered message withdrawn or switched back after it was read', function () {
    $run = YakTask::factory()->create(['status' => TaskStatus::Running]);
    $withdrawn = PendingSteeringMessage::queueFor($run, 'withdrawn', 'dashboard', mode: SteeringMode::Steer);
    $switched = PendingSteeringMessage::queueFor($run, 'switched', 'dashboard', mode: SteeringMode::Steer);
    $read = PendingSteeringMessage::steeredFor($run);

    $withdrawn->withdraw();
    $switched->update(['mode' => SteeringMode::Queue]);

    expect(PendingSteeringMessage::deliverSteeredFor($run, $read, fn (): bool => throw new RuntimeException('nothing should be sent')))->toBe(0)
        ->and(PendingSteeringMessage::pluck('text')->all())->toBe(['switched']);
});
