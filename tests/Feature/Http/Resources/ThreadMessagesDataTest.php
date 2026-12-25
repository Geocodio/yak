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
use Illuminate\Support\Str;

function threadWithRun(): array
{
    $thread = Thread::factory()->create();
    $driver = User::factory()->create(['name' => 'Ada Lovelace']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix the login bug']);
    $run = TaskRun::factory()->create([
        'yak_task_id' => $task->id,
        'thread_id' => $thread->id,
        'driver_user_id' => $driver->id,
        'prompt' => 'ASSEMBLED PROMPT with system notes',
        'model' => 'opus',
    ]);

    return [$thread, $task, $run];
}

it('lists prompts and steers in send order', function () {
    [$thread, $task, $run] = threadWithRun();
    $steer = PendingSteeringMessage::query()->create([
        'root_task_id' => $task->id, 'text' => 'Also check the logout', 'source' => 'thread',
        'mode' => 'steer', 'author_name' => 'Grace Hopper', 'uuid' => '00000000-0000-4000-8000-000000000004', 'model' => 'sonnet',
    ]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000004', 'pending_steering_message_id' => $steer->id, 'created_at' => now()->addMinute()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000006', 'created_at' => now()]);

    $messages = ThreadMessagesData::for($thread);

    expect(array_column($messages, 'uuid'))->toBe(['00000000-0000-4000-8000-000000000006', '00000000-0000-4000-8000-000000000004'])
        ->and($messages[0])->toMatchArray(['authorName' => 'Ada Lovelace', 'authorInitials' => 'AL', 'model' => 'opus', 'readAfterSequence' => null, 'attachmentIds' => []])
        ->and($messages[1])->toMatchArray(['text' => 'Also check the logout', 'authorName' => 'Grace Hopper', 'authorInitials' => 'GH', 'model' => 'sonnet']);
});

it('maps turn message states to pending, read and cancelled', function (TurnMessageState $state, string $expected) {
    [$thread, , $run] = threadWithRun();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => $state]);

    expect(ThreadMessagesData::for($thread)[0]['state'])->toBe($expected);
})->with([
    'sent' => [TurnMessageState::Sent, 'pending'],
    'queued' => [TurnMessageState::Queued, 'pending'],
    'started' => [TurnMessageState::Started, 'read'],
    'completed' => [TurnMessageState::Completed, 'read'],
    'cancelled' => [TurnMessageState::Cancelled, 'cancelled'],
]);

it("uses the person's words, not the assembled prompt", function () {
    [$thread, , $run] = threadWithRun();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id]);

    expect(ThreadMessagesData::for($thread)[0]['text'])->toBe('Fix the login bug');
});

it('leaves out other threads', function () {
    [, , $run] = threadWithRun();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id]);

    expect(ThreadMessagesData::for(Thread::factory()->create()))->toBe([]);
});

it('renders markdown and lists the files sent with a steer', function () {
    [$thread, $task, $run] = threadWithRun();
    $steer = PendingSteeringMessage::query()->create([
        'root_task_id' => $task->id, 'text' => 'Use **v2**', 'source' => 'thread',
        'mode' => 'steer', 'author_name' => 'Grace Hopper', 'uuid' => '00000000-0000-4000-8000-000000000004', 'model' => 'sonnet',
    ]);
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => null, 'pending_steering_message_id' => $steer->id]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000004', 'pending_steering_message_id' => $steer->id]);

    $message = ThreadMessagesData::for($thread)[0];

    expect($message['bodyHtml'])->toContain('<strong>v2</strong>')
        ->and(array_column($message['attachments'], 'id'))->toBe([$attachment->id])
        ->and($message['attachmentIds'])->toBe([$attachment->id]);
});

it('lists a message typed while the thread waits as not read yet', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    PendingSteeringMessage::query()->create(['root_task_id' => $task->id, 'text' => 'Hello', 'source' => 'thread', 'mode' => 'queue', 'author_name' => 'Ada Lovelace', 'uuid' => (string) Str::uuid()]);

    $messages = ThreadMessagesData::for($thread);

    // The starting request is the first pending message; the saved one follows it.
    expect($messages)->toHaveCount(2)
        ->and($messages[0]['id'])->toBe('initial-message')
        ->and($messages[1]['state'])->toBe('pending')
        ->and($messages[1]['text'])->toBe('Hello');
});

