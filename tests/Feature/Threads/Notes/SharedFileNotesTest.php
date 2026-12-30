<?php

use App\Enums\NoteState;
use App\Http\Resources\ThreadMessagesData;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\ThreadNote;
use App\Models\ThreadTurnMessage;
use App\Services\SharedFiles\SharedFileIds;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/NoteTestHelpers.php';

it('pins a note to an element of a shared file, reads it back and sends it with a code note as one request', function () {
    [$thread, $priya, $file] = sharedFileNotesWorld();
    $anchor = [
        'artifactId' => $file->public_id,
        'fileName' => 'board.html',
        'version' => 1,
        'yakId' => 'y1abc',
        'selector' => MERIDIAN_HEADING_PATH,
        'tag' => 'h3',
        'text' => 'Meridian Clinics',
    ];

    postNote($thread, $priya, sharedFileNotePayload($file, ['anchor' => ['yakId' => 'y1abc']]))->assertCreated();
    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();

    // Claude's own file has no element with this id, so the id is not kept for Claude.
    expect($note->surface->value)->toBe('shared_file')
        ->and($note->state)->toBe(NoteState::Ready)
        ->and($note->anchor)->toBe($anchor + ['elementPath' => MERIDIAN_HEADING_PATH, 'claudeYakId' => null]);

    $this->getJson(route('threads.notes.index', $thread))
        ->assertOk()
        ->assertJsonPath('notes.0.surface', 'shared_file')
        ->assertJsonPath('notes.0.anchor', $anchor);

    postNote($thread, $priya, notePayload('Rename this.', 40, ['const x = 1;']))->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    $run = TaskRun::query()->where('thread_id', $thread->id)->sole();
    $prompt = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('uuid', $run->prompt_uuid)->sole();
    $card = collect(ThreadMessagesData::for($thread->refresh(), $priya))->first(fn (array $message): bool => ($message['noteSet'] ?? null) !== null)['noteSet']['notes'][0];

    expect($run->prompt)->toContain('1. Priya Nair, on shared file board.html (version 1) at the h3 element ' . MERIDIAN_HEADING_PATH . ' "Meridian Clinics": Make this card wider.')
        ->toContain('2. Priya Nair, on resources/js/board/DealCard.tsx line 40 "const x = 1;": Rename this.')
        ->and($prompt->text)->toContain('1. board.html, “Meridian Clinics”: Make this card wider.')
        ->toContain('2. resources/js/board/DealCard.tsx, line 40: Rename this.')
        ->and($prompt->note_set['notes'][0]['surface'])->toBe('shared_file')
        ->and($card)->toMatchArray([
            'number' => 1,
            'surface' => 'shared_file',
            'path' => 'board.html',
            'side' => 'file',
            'startLine' => 0,
            'endLine' => 0,
            'artifactId' => $file->public_id,
            'version' => 1,
            'where' => 'board.html · “Meridian Clinics”',
            'quote' => 'Meridian Clinics',
            'body' => 'Make this card wider.',
        ]);
});

it('refuses a note on anything but an element of an HTML file that this thread shared', function () {
    [$thread, $priya] = notesWorld();
    [$other] = notesWorld();
    $share = fn ($owner, string $name): Artifact => Artifact::factory()->shared($name)->create(['yak_task_id' => $owner->headTask()->id, 'public_id' => (string) str()->ulid()]);
    $file = $share($thread, 'board.html');

    $refused = [
        'unknown file' => [['anchor' => ['artifactId' => '01HZZZZZZZZZZZZZZZZZZZZZZZ']], 'anchor.artifactId'],
        'file of another thread' => [['anchor' => ['artifactId' => $share($other, 'other.html')->public_id]], 'anchor.artifactId'],
        'image' => [['anchor' => ['artifactId' => $share($thread, 'chart.png')->public_id]], 'anchor.artifactId'],
        'version above the current one' => [['anchor' => ['version' => 2]], 'anchor.version'],
        'version zero' => [['anchor' => ['version' => 0]], 'anchor.version'],
        'forged tag' => [['anchor' => ['tag' => 'div onclick=x']], 'anchor.tag'],
        'forged yak id' => [['anchor' => ['yakId' => 'a b']], 'anchor.yakId'],
        'huge selector' => [['anchor' => ['selector' => str_repeat('a', 1025)]], 'anchor.selector'],
        'huge text' => [['anchor' => ['text' => str_repeat('a', 201)]], 'anchor.text'],
        'unknown surface' => [['surface' => 'terminal'], 'surface'],
    ];

    foreach ($refused as $case => [$overrides, $errorKey]) {
        $response = postNote($thread, $priya, sharedFileNotePayload($file, $overrides));

        expect($response->status())->toBe(422, $case)->and($response->json('errors'))->toHaveKey($errorKey);
    }

    expect(ThreadNote::query()->count())->toBe(0);

    postNote($thread, $priya, sharedFileNotePayload($file))->assertCreated();
});

it('keeps the data-yak-id for Claude when its own file has it', function () {
    [$thread, $priya] = notesWorld();
    Storage::fake('artifacts');
    Storage::disk('artifacts')->put('shared/board.html', '<html><body><h1 data-yak-id="page-title">Deal board</h1></body></html>');
    $file = Artifact::factory()->shared('board.html')->create(['yak_task_id' => $thread->headTask()->id, 'public_id' => (string) str()->ulid()]);

    postNote($thread, $priya, sharedFileNotePayload($file, ['anchor' => ['yakId' => 'page-title']]))->assertCreated();

    expect(ThreadNote::query()->sole()->anchor['claudeYakId'])->toBe('page-title');
});

it('never reads a file over the byte cap whole, not to refresh a note on it and not to pin one', function () {
    [$thread, $priya, $file] = sharedFileNotesWorld();
    postNote($thread, $priya, sharedFileNotePayload($file))->assertCreated();
    $reads = recordArtifactReads();

    $second = collectSharedHtml($thread->refresh(), '<html><body><h3>Meridian Clinics</h3><!--' . str_repeat(' ', SharedFileIds::MAX_BYTES) . '--></body></html>');

    expect($second->currentVersion())->toBe(2)
        ->and(ThreadNote::query()->sole()->anchor['version'])->toBe(1);

    postNote($thread->refresh(), $priya, sharedFileNotePayload($second, ['anchor' => ['yakId' => 'ymeridian']]))->assertCreated();

    expect($reads->getArrayCopy())->not->toContain($second->disk_path)
        ->and($reads->getArrayCopy())->not->toContain($second->versionPath(2))
        ->and(ThreadNote::query()->where('number', 2)->sole()->anchor['claudeYakId'])->toBeNull();
});
