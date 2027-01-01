<?php

use App\Enums\TurnMessageState;
use App\Http\Resources\ThreadMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;

/** @return array{Thread, YakTask, TaskRun} */
function threadWithRunOfAda(): array
{
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix the login bug', 'source' => 'dashboard']);
    $run = TaskRun::factory()->create([
        'yak_task_id' => $task->id, 'thread_id' => $thread->id, 'model' => 'opus', 'prompt' => 'ASSEMBLED PROMPT with system notes',
        'driver_user_id' => User::factory()->create(['name' => 'Ada Lovelace'])->id,
    ]);

    return [$thread, $task, $run];
}

function queuedMessageFor(YakTask $task, array $attributes): PendingSteeringMessage
{
    return PendingSteeringMessage::query()->create([
        'root_task_id' => $task->id, 'source' => 'thread', 'mode' => 'steer', 'author_name' => 'Grace Hopper',
        'uuid' => '00000000-0000-4000-8000-000000000004', ...$attributes,
    ]);
}

it("shows the first prompt with the person's words, not the assembled prompt", function (): void {
    [$thread, , $run] = threadWithRunOfAda();
    $row = ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000006']);

    expect(ThreadMessagesData::for($thread))->toBe([[
        'id' => 'turn-message-' . $row->id,
        'channelCard' => null,
        'review' => null,
        'answeredQuestions' => null,
        'noteSet' => null,
        'decision' => null,
        'uuid' => '00000000-0000-4000-8000-000000000006',
        'text' => 'Fix the login bug',
        'authorName' => 'Ada Lovelace',
        'authorInitials' => 'AL',
        'via' => null,
        'isReply' => false,
        'author' => ['id' => null, 'name' => 'Ada Lovelace', 'firstName' => 'Ada', 'initials' => 'AL', 'avatarUrl' => null, 'colour' => null],
        'isRetry' => false,
        'retryNumber' => null,
        'model' => 'opus',
        'effort' => null,
        'state' => 'pending',
        'canEditText' => false,
        'intent' => null,
        'sendKey' => null,
        'mode' => null,
        'sentAt' => now()->toIso8601String(),
        'readAfterSequence' => null,
        'bodyHtml' => "<p>Fix the login bug</p>\n",
        'attachments' => [],
        'attachmentIds' => [],
    ]])
        ->and(ThreadMessagesData::for(Thread::factory()->create()))->toBe([]);
});

it('lists a steer after the prompt, in send order, with its own text, author, model and files', function (): void {
    [$thread, $task, $run] = threadWithRunOfAda();
    $steer = queuedMessageFor($task, ['text' => 'Use **v2**', 'model' => 'sonnet']);
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => null, 'pending_steering_message_id' => $steer->id]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => $steer->uuid, 'pending_steering_message_id' => $steer->id, 'created_at' => now()->addMinute()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000006']);

    $messages = ThreadMessagesData::for($thread);

    expect(array_column($messages, 'uuid'))->toBe(['00000000-0000-4000-8000-000000000006', $steer->uuid])
        ->and($messages[1])->toMatchArray(['text' => 'Use **v2**', 'authorName' => 'Grace Hopper', 'authorInitials' => 'GH', 'model' => 'sonnet', 'bodyHtml' => "<p>Use <strong>v2</strong></p>\n", 'attachmentIds' => [$attachment->id]])
        ->and(array_column($messages[1]['attachments'], 'id'))->toBe([$attachment->id]);
});

it('maps turn message states to pending, read and cancelled', function (TurnMessageState $state, string $expected): void {
    [$thread, , $run] = threadWithRunOfAda();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => $state]);

    expect(ThreadMessagesData::for($thread)[0]['state'])->toBe($expected);
})->with([
    'sent' => [TurnMessageState::Sent, 'pending'],
    'queued' => [TurnMessageState::Queued, 'pending'],
    'started' => [TurnMessageState::Started, 'read'],
    'completed' => [TurnMessageState::Completed, 'read'],
    'cancelled' => [TurnMessageState::Cancelled, 'cancelled'],
]);