it('carries the request attachments of the first message', function () {
    [$thread, $task, $run] = threadWithRun();
    $task->update(['description' => 'Fix this [Image #1]']);
    $image = TaskAttachment::factory()->create(['yak_task_id' => $task->id, 'reference' => 'Image #1']);
    TaskAttachment::factory()->clarificationReply()->create(['yak_task_id' => $task->id, 'reference' => 'Image #2']);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid()]);

    $message = ThreadMessagesData::for($thread)[0];

    expect(array_column($message['attachments'], 'id'))->toBe([$image->id])
        ->and($message['attachmentIds'])->toBe([$image->id])
        ->and($message['bodyHtml'])->toContain('data-attachment-ref="Image #1"');
});

it('carries the intent of a request the dashboard made', function () {
    [$thread, , $run] = threadWithRun();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => 'Please set up the preview', 'intent' => 'add_preview_manifest']);

    expect(ThreadMessagesData::for($thread)[0])->toMatchArray(['text' => 'Please set up the preview', 'intent' => 'add_preview_manifest']);
});

it('has no send key on messages from other clients', function () {
    [$thread, , $run] = threadWithRun();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id]);

    expect(ThreadMessagesData::for($thread)[0])->toMatchArray(['sendKey' => null, 'mode' => null]);
});

it('keeps a cancelled steer in the conversation where its person sent it', function () {
    [$thread, $task, $run] = threadWithRun();
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 5, 'created_at' => now()->subMinutes(2)]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 9, 'created_at' => now()->addMinute()]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => 3, 'type' => 'turn', 'payload' => ['state' => 'running', 'turnId' => $run->id], 'created_at' => now()->subMinutes(3)]);
    ThreadTurnMessage::factory()->steer()->create([
        'task_run_id' => $run->id, 'uuid' => '00000000-0000-4000-8000-000000000031', 'text' => 'Update the changelog date too',
        'author_name' => 'Grace Hopper', 'source' => 'thread', 'state' => TurnMessageState::Cancelled, 'created_at' => now(),
    ]);

    $message = collect(ThreadMessagesData::for($thread))->firstWhere('uuid', '00000000-0000-4000-8000-000000000031');

    expect($message)->toMatchArray(['text' => 'Update the changelog date too', 'state' => 'cancelled', 'readAfterSequence' => 5]);
});

it('places a steer where Claude took it in, not at the start of its turn', function () {
    [$thread, $task, $run] = threadWithRun();
    $this->freezeSecond();
    $event = fn (int $sequence, int $minutesAgo, string $type = 'entry', array $payload = ['role' => 'assistant']) => ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => $type, 'payload' => $payload, 'created_at' => now()->subMinutes($minutesAgo)]);
    $event(3, 9, 'turn', ['state' => 'running', 'turnId' => $run->id]);
    $event(5, 8);
    $event(7, 3);
    $event(9, 1);

    $absorbed = PendingSteeringMessage::query()->create(['root_task_id' => $task->id, 'text' => 'Absorbed', 'source' => 'thread', 'mode' => 'steer', 'uuid' => (string) Str::uuid(), 'absorbed_at' => now()->subMinutes(2)]);
    $steer = fn (string $text, int $minutesAgo, array $extra = []) => ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'text' => $text, 'state' => TurnMessageState::Completed, 'created_at' => now()->subMinutes($minutesAgo), ...$extra]);
    $steer('Queued before the turn', 20);
    $steer('Handed over', 5);
    $steer('Absorbed', 4, ['uuid' => $absorbed->uuid, 'pending_steering_message_id' => $absorbed->id, 'state' => TurnMessageState::Started]);

    expect(collect(ThreadMessagesData::for($thread))->pluck('readAfterSequence', 'text')->all())
        ->toBe(['Queued before the turn' => 3, 'Handed over' => 5, 'Absorbed' => 7]);
});
