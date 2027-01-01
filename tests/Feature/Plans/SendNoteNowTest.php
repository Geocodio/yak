<?php

use App\Enums\NoteState;
use App\Models\ThreadNote;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Threads/Notes/NoteTestHelpers.php';

it('sends one note now, leaves the others on the list and refuses to send it twice', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $first = postNote($thread, $priya, notePayload('Use the shared helper.'))->assertCreated()->json('note.id');
    postNote($thread, $priya, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    $sendNow = fn () => $this->actingAs($priya)->postJson(route('threads.notes.send-now', [$thread, $first]), ['send_key' => (string) Str::uuid()]);

    $sendNow()->assertOk()->assertJsonPath('status', 'sent');

    expect(ThreadNote::query()->where('thread_id', $thread->id)->orderBy('number')->get()->pluck('state')->all())->toBe([NoteState::Sent, NoteState::Ready]);

    $sendNow()->assertStatus(409)->assertJsonPath('error', 'nothing_to_send');
});