it('leaves out rows that are no request of a person', function (): void {
    [$thread, , $run] = threadWithRunOfAda();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Please set up the preview', 'intent' => 'add_preview_manifest']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => '']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'text' => null]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'text' => 'Over to the next branch', 'source' => PendingSteeringMessage::STACK_SOURCE]);

    $messages = ThreadMessagesData::for($thread);

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toMatchArray(['text' => 'Please set up the preview', 'intent' => 'add_preview_manifest']);
});

it('shows the starting request and then the saved messages before the first turn', function (): void {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix the login bug', 'source' => 'dashboard']);
    $queued = queuedMessageFor($task, ['text' => 'Hello', 'mode' => 'queue']);

    $messages = ThreadMessagesData::for($thread);

    expect(array_column($messages, 'id'))->toBe(['initial-message', 'queued-message-' . $queued->id])
        ->and($messages[0])->toMatchArray(['text' => 'Fix the login bug', 'state' => 'pending', 'uuid' => null, 'authorName' => 'Yak'])
        ->and($messages[1])->toMatchArray(['text' => 'Hello', 'state' => 'pending', 'mode' => 'queue', 'authorName' => 'Grace Hopper', 'readAfterSequence' => null, 'canEditText' => false]);
});

it('carries the request files of the first message, not the files of a later answer', function (): void {
    [$thread, $task, $run] = threadWithRunOfAda();
    $task->update(['description' => 'Fix this [Image #1]']);
    $image = TaskAttachment::factory()->create(['yak_task_id' => $task->id, 'reference' => 'Image #1']);
    TaskAttachment::factory()->clarificationReply()->create(['yak_task_id' => $task->id, 'reference' => 'Image #2']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id]);

    $message = ThreadMessagesData::for($thread)[0];

    expect(array_column($message['attachments'], 'id'))->toBe([$image->id])
        ->and($message['attachmentIds'])->toBe([$image->id])
        ->and($message['bodyHtml'])->toContain('data-attachment-ref="Image #1"');
});

it('keeps a cancelled steer in the conversation where its person sent it', function (): void {
    [$thread, , $run] = threadWithRunOfAda();
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 3, 'type' => 'turn', 'payload' => ['state' => 'running', 'turnId' => $run->id], 'created_at' => now()->subMinutes(3)]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 5, 'created_at' => now()->subMinutes(2)]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 9, 'created_at' => now()->addMinute()]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'text' => 'Update the date too', 'author_name' => 'Grace Hopper', 'source' => 'thread', 'state' => TurnMessageState::Cancelled]);

    expect(ThreadMessagesData::for($thread)[0])->toMatchArray(['text' => 'Update the date too', 'state' => 'cancelled', 'readAfterSequence' => 5]);
});

it('places a steer where Claude took it in, never before its turn', function (): void {
    [$thread, $task, $run] = threadWithRunOfAda();
    foreach ([3 => 9, 5 => 8, 7 => 3, 9 => 1] as $sequence => $minutesAgo) {
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'created_at' => now()->subMinutes($minutesAgo)]
            + ($sequence === 3 ? ['type' => 'turn', 'payload' => ['state' => 'running', 'turnId' => $run->id]] : ['type' => 'entry', 'payload' => ['role' => 'assistant']]));
    }
    $absorbed = queuedMessageFor($task, ['text' => 'Absorbed', 'absorbed_at' => now()->subMinutes(2)]);
    $steer = fn (string $text, int $minutesAgo, array $extra = []) => ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'text' => $text, 'state' => TurnMessageState::Completed, 'created_at' => now()->subMinutes($minutesAgo), ...$extra]);
    $steer('Queued before the turn', 20);
    $steer('Handed over', 5);
    $steer('Absorbed', 4, ['uuid' => $absorbed->uuid, 'pending_steering_message_id' => $absorbed->id, 'state' => TurnMessageState::Started]);

    expect(array_column(ThreadMessagesData::for($thread), 'readAfterSequence', 'text'))
        ->toBe(['Queued before the turn' => 3, 'Handed over' => 5, 'Absorbed' => 7]);
});
