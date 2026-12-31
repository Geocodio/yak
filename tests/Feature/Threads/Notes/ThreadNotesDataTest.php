<?php

use App\Http\Resources\ThreadNotesData;
use App\Models\ThreadNote;

require_once __DIR__ . '/NoteTestHelpers.php';

it('answers an empty list with no query for a thread without notes', function () {
    [$thread, $priya] = notesWorld();
    $thread->refresh();

    [$data, $queries] = countingQueries(fn (): array => ThreadNotesData::for($thread, $priya));

    expect($data)->toBe(['notes' => [], 'waitingSendKeys' => []])
        ->and($queries)->toBe(0);
});

it('gives each note its anchor lines and names authors only once work is shared, in a fixed number of queries', function () {
    [$thread, $priya, $jonas] = notesWorld();
    postNote($thread, $priya)->assertCreated();

    $alone = ThreadNotesData::for($thread->refresh(), $priya)['notes'][0];

    expect($alone['author'])->toBeNull()
        ->and($alone['anchor'])->toHaveKeys(['repo', 'path', 'side', 'startLine', 'endLine', 'lines'])->not->toHaveKey('linesHash')
        ->and($alone['sendKey'])->toBeNull()
        ->and($alone['createdAt'])->toBeString();

    postNote($thread, $jonas)->assertCreated();
    ThreadNote::query()->where('number', 2)->update(['state' => 'sent', 'send_key' => '0e0a3c1e-2f57-4c8e-9a53-0c3d9b1f6a11']);
    $thread->refresh();
    [$data, $two] = countingQueries(fn (): array => ThreadNotesData::for($thread, $priya));

    expect(array_map(fn (array $note): ?string => $note['author']['name'] ?? null, $data['notes']))->toBe(['Priya Nair', 'Jonas Lund'])
        ->and(array_column($data['notes'], 'isMine'))->toBe([true, false]);

    postNote($thread, $priya)->assertCreated();
    postNote($thread, $jonas)->assertCreated();
    $thread->refresh();
    [$data, $four] = countingQueries(fn (): array => ThreadNotesData::for($thread, $priya));

    expect($data['notes'])->toHaveCount(4)->and($four)->toBe($two);
});

it('returns the newest 200 notes in ascending order', function () {
    [$thread, $priya] = notesWorld();
    $row = ThreadNote::factory()->make(['thread_id' => $thread->id, 'author_user_id' => $priya->id])->getAttributes();
    ThreadNote::query()->insert(array_map(fn (int $number): array => ['number' => $number, 'created_at' => now(), 'updated_at' => now()] + $row, range(1, 201)));
    $thread->forceFill(['last_note_number' => 201])->save();

    $numbers = array_column(ThreadNotesData::for($thread->refresh(), $priya)['notes'], 'number');

    expect($numbers)->toBe(range(2, 201));
});
