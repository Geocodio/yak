<?php

use App\Enums\NoteState;
use App\Models\ThreadNote;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Threads/Notes/NoteTestHelpers.php';

it('Send now sends one note and leaves the others on the list', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $first = postNote($thread, $priya, notePayload('Use the shared helper.'))->assertCreated()->json('note.id');
    postNote($thread, $priya, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    $key = (string) Str::uuid();

    $this->actingAs($priya)->postJson(route('threads.notes.send-now', [$thread, $first]), ['send_key' => $key])->assertOk()->assertJsonPath('status', 'sent');

    $notes = ThreadNote::query()->where('thread_id', $thread->id)->orderBy('number')->get();

    expect($notes[0]->state)->toBe(NoteState::Sent)
        ->and($notes[1]->state)->toBe(NoteState::Ready);
});

it('Send now of a note that went out already answers with the new state', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $first = postNote($thread, $priya)->assertCreated()->json('note.id');
    sendNotes($thread, $priya)->assertOk();

    $this->actingAs($priya)->postJson(route('threads.notes.send-now', [$thread, $first]), ['send_key' => (string) Str::uuid()])->assertStatus(409)->assertJsonPath('error', 'nothing_to_send');
});
