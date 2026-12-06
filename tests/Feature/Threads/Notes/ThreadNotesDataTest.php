<?php

use App\Http\Resources\ThreadNotesData;
use App\Models\ThreadNote;
use Illuminate\Support\Str;

require_once __DIR__ . '/NoteTestHelpers.php';

it('answers an empty list with no query for a thread without notes', function () {
    [$thread, $priya] = notesWorld();

    $thread->refresh();
    [$data, $queries] = countingQueries(fn (): array => ThreadNotesData::for($thread, $priya));

    expect($data)->toBe(['notes' => [], 'waitingSendKeys' => []])
        ->and($queries)->toBe(0);
});

it('reads notes in a fixed number of queries', function () {
    [$thread, $priya] = notesWorld();
    postNote($thread, $priya)->assertCreated();
    $thread->refresh();
    [, $one] = countingQueries(fn (): array => ThreadNotesData::for($thread, $priya));

    for ($index = 0; $index < 39; $index++) {
        postNote($thread, $priya)->assertCreated();
    }

    ThreadNote::query()->where('thread_id', $thread->id)->where('number', 2)->update(['state' => 'sent', 'send_key' => (string) Str::uuid()]);
    $thread->refresh();
    [$data, $many] = countingQueries(fn (): array => ThreadNotesData::for($thread, $priya));

    expect($data['notes'])->toHaveCount(40)
        ->and($many)->toBeLessThanOrEqual(3)
        ->and($many)->toBeGreaterThanOrEqual($one);
});

it('returns the newest 200 notes in ascending order', function () {
    [$thread, $priya] = notesWorld();
    ThreadNote::factory()->count(205)->sequence(fn ($sequence) => ['number' => $sequence->index + 1])->create(['thread_id' => $thread->id, 'author_user_id' => $priya->id]);
    $thread->forceFill(['last_note_number' => 205])->save();

    $numbers = collect(ThreadNotesData::for($thread->refresh(), $priya)['notes'])->pluck('number');

    expect($numbers)->toHaveCount(200)->and($numbers->first())->toBe(6)->and($numbers->last())->toBe(205);
});

it('names no author in a thread without shared work', function () {
    [$thread, $priya, $jonas] = notesWorld();
    postNote($thread, $priya)->assertCreated();

    expect(ThreadNotesData::for($thread->refresh(), $priya)['notes'][0]['author'])->toBeNull();

    postNote($thread, $jonas)->assertCreated();

    $notes = ThreadNotesData::for($thread->refresh(), $priya)['notes'];

    expect($notes[0]['author']['name'])->toBe('Priya Nair')
        ->and($notes[1]['author']['name'])->toBe('Jonas Lund')
        ->and($notes[1]['isMine'])->toBeFalse()
        ->and($notes[0]['isMine'])->toBeTrue();
});

it('does not leak the stored hash and gives the anchor lines', function () {
    [$thread, $priya] = notesWorld();
    postNote($thread, $priya)->assertCreated();

    $note = ThreadNotesData::for($thread->refresh(), $priya)['notes'][0];

    expect($note['anchor'])->toHaveKeys(['repo', 'path', 'side', 'startLine', 'endLine', 'lines'])->not->toHaveKey('linesHash')
        ->and($note['sendKey'])->toBeNull()
        ->and($note['createdAt'])->toBeString();
});

it('reads the same number of queries for one and for many notes with several people', function () {
    [$thread, $priya, $jonas] = notesWorld();
    postNote($thread, $jonas)->assertCreated();
    $thread->refresh();
    [, $one] = countingQueries(fn (): array => ThreadNotesData::for($thread, $priya));

    for ($index = 0; $index < 20; $index++) {
        postNote($thread, $index % 2 === 0 ? $priya : $jonas)->assertCreated();
    }

    $thread->refresh();
    [$data, $many] = countingQueries(fn (): array => ThreadNotesData::for($thread, $priya));

    expect($data['notes'])->toHaveCount(21)->and($many)->toBe($one);
});
