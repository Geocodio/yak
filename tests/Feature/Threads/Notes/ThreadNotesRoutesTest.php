<?php

use App\Enums\NoteState;
use App\Events\ThreadEventBroadcast;
use App\Jobs\CaptureAppNoteScreenshotJob;
use App\Models\ThreadEvent;
use App\Models\ThreadNote;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/NoteTestHelpers.php';

it('adds a ready note numbered from one per thread', function () {
    [$thread, $priya] = notesWorld();
    [$other] = notesWorld();

    postNote($thread, $priya)->assertCreated()->assertJsonPath('note.number', 1)->assertJsonPath('note.state', 'ready')->assertJsonPath('note.isMine', true);
    postNote($thread, $priya)->assertCreated()->assertJsonPath('note.number', 2);
    postNote($other, $priya)->assertCreated()->assertJsonPath('note.number', 1);

    $note = ThreadNote::query()->where('thread_id', $thread->id)->orderBy('number')->first();

    expect($note->state)->toBe(NoteState::Ready)
        ->and($note->author_name)->toBe('Priya Nair')
        ->and($note->anchor['linesHash'])->toBe(sha1(implode("\n", $note->anchor['lines'])))
        ->and($thread->refresh()->last_note_number)->toBe(2);
});

it("never reuses a removed note's number", function () {
    [$thread, $priya] = notesWorld();
    $id = postNote($thread, $priya)->json('note.id');

    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertNoContent();
    postNote($thread, $priya)->assertCreated()->assertJsonPath('note.number', 2);
});

it('refuses a note on another repository, a path outside the repository and a range over 200 lines', function () {
    [$thread, $priya] = notesWorld();

    postNote($thread, $priya, notePayload(repo: 'acme/other'))->assertUnprocessable();
    postNote($thread, $priya, notePayload(path: '/etc/passwd'))->assertUnprocessable();
    postNote($thread, $priya, notePayload(path: 'src/../../secrets.txt'))->assertUnprocessable();
    postNote($thread, $priya, notePayload(lines: array_fill(0, 201, 'x')))->assertUnprocessable();
    postNote($thread, $priya, notePayload(body: str_repeat('a', 2001)))->assertUnprocessable();
    postNote($thread, $priya, notePayload(side: 'middle'))->assertUnprocessable();

    $payload = notePayload();
    $payload['anchor']['endLine'] = 40;
    postNote($thread, $priya, $payload)->assertUnprocessable();

    expect(ThreadNote::query()->count())->toBe(0);
});

it('refuses a note on a closed thread', function () {
    [$thread, $priya] = notesWorld();
    $thread->forceFill(['status' => 'closed'])->save();

    postNote($thread, $priya)->assertStatus(409)->assertJsonPath('message', 'This thread is closed.');
});

it('lets only the author edit or remove a ready note', function () {
    [$thread, $priya, $jonas] = notesWorld();
    $id = postNote($thread, $priya)->json('note.id');

    $this->actingAs($jonas)->patchJson(route('threads.notes.update', [$thread, $id]), ['body' => 'Mine now'])->assertForbidden()->assertJsonPath('message', 'Only the person who wrote a note can change it.');
    $this->actingAs($jonas)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertForbidden();
    $this->actingAs($priya)->patchJson(route('threads.notes.update', [$thread, $id]), ['body' => 'Better words'])->assertOk()->assertJsonPath('note.body', 'Better words');

    ThreadNote::query()->whereKey($id)->update(['state' => NoteState::Sent->value]);

    $this->actingAs($priya)->patchJson(route('threads.notes.update', [$thread, $id]), ['body' => 'Late'])->assertStatus(409)->assertJsonPath('message', 'This note was sent to Yak and can no longer change.');
    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertStatus(409);
});

it("a second person's first note starts shared work", function () {
    Event::fake([ThreadEventBroadcast::class]);
    [$thread, , $jonas] = notesWorld();

    postNote($thread, $jonas)->assertCreated();

    expect($thread->refresh()->shared_work_started_at)->not->toBeNull()
        ->and(app(ThreadParticipants::class)->positionOf($thread, $jonas))->toBe(2);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'thread' && isset($broadcast->data['showKey']));
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 2);
});

it('does not start shared work when the starter adds a note', function () {
    [$thread, $priya] = notesWorld();

    postNote($thread, $priya)->assertCreated();

    expect($thread->refresh()->shared_work_started_at)->toBeNull()
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->count())->toBe(0);
});

it('publishes notes.changed without storing it', function () {
    Event::fake([ThreadEventBroadcast::class]);
    [$thread, $priya] = notesWorld();

    $id = postNote($thread, $priya)->json('note.id');

    expect(ThreadEvent::query()->where('type', 'notes.changed')->count())->toBe(0)
        ->and(ThreadNote::query()->findOrFail($id)->event_sequence)->not->toBeNull();
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 1);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'notes.changed' && $broadcast->data === []);

    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertNoContent();
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 2);
});

