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
use Illuminate\Support\Str;

require_once __DIR__ . '/NoteTestHelpers.php';

it('adds ready notes numbered per thread, keeping the pinned lines byte for byte and trimming the body', function () {
    [$thread, $priya] = notesWorld();
    [$other] = notesWorld();
    $lines = ['    indented();', '', 'tail();  '];

    $id = postNote($thread, $priya, notePayload("  padded body \n", 5, $lines))->assertCreated()
        ->assertJsonPath('note.number', 1)->assertJsonPath('note.state', 'ready')->assertJsonPath('note.isMine', true)->assertJsonPath('note.body', 'padded body')
        ->json('note.id');
    postNote($thread, $priya)->assertCreated()->assertJsonPath('note.number', 2);
    postNote($other, $priya)->assertCreated()->assertJsonPath('note.number', 1);

    $note = ThreadNote::query()->findOrFail($id);

    expect($note->state)->toBe(NoteState::Ready)
        ->and($note->author_name)->toBe('Priya Nair')
        ->and($note->anchor['lines'])->toBe($lines)
        ->and($note->anchor['linesHash'])->toBe(sha1(implode("\n", $lines)))
        ->and($thread->refresh()->last_note_number)->toBe(2);

    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, ThreadNote::query()->where('thread_id', $thread->id)->where('number', 2)->value('id')]))->assertNoContent();
    postNote($thread, $priya)->assertCreated()->assertJsonPath('note.number', 3);
});

it('refuses another repository, a path outside it, a bad range, side or body, and a closed thread', function () {
    [$thread, $priya] = notesWorld();
    $mismatch = notePayload();
    $mismatch['anchor']['endLine'] = 40;
    $refused = [
        notePayload(repo: 'acme/other'),
        notePayload(path: '/etc/passwd'),
        notePayload(path: 'src/../../secrets.txt'),
        notePayload(lines: array_fill(0, 201, 'x')),
        notePayload(body: str_repeat('a', 2001)),
        notePayload(body: '   '),
        notePayload(side: 'middle'),
        $mismatch,
    ];

    foreach ($refused as $payload) {
        postNote($thread, $priya, $payload)->assertUnprocessable();
    }

    $thread->forceFill(['status' => 'closed'])->save();
    postNote($thread, $priya)->assertStatus(409)->assertJsonPath('message', 'This thread is closed.');

    expect(ThreadNote::query()->count())->toBe(0);
});

it('lets only the author change a ready note, and nobody a sent one or one of another thread', function () {
    [$thread, $priya, $jonas] = notesWorld();
    [$other, $otherPriya] = notesWorld();
    $id = postNote($thread, $priya)->json('note.id');
    $foreign = postNote($other, $otherPriya)->json('note.id');

    $this->actingAs($jonas)->patchJson(route('threads.notes.update', [$thread, $id]), ['body' => 'Mine now'])->assertForbidden()->assertJsonPath('message', 'Only the person who wrote a note can change it.');
    $this->actingAs($jonas)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertForbidden();
    $this->actingAs($priya)->patchJson(route('threads.notes.update', [$thread, $id]), ['body' => 'Better words'])->assertOk()->assertJsonPath('note.body', 'Better words');

    $this->actingAs($priya)->patchJson(route('threads.notes.update', [$thread, $foreign]), ['body' => 'Reach over'])->assertNotFound();
    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $foreign]))->assertNotFound();
    $this->actingAs($priya)->postJson(route('threads.notes.send-now', [$thread, $foreign]), ['send_key' => (string) Str::uuid()])->assertNotFound();

    $this->actingAs($otherPriya)->deleteJson(route('threads.notes.destroy', [$other, $foreign]))->assertNoContent();
    $this->actingAs($otherPriya)->postJson(route('threads.notes.restore', [$thread, $foreign]))->assertStatus(410);

    ThreadNote::query()->whereKey($id)->update(['state' => NoteState::Sent->value]);

    $this->actingAs($priya)->patchJson(route('threads.notes.update', [$thread, $id]), ['body' => 'Late'])->assertStatus(409)->assertJsonPath('message', 'This note was sent to Yak and can no longer change.');
    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertStatus(409);

    expect(ThreadNote::query()->sole()->body)->toBe('Better words');
});

