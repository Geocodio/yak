<?php

use App\Http\Resources\ThreadMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/NoteTestHelpers.php';

/**
 * The message rows that carry a note set.
 *
 * @return list<array<string, mixed>>
 */
function noteSetMessages(Thread $thread, User $viewer): array
{
    return array_values(array_filter(ThreadMessagesData::for($thread->refresh(), $viewer), fn (array $message): bool => ($message['noteSet'] ?? null) !== null));
}

it('shows a sent note set as a card on its message', function () {
    [$thread, $priya] = notesWorldWithRunner();
    postNote($thread, $priya)->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    $messages = noteSetMessages($thread, $priya);

    expect($messages)->toHaveCount(1)
        ->and($messages[0]['noteSet']['notes'])->toHaveCount(1)
        ->and($messages[0]['noteSet']['notes'][0])->toMatchArray([
            'number' => 1,
            'surface' => 'code',
            'path' => 'resources/js/board/DealCard.tsx',
            'side' => 'new',
            'startLine' => 22,
            'endLine' => 24,
            'where' => 'DealCard.tsx, lines 22 to 24',
            'quote' => "toLocaleDateString('en-US', {",
            'body' => 'Use the shared formatDate helper here.',
            'author' => null,
        ])
        ->and($messages[0]['text'])->toStartWith('Notes for Claude');
});

it('shows a waiting note set as a card on its queued message', function () {
    [$thread, $priya] = notesWorldWithRunner();
    app(ThreadTurns::class)->start($thread->headTask(), 'Rename the helper', $priya, null);
    postNote($thread, $priya)->assertCreated();
    sendNotes($thread, $priya)->assertOk()->assertJsonPath('status', 'queued');

    $messages = noteSetMessages($thread, $priya);

    expect($messages)->toHaveCount(1)
        ->and($messages[0]['mode'])->toBe('queue')
        ->and($messages[0]['noteSet']['notes'][0]['where'])->toBe('DealCard.tsx, lines 22 to 24')
        ->and(PendingSteeringMessage::query()->whereNotNull('note_set')->count())->toBe(1);
});

it('carries null on every message that is not a note set', function () {
    [$thread, $priya] = notesWorldWithRunner();
    app(ThreadTurns::class)->start($thread->headTask(), 'Rename the helper', $priya, null);

    $messages = ThreadMessagesData::for($thread->refresh(), $priya);

    expect($messages)->not->toBeEmpty()
        ->and(collect($messages)->every(fn (array $message): bool => array_key_exists('noteSet', $message) && $message['noteSet'] === null))->toBeTrue();
});

it('builds the messages in the same number of queries with one or five note sets', function () {
    [$thread, $priya, $jonas] = notesWorldWithRunner();
    app(ThreadTurns::class)->start($thread->headTask(), 'Rename the helper', $priya, null);
    postNote($thread, $jonas)->assertCreated();
    sendNotes($thread, $priya)->assertOk();
    $thread->refresh();
    [, $one] = countingQueries(fn (): array => ThreadMessagesData::for($thread, $priya));

    foreach (range(1, 4) as $round) {
        postNote($thread, $round % 2 === 0 ? $jonas : $priya, notePayload("Round {$round}", $round * 30, ['x']))->assertCreated();
        sendNotes($thread, $priya)->assertOk();
    }

    $thread->refresh();
    [$messages, $five] = countingQueries(fn (): array => ThreadMessagesData::for($thread, $priya));

    expect(array_filter($messages, fn (array $message): bool => ($message['noteSet'] ?? null) !== null))->toHaveCount(5)
        ->and($five)->toBe($one);
});

it('names no author on the card in a thread without shared work', function () {
    [$thread, $priya] = notesWorldWithRunner();
    postNote($thread, $priya)->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    expect($thread->refresh()->hasSharedWork())->toBeFalse()
        ->and(noteSetMessages($thread, $priya)[0]['noteSet']['notes'][0]['author'])->toBeNull();
});

it('names each note author on the card once the thread has shared work', function () {
    [$thread, $priya, $jonas] = notesWorldWithRunner();
    postNote($thread, $priya)->assertCreated();
    postNote($thread, $jonas, notePayload('Jonas says so', 50, ['y']))->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    $notes = noteSetMessages($thread, $priya)[0]['noteSet']['notes'];

    expect($notes[0]['author']['name'])->toBe('Priya Nair')->and($notes[0]['author']['colour'])->toBe(1)
        ->and($notes[1]['author']['name'])->toBe('Jonas Lund')->and($notes[1]['author']['colour'])->toBe(2);
});
