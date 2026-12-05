<?php

use App\Contracts\SandboxShell;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Threads\SteeringText;
use App\Services\Threads\ThreadShell;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Storage;

function steerMessage(string $source, string $text = 'also the footer', ?string $authorName = null): PendingSteeringMessage
{
    $task = YakTask::factory()->create();

    return PendingSteeringMessage::query()->create(['root_task_id' => $task->id, 'text' => $text, 'source' => $source, 'author_name' => $authorName, 'mode' => 'steer', 'uuid' => (string) Str::uuid()]);
}

function bindStagingShell(bool $succeeds): void
{
    $result = Mockery::mock(ProcessResult::class);
    $result->shouldReceive('failed')->andReturn(! $succeeds);
    $result->shouldReceive('errorOutput')->andReturn('boom');
    $shell = Mockery::mock(SandboxShell::class);
    $shell->shouldReceive('run')->andReturn($result);
    $shell->shouldReceive('pushFile');
    app()->bind(ThreadShell::class, fn () => $shell);
}

function attach(PendingSteeringMessage $message): void
{
    Storage::fake('artifacts');
    Storage::disk('artifacts')->put('attachments/a/shot.png', 'png');
    TaskAttachment::factory()->create(['yak_task_id' => null, 'pending_steering_message_id' => $message->id, 'disk_path' => 'attachments/a/shot.png', 'original_name' => 'shot.png']);
}

it('wraps a message from a person', function () {
    $text = SteeringText::for(Thread::factory()->create(), steerMessage('thread', authorName: 'Priya Nair'));

    expect($text)->toBe("[Yak: steer from Priya Nair]\n\nalso the footer");
});

it('leaves a message Yak framed itself unchanged', function () {
    expect(SteeringText::for(Thread::factory()->create(), steerMessage('stack', 'framed')))->toBe('framed');
});

it('appends staged attachments', function () {
    $message = steerMessage('thread', authorName: 'Priya Nair');
    attach($message);
    bindStagingShell(true);

    $text = SteeringText::for(Thread::factory()->create(), $message);

    expect($text)->toStartWith("[Yak: steer from Priya Nair]\n\nalso the footer\n\n")
        ->and($text)->toContain('## Attached files')->toContain('shot.png');
});

it('keeps wrapper and text when staging fails', function () {
    $message = steerMessage('thread', authorName: 'Priya Nair');
    attach($message);
    bindStagingShell(false);

    expect(SteeringText::for(Thread::factory()->create(), $message))->toBe("[Yak: steer from Priya Nair]\n\nalso the footer");
});

it('delivers the wrapper line, the text and one attachment as one message', function () {
    $message = steerMessage('thread', authorName: 'Priya Nair');
    attach($message);
    bindStagingShell(true);

    $message->attachments()->update(['size_bytes' => 2_097_152]);
    $size = '2 MB';
    expect(SteeringText::for(Thread::factory()->create(), $message))->toBe(
        "[Yak: steer from Priya Nair]\n\nalso the footer\n\n## Attached files\n\nThe person attached these files to their message. Open each one with the Read tool before you start (it renders images, screenshots and PDFs). Where the message mentions a label like [Image #1], it means the file listed with that label. They live outside the repository: don't copy them into it unless you are asked to.\n\n- `/home/yak/attachments/{$message->attachments()->first()->id}/shot.png` (image/png, {$size})"
    );
});
