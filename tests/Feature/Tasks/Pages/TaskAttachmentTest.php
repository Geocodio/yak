<?php

use App\Enums\TaskStatus;
use App\Models\AskMessage;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Models\YakTask;
use App\Support\AttachmentNumbering;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('artifacts');
    $this->actingAs(User::factory()->create());
});

function tasksG6Stored(TaskAttachment $attachment, string $contents = 'png'): TaskAttachment
{
    Storage::disk('artifacts')->put($attachment->disk_path, $contents);

    return $attachment;
}

it('caps attachments in count and size and checks the labels', function () {
    config(['yak.attachments.max_files' => 2, 'yak.attachments.max_file_kb' => 100]);
    $task = YakTask::factory()->create(['status' => TaskStatus::Running]);
    $send = fn (array $files, array $refs = []) => $this->post(route('threads.messages.store', $task->thread), ['message' => 'see these', 'attachments' => $files, 'attachment_refs' => $refs]);

    $send(array_map(fn (string $name) => UploadedFile::fake()->create($name, 50), ['a.pdf', 'b.pdf', 'c.pdf']))
        ->assertSessionHasErrors(['attachments' => 'Attach up to 2 files per message.']);
    $send([UploadedFile::fake()->create('huge.pdf', 101)])
        ->assertSessionHasErrors(['attachments.0' => 'Too large: attachments can be up to 0.1 MB each.']);
    $send([UploadedFile::fake()->create('a.pdf', 1)], ['<b>Image</b>'])
        ->assertSessionHasErrors('attachment_refs.0');

    expect(TaskAttachment::count())->toBe(0);
});

it('serves previewable files inline, text strictly as plain text and everything else as a download', function () {
    $image = tasksG6Stored(TaskAttachment::factory()->create());
    $pdf = tasksG6Stored(TaskAttachment::factory()->file('spec.pdf', 'application/pdf')->create());
    $zip = tasksG6Stored(TaskAttachment::factory()->file('bundle.zip', 'application/zip')->create());

    $this->get($image->url())->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get($pdf->url())->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename=spec.pdf');

    foreach ([['page.html', 'text/html'], ['icon.svg', 'image/svg+xml'], ['worker.log', 'application/octet-stream']] as [$name, $mime]) {
        $text = tasksG6Stored(TaskAttachment::factory()->file($name, $mime)->create(), '<script>alert(1)</script>');
        $this->get($text->url())->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    $this->get($zip->url())->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->assertDownload('bundle.zip')
        ->assertHeader('Cache-Control', 'max-age=86400, private');
    $this->get($pdf->downloadUrl())->assertHeader('Content-Type', 'application/octet-stream')->assertDownload('spec.pdf');
});

it('serves a file only to a signed-in person through a signed URL', function () {
    $attachment = tasksG6Stored(TaskAttachment::factory()->create());

    $this->get(route('task-attachments.show', $attachment))->assertForbidden();
    $this->get($attachment->url() . '&download=1')->assertForbidden();
    $this->get($attachment->url())->assertOk();

    auth()->logout();
    $this->get($attachment->url())->assertRedirect(route('login'));
});

it('shows a file of a question to Ask Yak only to the person who asked', function () {
    $asker = User::factory()->create();
    $attachment = TaskAttachment::factory()->ofQuestion(AskMessage::factory()->create(['user_id' => $asker->id]), 'png')->create();

    $this->get($attachment->url())->assertNotFound();
    $this->actingAs($asker)->get($attachment->url())->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

it('keeps the same URL within the hour so polling keeps the cache', function () {
    $attachment = TaskAttachment::factory()->create();
    $this->travelTo(now()->startOfHour()->addMinutes(5));
    $first = $attachment->url();
    $this->travel(50)->minutes();

    expect($attachment->url())->toBe($first);
});

it('removes the file from disk with the attachment', function () {
    $attachment = tasksG6Stored(TaskAttachment::factory()->create());

    $attachment->delete();

    Storage::disk('artifacts')->assertMissing($attachment->disk_path);
});

it('numbers files across the whole conversation, queued ones included', function () {
    $root = YakTask::factory()->create(['status' => TaskStatus::Success]);
    $child = YakTask::factory()->create(['parent_task_id' => $root->id, 'status' => TaskStatus::Running]);
    TaskAttachment::factory()->for($root, 'task')->create(['reference' => 'Image #1']);
    TaskAttachment::factory()->for($child, 'task')->create(['reference' => 'File #2']);
    $queued = PendingSteeringMessage::queueFor($child, 'note', 'dashboard');
    TaskAttachment::factory()->create(['yak_task_id' => null, 'pending_steering_message_id' => $queued->id, 'reference' => 'Image #5']);
    TaskAttachment::factory()->create(['reference' => 'Image #40']);

    expect(AttachmentNumbering::nextNumberFor($child->conversation()))->toBe(6)
        ->and(AttachmentNumbering::nextNumberFor(YakTask::factory()->create()->conversation()))->toBe(1);
});

it('moves the files of a note onto the task when a retry folds the note in', function () {
    $task = YakTask::factory()->create(['status' => TaskStatus::Failed]);
    $message = PendingSteeringMessage::queueFor($task, 'Also match [Image #1]', 'dashboard');
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => null, 'pending_steering_message_id' => $message->id, 'reference' => 'Image #1']);

    expect(PendingSteeringMessage::drainFor($task, $message))->toContain('Also match [Image #1]')
        ->and($attachment->fresh()->yak_task_id)->toBe($task->id)
        ->and($attachment->fresh()->pending_steering_message_id)->toBeNull();
});
