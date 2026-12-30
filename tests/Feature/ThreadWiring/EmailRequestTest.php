<?php

use App\Http\Resources\ThreadMessagesData;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;

function wiringRequestTask(string $source, string $description): YakTask
{
    $thread = Thread::factory()->create();

    return YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'source' => $source, 'description' => $description]);
}

it('shows the note of an email first and the forwarded mail as a separate block', function (): void {
    $task = wiringRequestTask('email', "Look at [Image #1].\nThanks\n\n---\n\n---------- Forwarded message ---------\nFrom: Sentry <noreply@example.test>\nDate: Sun, Nov 9, 2026 at 8:31 PM\nSubject: Budget\nTo: <jane@example.test>\n\n\n• one\n• two\n\nSecond paragraph");

    foreach ([['reference' => 'Image #1', 'original_name' => 'shot.png'], ['reference' => null, 'original_name' => 'other.png']] as $attributes) {
        TaskAttachment::factory()->create(['yak_task_id' => $task->id, 'context' => TaskAttachment::CONTEXT_REQUEST, ...$attributes]);
    }

    $message = collect(ThreadMessagesData::for($task->thread))->firstWhere('id', 'initial-message');

    expect($message['email']['noteHtml'])->toStartWith('<p>Look at ')->toContain('data-attachment-ref="Image #1"')->toContain("<br>\nThanks</p>")
        ->and($message['email']['forwarded'])->toMatchArray(['from' => 'Sentry <noreply@example.test>', 'subject' => 'Budget'])
        ->and($message['email']['forwarded']['bodyHtml'])->toContain('<ul><li>one</li><li>two</li></ul>')->toContain('<p>Second paragraph</p>')
        ->and($message['text'])->toContain('Forwarded message')
        ->and($message['bodyHtml'])->toContain('<ul><li>one</li>')
        ->and($message['attachments'])->toHaveCount(2);

    $slack = wiringRequestTask('slack', 'Hello');

    expect(collect(ThreadMessagesData::for($slack->thread))->firstWhere('id', 'initial-message'))->not->toHaveKey('email');
});

it('reads the request as an email also once the first turn has started', function (): void {
    $task = wiringRequestTask('email', 'x');
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $task->thread_id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => "Note.\n\n---\n\nFrom: A <a@example.test>\nDate: today\n\n• one\n• two"]);

    $message = collect(ThreadMessagesData::for($task->thread))->first();

    expect($message['email']['noteHtml'])->toBe('<p>Note.</p>')
        ->and($message['email']['forwarded']['bodyHtml'])->toContain('<ul><li>one</li>');
});
