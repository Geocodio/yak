<?php

use App\Enums\NoteState;
use App\Http\Resources\ThreadNotesData;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Threads\ThreadTurns;
use App\Support\AttachmentNumbering;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/NoteTestHelpers.php';

beforeEach(fn () => Storage::fake('artifacts'));

/**
 * The form the note box sends when files go with the note.
 *
 * @param  array<string, mixed>|null  $payload
 */
function postNoteWithFiles(Thread $thread, User $author, ?array $payload = null, array $files = [])
{
    return test()->actingAs($author)->post(route('threads.notes.store', $thread), [
        'payload' => json_encode($payload ?? notePayload()),
        'attachments' => $files === [] ? [UploadedFile::fake()->image('avatar.png')] : $files,
    ], ['Accept' => 'application/json']);
}

it('stores the files of a note with the note, lists them on it and keeps them out of the conversation', function () {
    [$thread, $priya] = notesWorld();

    $response = postNoteWithFiles($thread, $priya, notePayload('The avatar is cut off.', 22, ['<div>', '', '</div>']))->assertCreated();

    $note = ThreadNote::query()->sole();
    $attachment = TaskAttachment::query()->sole();

    expect($note->codeAnchor()['lines'])->toBe(['<div>', '', '</div>'])
        ->and($attachment->getAttribute('thread_note_id'))->toBe($note->id)
        ->and($attachment->context)->toBe(TaskAttachment::CONTEXT_NOTE)
        ->and($attachment->reference)->toBeNull()
        ->and($response->json('note.attachments.0.name'))->toBe('avatar.png')
        ->and($response->json('note.attachments.0.isImage'))->toBeTrue()
        ->and(ThreadNotesData::for($thread->refresh(), $priya)['notes'][0]['attachments'])->toHaveCount(1)
        ->and(TaskAttachment::query()->ofMessages()->count())->toBe(0)
        ->and(AttachmentNumbering::nextNumberFor($thread->messagesRootTask()->conversation()))->toBe(1);
});

it('refuses a file over the attachment limit', function () {
    [$thread, $priya] = notesWorld();
    config(['yak.attachments.max_file_kb' => 1]);

    postNoteWithFiles($thread, $priya, files: [UploadedFile::fake()->create('huge.png', 50, 'image/png')])->assertUnprocessable()->assertJsonValidationErrors('attachments.0');

    expect(ThreadNote::query()->count())->toBe(0);
});

it('sends the files with the note set, labelled after the earlier files of the conversation', function () {
    [$thread, $priya] = notesWorldWithRunner();
    TaskAttachment::factory()->create(['yak_task_id' => $thread->headTask()->id, 'reference' => 'Image #1']);
    postNote($thread, $priya, notePayload('No file here.'))->assertCreated();
    postNoteWithFiles($thread, $priya, notePayload('The avatar is cut off.', 40, ['<img>']))->assertCreated();

    sendNotes($thread, $priya)->assertOk()->assertJsonPath('status', 'sent');

    $run = TaskRun::query()->where('thread_id', $thread->id)->sole();
    $prompt = ThreadTurnMessage::query()->where('uuid', $run->prompt_uuid)->sole();
    $attachment = TaskAttachment::query()->whereNotNull('thread_note_id')->sole();

    expect($attachment->thread_turn_message_id)->toBe($prompt->id)
        ->and($attachment->context)->toBe(TaskAttachment::CONTEXT_REQUEST)
        ->and($attachment->reference)->toBe('Image #2')
        ->and($prompt->note_set['notes'][0])->not->toHaveKey('attachments')
        ->and($prompt->note_set['notes'][1]['attachments'])->toBe(['Image #2'])
        ->and($prompt->text)->toContain('line 40: The avatar is cut off. [Image #2]')
        ->and($run->prompt)->toContain('2. Priya Nair, on resources/js/board/DealCard.tsx line 40 "<img>": The avatar is cut off. [Image #2]')
        ->and($run->prompt)->toContain('1. Priya Nair, on resources/js/board/DealCard.tsx lines 22 to 24 "toLocaleDateString(\'en-US\', {": No file here.' . "\n");
});

it('puts the files of a waiting set on its request, and gives notes and files back when the set is withdrawn', function () {
    [$thread, $priya] = notesWorldWithRunner();
    app(ThreadTurns::class)->start($thread->headTask(), 'Rename the helper', $priya, null);
    postNoteWithFiles($thread, $priya)->assertCreated();
    sendNotes($thread, $priya)->assertOk()->assertJsonPath('status', 'queued');
    $queued = PendingSteeringMessage::queuedRequestsFor($thread)->sole();

    expect($queued->attachments)->toHaveCount(1)
        ->and($queued->attachments->first()->reference)->toBe('Image #1');

    $this->actingAs($priya)->delete(route('threads.queued-messages.destroy', [$thread, $queued->id]));

    $attachment = TaskAttachment::query()->sole();

    expect($attachment->pending_steering_message_id)->toBeNull()
        ->and($attachment->context)->toBe(TaskAttachment::CONTEXT_NOTE)
        ->and($attachment->reference)->toBeNull()
        ->and(Storage::disk('artifacts')->exists($attachment->disk_path))->toBeTrue()
        ->and(PendingSteeringMessage::queuedRequestsFor($thread)->count())->toBe(0)
        ->and(ThreadNote::query()->sole()->state)->toBe(NoteState::Ready)
        ->and(ThreadNote::query()->sole()->send_key)->toBeNull();
});

it('deletes the files of a removed note once its undo window has passed', function () {
    [$thread, $priya] = notesWorld();
    $this->travel(-1)->hours();
    postNoteWithFiles($thread, $priya)->assertCreated();
    postNoteWithFiles($thread, $priya, notePayload('Keep this one.', 30, ['<p>']))->assertCreated();
    $this->travelBack();
    [$removed, $kept] = ThreadNote::query()->orderBy('id')->get()->all();
    $removedFile = TaskAttachment::query()->withoutGlobalScopes()->where('thread_note_id', $removed->id)->sole();

    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $removed]))->assertNoContent();
    $this->artisan('model:prune', ['--model' => [TaskAttachment::class]])->assertSuccessful();

    expect(TaskAttachment::query()->withoutGlobalScopes()->count())->toBe(2);

    $this->travel(ThreadNotes::UNDO_SECONDS + 1)->seconds();
    $this->artisan('model:prune', ['--model' => [TaskAttachment::class]])->assertSuccessful();

    expect(TaskAttachment::query()->withoutGlobalScopes()->pluck('thread_note_id')->all())->toBe([$kept->id]);
    Storage::disk('artifacts')->assertMissing($removedFile->disk_path);
});