it('lists the notes to anyone who can see the thread and hides every note route from everyone else', function () {
    [$thread, $priya, $jonas] = notesWorld();
    $id = postNote($thread, $priya)->json('note.id');

    $this->actingAs($jonas)->getJson(route('threads.notes.index', $thread))->assertOk()->assertJsonPath('notes.0.number', 1)->assertJsonPath('notes.0.isMine', false)->assertJsonPath('notes.0.canEdit', false);

    $thread->forceFill(['visibility' => 'private'])->save();
    $key = ['send_key' => (string) Str::uuid()];
    $this->actingAs($jonas);

    foreach ([
        ['get', 'index', [$thread], []],
        ['post', 'store', [$thread], notePayload()],
        ['post', 'send', [$thread], $key],
        ['post', 'send-now', [$thread, $id], $key],
        ['patch', 'update', [$thread, $id], ['body' => 'x']],
        ['delete', 'destroy', [$thread, $id], []],
        ['post', 'restore', [$thread, $id], []],
    ] as [$method, $name, $parameters, $data]) {
        $this->json($method, route("threads.notes.{$name}", $parameters), $data)->assertNotFound();
    }

    expect(ThreadNote::query()->sole()->state)->toBe(NoteState::Ready);
});

it('publishes notes.changed without storing it and starts no shared work for the starter', function () {
    Event::fake([ThreadEventBroadcast::class]);
    [$thread, $priya] = notesWorld();

    $id = postNote($thread, $priya)->json('note.id');

    expect($thread->refresh()->shared_work_started_at)->toBeNull()
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->count())->toBe(0)
        ->and(ThreadNote::query()->findOrFail($id)->event_sequence)->not->toBeNull();
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 1);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'notes.changed' && $broadcast->data === []);

    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertNoContent();
    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 2);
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

it('puts a removed note back as it was, for its author only and once', function () {
    [$thread, $priya, $jonas] = notesWorld();
    $note = postNote($thread, $priya)->json('note');
    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $note['id']]))->assertNoContent();

    $this->actingAs($jonas)->postJson(route('threads.notes.restore', [$thread, $note['id']]))->assertStatus(410);
    $this->travel(ThreadNotes::UNDO_SECONDS - 1)->seconds();
    $this->actingAs($priya)->postJson(route('threads.notes.restore', [$thread, $note['id']]))
        ->assertCreated()
        ->assertJsonPath('note.id', $note['id'])
        ->assertJsonPath('note.number', $note['number'])
        ->assertJsonPath('note.body', $note['body'])
        ->assertJsonPath('note.state', 'ready');
    $this->actingAs($priya)->postJson(route('threads.notes.restore', [$thread, $note['id']]))->assertStatus(410);
    postNote($thread, $priya)->assertCreated()->assertJsonPath('note.number', 2);
});

it('cannot put a note back after the undo time or in a thread closed meanwhile', function () {
    [$thread, $priya] = notesWorld();
    $late = postNote($thread, $priya)->json('note.id');
    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $late]))->assertNoContent();
    $this->travel(ThreadNotes::UNDO_SECONDS + 1)->seconds();

    $this->actingAs($priya)->postJson(route('threads.notes.restore', [$thread, $late]))->assertStatus(410)->assertJsonPath('message', ThreadNotes::UNDO_TOO_LATE_SENTENCE);

    $id = postNote($thread, $priya)->json('note.id');
    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertNoContent();
    $thread->forceFill(['status' => 'closed'])->save();

    $this->actingAs($priya)->postJson(route('threads.notes.restore', [$thread, $id]))->assertStatus(409)->assertJsonPath('message', 'This thread is closed.');
    expect(ThreadNote::query()->count())->toBe(0);
});

it('leaves a removed note out of a send that happens before Undo', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $first = postNote($thread, $priya)->json('note.id');
    postNote($thread, $priya, notePayload(body: 'Second note.'))->assertCreated();

    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $first]))->assertNoContent();
    sendNotes($thread, $priya)->assertOk();

    expect(ThreadNote::query()->pluck('body')->all())->toBe(['Second note.']);
});

it('pictures an app note again when it comes back without its picture', function () {
    Queue::fake([CaptureAppNoteScreenshotJob::class]);
    [$thread, $priya] = appNotesWorld();
    $id = postNote($thread, $priya, appNotePayload())->json('note.id');
    $this->actingAs($priya)->deleteJson(route('threads.notes.destroy', [$thread, $id]))->assertNoContent();

    $this->actingAs($priya)->postJson(route('threads.notes.restore', [$thread, $id]))->assertCreated();

    Queue::assertPushed(CaptureAppNoteScreenshotJob::class, 2);
});
