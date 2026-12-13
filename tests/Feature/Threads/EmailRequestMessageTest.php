<?php

use App\Http\Resources\ThreadMessagesData;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;

function emailRequestMessage(string $description, array $attachments = []): array
{
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'source' => 'email', 'description' => $description]);

    foreach ($attachments as $attributes) {
        TaskAttachment::factory()->create(['yak_task_id' => $task->id, 'context' => TaskAttachment::CONTEXT_REQUEST, ...$attributes]);
    }

    return collect(ThreadMessagesData::for($thread))->firstWhere('id', 'initial-message');
}

it('shows the note first and the forwarded mail as a separate block', function () {
    $message = emailRequestMessage("Look at this.\nThanks\n\n---\n\n---------- Forwarded message ---------\nFrom: Sentry <noreply@example.test>\nDate: Sun, Nov 9, 2026 at 8:31 PM\nSubject: Budget\nTo: <jane@example.test>\n\n\n• one\n• two\n\nSecond paragraph");

    expect($message['email']['noteHtml'])->toBe("<p>Look at this.<br>\nThanks</p>")
        ->and($message['email']['forwarded'])->toMatchArray(['from' => 'Sentry <noreply@example.test>', 'subject' => 'Budget'])
        ->and($message['email']['forwarded']['bodyHtml'])->toContain('<ul><li>one</li><li>two</li></ul>')->toContain('<p>Second paragraph</p>')
        ->and($message['text'])->toContain('Forwarded message')
        ->and($message['bodyHtml'])->toContain('<ul><li>one</li>');
});

it('puts an inline image at its place and the rest at the end', function () {
    $message = emailRequestMessage("See [Image #1] here.\n\n---\n\nFrom: A <a@example.test>\nDate: today\n\nbody", [
        ['reference' => 'Image #1', 'original_name' => 'shot.png'],
        ['reference' => null, 'original_name' => 'other.png'],
    ]);

    expect($message['email']['noteHtml'])->toContain('data-attachment-ref="Image #1"')
        ->and($message['attachments'])->toHaveCount(2);
});

it('has no email block for other channels', function () {
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'source' => 'slack', 'description' => 'Hello']);

    expect(collect(ThreadMessagesData::for($thread))->firstWhere('id', 'initial-message'))->not->toHaveKey('email');
});

it('keeps the email reading once the first turn has started', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'source' => 'email', 'description' => 'x']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'text' => "Note.\n\n---\n\nFrom: A <a@example.test>\nDate: today\n\n• one\n• two"]);

    $message = collect(ThreadMessagesData::for($thread))->first();

    expect($message['email']['noteHtml'])->toBe('<p>Note.</p>')
        ->and($message['email']['forwarded']['bodyHtml'])->toContain('<ul><li>one</li>');
});
