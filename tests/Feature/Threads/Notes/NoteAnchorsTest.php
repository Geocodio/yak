<?php

use App\Enums\NoteState;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\ThreadDiffUpdated;
use App\Events\ThreadEventBroadcast;
use App\Jobs\CollectSharedFileJob;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadNote;
use App\Services\SharedFiles\SharedFileIds;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Notes\NoteAnchors;
use App\Services\Threads\ThreadArtifacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/NoteTestHelpers.php';

/**
 * A thread on acme/widgets with a running (fake) sandbox whose notes count is past zero.
 *
 * @return array{0: Thread, 1: FakeSandboxManager}
 */
function capturedNotesWorld(): array
{
    [$thread] = threadWithTask();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/widgets', 'last_note_number' => 9])->save();
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);

    return [$thread->refresh(), $sandboxes];
}

/**
 * A code note on `alpha();` and `beta();`, lines 22 and 23.
 */
function pairNote(Thread $thread, int $number, NoteState $state = NoteState::Ready, string $side = 'new'): ThreadNote
{
    $lines = ['alpha();', 'beta();'];

    return ThreadNote::factory()->create(['thread_id' => $thread->id, 'number' => $number, 'state' => $state, 'anchor' => [
        'repo' => 'acme/widgets', 'path' => $side === 'old' ? 'src/old.ts' : 'src/pair.ts', 'side' => $side, 'startLine' => 22, 'endLine' => 23, 'linesHash' => sha1(implode("\n", $lines)), 'lines' => $lines,
    ]]);
}

function captureNotes(Thread $thread, FakeSandboxManager $sandboxes, string|Throwable $source): void
{
    $sandboxes->queueExecResult($source instanceof Throwable ? $source : Process::result(strlen($source) . "\n" . base64_encode($source) . "\n-\n"));
    ThreadDiffUpdated::dispatch($thread, ThreadDiff::query()->where('thread_id', $thread->id)->first() ?? ThreadDiff::factory()->create(['thread_id' => $thread->id]));
}

function sourceWithPairAt(int $line): string
{
    return str_repeat("filler\n", $line - 1) . "alpha();\nbeta();\n";
}

it('moves open and sent notes with their lines after a capture and tells open pages once', function () {
    [$thread, $sandboxes] = capturedNotesWorld();
    $notes = [pairNote($thread, 1), pairNote($thread, 2, NoteState::Sent), pairNote($thread, 3, side: 'old')];
    Event::fake([ThreadEventBroadcast::class]);

    captureNotes($thread, $sandboxes, sourceWithPairAt(25));
    captureNotes($thread, $sandboxes, sourceWithPairAt(25));

    [$ready, $sent, $oldSide] = array_map(fn (ThreadNote $note): ThreadNote => $note->refresh(), $notes);

    expect($ready->state)->toBe(NoteState::Ready)
        ->and($ready->anchor['startLine'])->toBe(25)
        ->and($ready->anchor['endLine'])->toBe(26)
        ->and($ready->anchor['lines'])->toBe(['alpha();', 'beta();'])
        ->and($sent->anchor['startLine'])->toBe(25)
        ->and($oldSide->anchor['startLine'])->toBe(22)
        ->and($oldSide->state)->toBe(NoteState::Ready)
        // Lines of the old side are not in the sandbox, so its file is not read.
        ->and(json_encode($sandboxes->calls))->toContain('pair.ts')->not->toContain('old.ts');
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'notes.changed');
    expect(Event::dispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'notes.changed'))->toHaveCount(1);
});

it('outdates only a ready note when the lines are gone and leaves it in place', function () {
    [$thread, $sandboxes] = capturedNotesWorld();
    $notes = [pairNote($thread, 1), pairNote($thread, 2, NoteState::Sent), pairNote($thread, 3, NoteState::Done)];

    captureNotes($thread, $sandboxes, "nothing here\n");

    expect(array_map(fn (ThreadNote $note): NoteState => $note->refresh()->state, $notes))->toBe([NoteState::Outdated, NoteState::Sent, NoteState::Done])
        ->and($notes[0]->anchor['startLine'])->toBe(22)
        ->and($notes[0]->anchor['lines'])->toBe(['alpha();', 'beta();']);
});

it('leaves a note alone when its file cannot be read', function (string|Throwable $source) {
    [$thread, $sandboxes] = capturedNotesWorld();
    $note = pairNote($thread, 1);

    captureNotes($thread, $sandboxes, $source);

    expect($note->refresh()->state)->toBe(NoteState::Ready)->and($note->anchor['startLine'])->toBe(22);
})->with([
    'the sandbox fails' => [fn () => new RuntimeException('The sandbox is gone.')],
    'a binary file' => ["a\0b"],
]);

it('leaves a note alone when the thread works in another repository now', function () {
    [$thread, $sandboxes] = capturedNotesWorld();
    $note = pairNote($thread, 1);
    $thread->forceFill(['repo' => 'acme/gadgets'])->save();

    captureNotes($thread, $sandboxes, sourceWithPairAt(30));

    expect($note->refresh()->anchor['startLine'])->toBe(22)->and($sandboxes->calls)->toBe([]);
});