it('lists the notes to anyone who can see the thread and hides them from everyone else', function () {
    [$thread, $priya, $jonas] = notesWorld();
    postNote($thread, $priya)->assertCreated();

    $this->actingAs($jonas)->getJson(route('threads.notes.index', $thread))->assertOk()->assertJsonPath('notes.0.number', 1)->assertJsonPath('notes.0.isMine', false)->assertJsonPath('notes.0.canEdit', false);

    $thread->forceFill(['visibility' => 'private'])->save();

    $this->actingAs($jonas)->getJson(route('threads.notes.index', $thread))->assertNotFound();
    $this->actingAs($jonas)->postJson(route('threads.notes.store', $thread), notePayload())->assertNotFound();
});

it('cannot touch a note of another thread through this thread', function () {
    [$thread, $priya] = notesWorld();
    [$other, $otherPriya] = notesWorld();
    $id = postNote($other, $otherPriya)->json('note.id');

    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertNotFound();
    expect(ThreadNote::query()->whereKey($id)->exists())->toBeTrue();
});

it('keeps the indentation, blank lines and trailing spaces of the pinned lines byte for byte', function () {
    [$thread, $priya] = notesWorld();
    $lines = ['    indented();', '', 'tail();  '];

    postNote($thread, $priya, notePayload('Look at this.', 5, $lines))->assertCreated();

    expect(ThreadNote::query()->where('thread_id', $thread->id)->sole()->anchor['lines'])->toBe($lines);
});

it('trims the note body but not the pinned lines', function () {
    [$thread, $priya] = notesWorld();

    postNote($thread, $priya, notePayload("  padded body \n", 5, ['  x  ']))->assertCreated()->assertJsonPath('note.body', 'padded body');
    postNote($thread, $priya, notePayload('   ', 9, ['y']))->assertUnprocessable();
});

it('puts a removed note back as it was for its author, once, while the undo time lasts', function () {
    [$thread, $priya, $jonas] = notesWorld();
    $note = postNote($thread, $priya)->json('note');
    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $note['id']]))->assertNoContent();

    $this->actingAs($jonas)->postJson(route('threads.notes.restore', [$thread, $note['id']]))->assertStatus(410);
    $this->actingAs($priya)->postJson(route('threads.notes.restore', [$thread, $note['id']]))
        ->assertCreated()
        ->assertJsonPath('note.id', $note['id'])
        ->assertJsonPath('note.number', $note['number'])
        ->assertJsonPath('note.body', $note['body'])
        ->assertJsonPath('note.state', 'ready');
    $this->actingAs($priya)->postJson(route('threads.notes.restore', [$thread, $note['id']]))->assertStatus(410);
    postNote($thread, $priya)->assertCreated()->assertJsonPath('note.number', 2);
});

it('keeps a removed note out of a send that happens before Undo', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $first = postNote($thread, $priya)->json('note.id');
    postNote($thread, $priya, notePayload(body: 'Second note.'))->assertCreated();

    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $first]))->assertNoContent();
    sendNotes($thread, $priya)->assertOk();

    expect(ThreadNote::query()->pluck('body')->all())->toBe(['Second note.']);
});

it('cannot put a note back in a thread that was closed meanwhile', function () {
    [$thread, $priya] = notesWorld();
    $id = postNote($thread, $priya)->json('note.id');
    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertNoContent();

    $thread->forceFill(['status' => 'closed'])->save();

    $this->actingAs($priya)->postJson(route('threads.notes.restore', [$thread, $id]))->assertStatus(409)->assertJsonPath('message', 'This thread is closed.');
    expect(ThreadNote::query()->count())->toBe(0);
});

it('pictures an app note again when it comes back without its picture', function () {
    Queue::fake([CaptureAppNoteScreenshotJob::class]);
    [$thread, $priya] = appNotesWorld();
    $id = postNote($thread, $priya, appNotePayload())->json('note.id');
    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertNoContent();

    $this->actingAs($priya)->postJson(route('threads.notes.restore', [$thread, $id]))->assertCreated();

    Queue::assertPushed(CaptureAppNoteScreenshotJob::class, 2);
});

it('cannot put a note back once the undo time is over', function () {
    [$thread, $priya] = notesWorld();
    $id = postNote($thread, $priya)->json('note.id');
    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertNoContent();

    $this->travel(ThreadNotes::UNDO_SECONDS + 1)->seconds();

    $this->actingAs($priya)->postJson(route('threads.notes.restore', [$thread, $id]))->assertStatus(410)->assertJsonPath('message', ThreadNotes::UNDO_TOO_LATE_SENTENCE);
});
