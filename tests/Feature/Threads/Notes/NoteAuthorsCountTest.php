<?php

use App\Enums\NoteState;
use App\Http\Resources\ThreadRecapData;
use App\Models\Artifact;
use App\Models\ThreadNote;
use App\Services\Push\PushRecipients;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/NoteTestHelpers.php';

it('counts everyone whose note was sent as a requester and a push recipient, once each', function (bool $jonasPins) {
    [$thread, $priya, $jonas] = notesWorldWithRunner();

    if ($jonasPins) {
        postNote($thread, $jonas, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    }

    postNote($thread, $priya)->assertCreated();
    sendNotes($thread, $priya)->assertOk();
    $thread->refresh();
    $people = $jonasPins ? [$priya, $jonas] : [$priya];
    $ids = array_map(fn ($person): int => $person->id, $people);

    $requesters = app(ThreadRequesters::class);

    expect($requesters->since($thread)->pluck('name')->all())->toBe(array_map(fn ($person): string => $person->name, $people))
        ->and($requesters->since($thread)->last()['user']->is(end($people)))->toBeTrue()
        ->and($requesters->everyoneWhoAskedIn($thread)->pluck('user.id')->filter()->sort()->values()->all())->toBe(collect($ids)->sort()->values()->all())
        ->and(array_map(fn ($person): int => $person->id, app(PushRecipients::class)->forTurn(ThreadTurns::activeTurn($thread))))->toBe($ids);
})->with(['a teammate pinned one of the notes' => true, 'one person wrote and sent every note' => false]);

it('lists only the open notes of other people in the recap', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $jonas, 'Welcome');
    recapSeen($thread, $priya);
    recapComment($thread, $jonas, 'After she looked');
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    ThreadRecapData::for(recapFresh($thread), $priya, recapRuns($thread));

    expect(collect($statements)->filter(fn (string $sql): bool => str_contains($sql, 'thread_notes'))->all())->toBe([]);

    $file = Artifact::factory()->shared('board.html')->create(['yak_task_id' => $thread->headTask()->id, 'public_id' => (string) str()->ulid()]);
    postNote($thread, $priya, notePayload('Mine.', 10, ['let a;']))->assertCreated();
    postNote($thread, $jonas, notePayload('Sent one.', 20, ['let b;']))->assertCreated();
    ThreadNote::query()->where('body', 'Sent one.')->update(['state' => NoteState::Sent]);
    postNote($thread, $jonas, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    postNote($thread, $jonas, sharedFileNotePayload($file, ['body' => 'Wider please.']))->assertCreated();

    $items = collect(ThreadRecapData::for(recapFresh($thread), $priya, recapRuns($thread))['items'])->where('kind', 'note')->sortBy('sequence')->values();

    expect($items->pluck('text')->all())->toBe(['left a note on DealCard.tsx: “Rename this.”', 'left a note on board.html: “Wider please.”'])
        ->and($items[0]['person']['name'])->toBe('Jonas Lund')
        ->and($items[0]['person']['id'])->toBe($jonas->id);
});
