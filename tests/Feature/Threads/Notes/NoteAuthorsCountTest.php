<?php

use App\Enums\NoteState;
use App\Http\Resources\ThreadRecapData;
use App\Models\Thread;
use App\Models\ThreadNote;
use App\Models\User;
use App\Services\Push\PushRecipients;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/NoteTestHelpers.php';

/**
 * Jonas pins a note, Priya pins hers and sends both as one request.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function priyaSendsJonasNote(): array
{
    [$thread, $priya, $jonas] = notesWorldWithRunner();
    postNote($thread, $jonas, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    postNote($thread, $priya, notePayload('Use the helper.', 22))->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    return [$thread->refresh(), $priya, $jonas];
}

it('names a teammate whose note was sent in Requested by', function () {
    [$thread, $priya, $jonas] = priyaSendsJonasNote();

    $requesters = app(ThreadRequesters::class)->since($thread);

    expect($requesters->pluck('name')->all())->toBe(['Priya Nair', 'Jonas Lund'])
        ->and($requesters->last()['user']->is($jonas))->toBeTrue();
});

it('counts a note author in the co-owner gate', function () {
    [$thread, $priya, $jonas] = priyaSendsJonasNote();

    $requesters = app(ThreadRequesters::class)->everyoneWhoAskedIn($thread);

    expect($requesters->pluck('user.id')->filter()->sort()->values()->all())->toBe(collect([$priya->id, $jonas->id])->sort()->values()->all())
        ->and($requesters->first(fn (array $requester): bool => $requester['user']?->is($jonas) === true))->not->toBeNull();
});

it('names nobody extra when one person wrote and sent every note', function () {
    [$thread, $priya] = notesWorldWithRunner();
    postNote($thread, $priya)->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    expect(app(ThreadRequesters::class)->since($thread)->pluck('name')->all())->toBe(['Priya Nair'])
        ->and(app(ThreadRequesters::class)->everyoneWhoAskedIn($thread)->pluck('user.id')->filter()->values()->all())->toBe([$priya->id]);
});

it('sends the turn-finished push to each note author once', function () {
    [$thread, $priya, $jonas] = priyaSendsJonasNote();
    $run = ThreadTurns::activeTurn($thread);

    $recipients = app(PushRecipients::class)->forTurn($run);

    expect(array_map(fn ($user): int => $user->id, $recipients))->toBe([$priya->id, $jonas->id]);
});

it('leaves the turn-finished push alone when one person wrote and sent every note', function () {
    [$thread, $priya] = notesWorldWithRunner();
    postNote($thread, $priya)->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    $recipients = app(PushRecipients::class)->forTurn(ThreadTurns::activeTurn($thread));

    expect(array_map(fn ($user): int => $user->id, $recipients))->toBe([$priya->id]);
});

it("lists a teammate's open note in the recap", function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Welcome');
    recapSeen($thread, $priya);
    postNote($thread, $jonas, notePayload('Rename this.', 40, ['const x = 1;'], 'resources/js/board/DealCard.tsx'))->assertCreated();

    $recap = ThreadRecapData::for(recapFresh($thread), $priya, recapRuns($thread));
    $items = collect($recap['items'])->where('kind', 'note')->values();

    expect($items)->toHaveCount(1)
        ->and($items[0]['text'])->toBe('left a note on DealCard.tsx: “Rename this.”')
        ->and($items[0]['person']['name'])->toBe('Jonas Lund')
        ->and($items[0]['person']['id'])->toBe($jonas->id);
});

it('leaves out the viewer\'s own notes and sent notes', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Welcome');
    recapSeen($thread, $priya);
    postNote($thread, $priya, notePayload('Mine.', 10, ['let a;']))->assertCreated();
    postNote($thread, $jonas, notePayload('Sent one.', 20, ['let b;']))->assertCreated();
    ThreadNote::query()->where('body', 'Sent one.')->update(['state' => NoteState::Sent]);

    $recap = ThreadRecapData::for(recapFresh($thread), $priya, recapRuns($thread));

    expect(collect($recap['items'] ?? [])->where('kind', 'note')->all())->toBe([]);
});

it('reads no notes for a recap of a thread without notes', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Welcome');
    recapSeen($thread, $priya);
    recapComment($thread, $jonas, 'After she looked');
    $runs = recapRuns($thread);
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    ThreadRecapData::for(recapFresh($thread), $priya, $runs);

    expect(collect($statements)->filter(fn (string $sql): bool => str_contains($sql, 'thread_notes'))->all())->toBe([]);
});