it('keeps a note sent while its file is read', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/widgets', 'last_note_number' => 1])->save();
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);
    $note = pairNote($thread, 1);
    sendJustBeforeTheNextNoteWrite($thread, $priya);

    captureNotes($thread->refresh(), $sandboxes, "nothing here\n");

    expect($note->refresh()->state)->toBe(NoteState::Sent);
});

it('runs no notes query after a capture or a collection in a thread that never had a note', function () {
    [$thread] = threadWithTask();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    app(NoteAnchors::class)->refresh($thread->refresh());
    app(NoteAnchors::class)->refreshSharedFiles($thread);

    expect(collect($statements)->filter(fn (string $sql): bool => str_contains($sql, 'thread_notes'))->all())->toBe([]);
});

/**
 * A shared-file note on the card of one company of the deal board fixture.
 */
function cardNote(Artifact $file, int $threadId, int $number, string $company, NoteState $state = NoteState::Ready): ThreadNote
{
    return ThreadNote::factory()->create(['thread_id' => $threadId, 'number' => $number, 'state' => $state, 'surface' => 'shared_file', 'anchor' => [
        'artifactId' => $file->public_id, 'fileName' => 'board.html', 'version' => 1, 'yakId' => null, 'selector' => 'h3', 'tag' => 'h3', 'text' => $company, 'elementPath' => null, 'claudeYakId' => null,
    ]]);
}

function dealBoardHtml(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html'));
}

it('moves a ready note to the new version, outdates one whose element is gone and leaves a sent one', function () {
    [$thread, , $file] = sharedFileNotesWorld();
    $thread->forceFill(['last_note_number' => 3])->save();
    $notes = [cardNote($file, $thread->id, 1, 'Meridian Clinics'), cardNote($file, $thread->id, 2, 'Harbor Supply'), cardNote($file, $thread->id, 3, 'Harbor Supply', NoteState::Sent)];
    $rewritten = preg_replace('#<article class="card"><h3>Harbor Supply</h3>.*?</article>#', '', dealBoardHtml());
    $rewritten = str_replace('<article class="card"><h3>Meridian Clinics</h3>', '<article class="card"><h3>Lakeside Foods</h3><p>New</p></article><article class="card"><h3>Meridian Clinics</h3>', (string) $rewritten);

    $second = collectSharedHtml($thread, $rewritten);

    [$moved, $gone, $sent] = array_map(fn (ThreadNote $note): ThreadNote => $note->refresh(), $notes);
    preg_match('/<h3[^>]*data-yak-id="([^"]+)"[^>]*>Meridian Clinics/', (string) Storage::disk('artifacts')->get($second->versionPath(2)), $kept);

    expect($second->currentVersion())->toBe(2)
        ->and($moved->state)->toBe(NoteState::Ready)
        ->and($moved->anchor['version'])->toBe(2)
        ->and($moved->anchor['yakId'])->toBe($kept[1])
        ->and($gone->state)->toBe(NoteState::Outdated)
        ->and($gone->anchor['version'])->toBe(1)
        ->and($sent->state)->toBe(NoteState::Sent)
        ->and($sent->anchor['version'])->toBe(1);
});

it('refreshes notes after a mid-turn collection', function () {
    [$thread, , $file] = sharedFileNotesWorld();
    $thread->forceFill(['last_note_number' => 1])->save();
    $note = cardNote($file, $thread->id, 1, 'Harbor Supply');
    $run = TaskRun::factory()->create(['yak_task_id' => $thread->headTask()->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    $changed = str_replace('Harbor Supply', 'Harbor Goods', dealBoardHtml());
    app(SandboxManager::class)->queueExecResult(Process::result(strlen($changed) . "\n/tmp/yak-pull.test"));
    app(SandboxManager::class)->queueExecResult(Process::result(base64_encode($changed)));

    (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->handle(app(ThreadArtifacts::class));

    expect($file->refresh()->currentVersion())->toBe(2)->and($note->refresh()->state)->toBe(NoteState::Outdated);
});

it('leaves a ready note on its version, without reading the new copy, when the new version is over the id caps', function () {
    [$thread, , $file] = sharedFileNotesWorld();
    $thread->forceFill(['last_note_number' => 1])->save();
    $note = cardNote($file, $thread->id, 1, 'Meridian Clinics');
    $reads = recordArtifactReads();
    $tooManyTags = str_replace('</body>', str_repeat('<i>x</i>', SharedFileIds::MAX_TAGS) . '</body>', dealBoardHtml());

    $second = collectSharedHtml($thread, $tooManyTags);

    expect($reads->getArrayCopy())->not->toContain($second->versionPath(2))
        ->and($second->currentVersion())->toBe(2)
        ->and(Storage::disk('artifacts')->get($second->versionPath(2)))->toBe($tooManyTags)
        ->and($note->refresh()->state)->toBe(NoteState::Ready)
        ->and($note->anchor['version'])->toBe(1);
});
