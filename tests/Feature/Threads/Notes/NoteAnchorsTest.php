<?php

use App\Enums\NoteState;
use App\Enums\ThreadSandboxState;
use App\Events\ThreadDiffUpdated;
use App\Events\ThreadEventBroadcast;
use App\Jobs\CollectSharedFileJob;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadNote;
use App\Models\User;
use App\Services\SharedFiles\SharedFileIds;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadArtifacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/NoteTestHelpers.php';

/**
 * A thread with a running (fake) sandbox and one ready note on lines 22 and 23 of a file.
 *
 * @return array{0: Thread, 1: User, 2: FakeSandboxManager}
 */
function anchoredWorld(): array
{
    [$thread, $priya] = notesWorld();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/widgets'])->save();
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);
    postNote($thread, $priya, notePayload('Use the helper.', 22, ['alpha();', 'beta();']))->assertCreated();

    return [$thread->refresh(), $priya, $sandboxes];
}

function queueSource(FakeSandboxManager $sandboxes, string $source): void
{
    $sandboxes->queueExecResult(Process::result(strlen($source) . "\n" . base64_encode($source) . "\n-\n"));
}

/**
 * The lines of a source file with `alpha();` and `beta();` starting at the given line.
 */
function sourceWithPairAt(int $line): string
{
    $lines = array_map(fn (int $number): string => "filler {$number}", range(1, 60));
    $lines[$line - 1] = 'alpha();';
    $lines[$line] = 'beta();';

    return implode("\n", $lines) . "\n";
}

function captureHappened(Thread $thread): void
{
    ThreadDiffUpdated::dispatch($thread, ThreadDiff::query()->where('thread_id', $thread->id)->first() ?? ThreadDiff::factory()->create(['thread_id' => $thread->id]));
}

it('moves a ready note with its lines after a capture', function () {
    [$thread, , $sandboxes] = anchoredWorld();
    queueSource($sandboxes, sourceWithPairAt(25));

    captureHappened($thread);

    $note = ThreadNote::query()->sole();

    expect($note->state)->toBe(NoteState::Ready)->and($note->anchor['startLine'])->toBe(25)->and($note->anchor['endLine'])->toBe(26)
        ->and($note->anchor['lines'])->toBe(['alpha();', 'beta();']);
});

it('marks a ready note outdated when its lines are gone', function () {
    [$thread, , $sandboxes] = anchoredWorld();
    queueSource($sandboxes, "nothing here\n");

    captureHappened($thread);

    $note = ThreadNote::query()->sole();

    expect($note->state)->toBe(NoteState::Outdated)->and($note->anchor['startLine'])->toBe(22)->and($note->anchor['lines'])->toBe(['alpha();', 'beta();']);
});

it('never marks a sent or done note outdated', function () {
    [$thread, $priya, $sandboxes] = anchoredWorld();
    ThreadNote::query()->update(['state' => NoteState::Sent]);
    postNote($thread, $priya, notePayload('Second.', 40, ['gamma();']))->assertCreated();
    ThreadNote::query()->where('number', 2)->update(['state' => NoteState::Done]);
    queueSource($sandboxes, "nothing here\n");

    captureHappened($thread);

    expect(ThreadNote::query()->orderBy('number')->pluck('state')->all())->toBe([NoteState::Sent, NoteState::Done])
        ->and(ThreadNote::query()->where('number', 1)->sole()->anchor['startLine'])->toBe(22);
});

it('moves a sent note with its lines', function () {
    [$thread, , $sandboxes] = anchoredWorld();
    ThreadNote::query()->update(['state' => NoteState::Sent]);
    queueSource($sandboxes, sourceWithPairAt(30));

    captureHappened($thread);

    expect(ThreadNote::query()->sole()->anchor['startLine'])->toBe(30);
});

it('leaves notes alone when the sandbox cannot be read', function () {
    [$thread, , $sandboxes] = anchoredWorld();
    $sandboxes->queueExecResult(new RuntimeException('The sandbox is gone.'));

    captureHappened($thread);

    $note = ThreadNote::query()->sole();

    expect($note->state)->toBe(NoteState::Ready)->and($note->anchor['startLine'])->toBe(22);
});

it('leaves notes on a binary file and notes on the old side alone', function () {
    [$thread, $priya, $sandboxes] = anchoredWorld();
    postNote($thread, $priya, notePayload('Old side.', 5, ['gone();'], 'src/old.ts', 'acme/widgets', 'old'))->assertCreated();
    queueSource($sandboxes, "a\0b");

    captureHappened($thread);

    expect(ThreadNote::query()->orderBy('number')->pluck('state')->all())->toBe([NoteState::Ready, NoteState::Ready]);
});

it('leaves a note alone when the thread works in another repository now', function () {
    [$thread, , $sandboxes] = anchoredWorld();
    $thread->forceFill(['repo' => 'acme/gadgets'])->save();
    queueSource($sandboxes, sourceWithPairAt(30));

    captureHappened($thread);

    expect(ThreadNote::query()->sole()->anchor['startLine'])->toBe(22)->and($sandboxes->calls)->toBe([]);
});

it('runs no notes query after a capture in a thread without notes', function () {
    [$thread] = notesWorld();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running])->save();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    captureHappened($thread);

    expect(collect($statements)->filter(fn (string $sql): bool => str_contains($sql, 'thread_notes'))->all())->toBe([]);
});

it('tells open pages once when notes moved and not when nothing changed', function () {
    [$thread, , $sandboxes] = anchoredWorld();
    Event::fake([ThreadEventBroadcast::class]);
    queueSource($sandboxes, sourceWithPairAt(25));

    captureHappened($thread);
    queueSource($sandboxes, sourceWithPairAt(25));
    captureHappened($thread);

    Event::assertDispatchedTimes(ThreadEventBroadcast::class, 3);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $broadcast): bool => $broadcast->type === 'notes.changed');
});

it('keeps a note sent while its file is read', function () {
    [$thread, $priya] = notesWorldWithRunner();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/widgets'])->save();
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);
    postNote($thread, $priya, notePayload('Use the helper.', 22, ['alpha();', 'beta();']))->assertCreated();
    queueSource($sandboxes, "nothing here\n");
    sendJustBeforeTheNextNoteWrite($thread, $priya);

    captureHappened($thread->refresh());

    expect(ThreadNote::query()->sole()->state->value)->toBe(NoteState::Sent->value);
});

/**
 * The id Yak gave the first element of this tag whose text starts with the text, in the first kept version.
 */
function keptIdOf(Artifact $file, string $tag, string $text): string
{
    $html = Storage::disk('artifacts')->get($file->versionPath(1));

    preg_match('/<' . $tag . '[^>]*data-yak-id="([^"]+)"[^>]*>' . preg_quote($text, '/') . '/', (string) $html, $match);

    return $match[1] ?? throw new LogicException("No {$tag} with {$text} in the kept version.");
}

function dealBoardHtml(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html'));
}

it('moves a ready note to the new version and outdates a note whose element is gone', function () {
    [$thread, $priya, $file] = sharedFileNotesWorld();
    $meridian = sharedFileNotePayload($file, ['anchor' => ['yakId' => keptIdOf($file, 'h3', 'Meridian Clinics'), 'selector' => 'h3', 'tag' => 'h3', 'text' => 'Meridian Clinics']]);
    $harbor = sharedFileNotePayload($file, ['anchor' => ['yakId' => keptIdOf($file, 'h3', 'Harbor Supply'), 'selector' => 'h3', 'tag' => 'h3', 'text' => 'Harbor Supply']]);
    postNote($thread, $priya, $meridian)->assertCreated();
    postNote($thread->refresh(), $priya, $harbor)->assertCreated();

    $rewritten = preg_replace('#<article class="card"><h3>Harbor Supply</h3>.*?</article>#', '', dealBoardHtml());
    $rewritten = str_replace('<article class="card"><h3>Meridian Clinics</h3>', '<article class="card"><h3>Lakeside Foods</h3><p>New</p></article><article class="card"><h3>Meridian Clinics</h3>', (string) $rewritten);
    $second = collectSharedHtml($thread->refresh(), $rewritten);

    $notes = ThreadNote::query()->where('thread_id', $thread->id)->orderBy('number')->get();

    expect($second->currentVersion())->toBe(2)
        ->and($notes[0]->state)->toBe(NoteState::Ready)
        ->and($notes[0]->anchor['version'])->toBe(2)
        ->and($notes[0]->anchor['yakId'])->toBe(keptIdOf($second, 'h3', 'Meridian Clinics'))
        ->and($notes[1]->state)->toBe(NoteState::Outdated)
        ->and($notes[1]->anchor['version'])->toBe(1);
});

it('leaves a sent note where it was', function () {
    [$thread, $priya, $file] = sharedFileNotesWorld();
    postNote($thread, $priya, sharedFileNotePayload($file, ['anchor' => ['tag' => 'h3', 'selector' => 'h3', 'text' => 'Meridian Clinics']]))->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    collectSharedHtml($thread->refresh(), str_replace('Meridian Clinics', 'Meridian Health', dealBoardHtml()));

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();

    expect($note->state)->toBe(NoteState::Sent)->and($note->anchor['version'])->toBe(1);
});

it('runs no notes query in a thread that never had a note', function () {
    [$thread, , $file] = sharedFileNotesWorld();
    expect($thread->last_note_number)->toBe(0);

    DB::flushQueryLog();
    DB::enableQueryLog();
    collectSharedHtml($thread, str_replace('Harbor Supply', 'Harbor Goods', dealBoardHtml()));
    $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'thread_notes'));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(0)->and($file->refresh()->currentVersion())->toBe(2);
});

it('refreshes after a mid-turn collection', function () {
    [$thread, $priya] = recapWorld();
    Storage::fake('artifacts');
    $file = collectSharedHtml($thread, dealBoardHtml());
    $run = startRecapTurn($thread, recapAsk($thread->refresh(), $priya, 'Tidy the board'));
    postNote($thread->refresh(), $priya, sharedFileNotePayload($file, ['anchor' => ['tag' => 'h3', 'selector' => 'h3', 'text' => 'Harbor Supply']]))->assertCreated();

    $changed = str_replace('Harbor Supply', 'Harbor Goods', dealBoardHtml());
    app(SandboxManager::class)->queueExecResult(Process::result(strlen($changed) . "\n/tmp/yak-pull.test"));
    app(SandboxManager::class)->queueExecResult(Process::result(base64_encode($changed)));
    (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->handle(app(ThreadArtifacts::class));

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();

    expect($file->refresh()->currentVersion())->toBe(2)
        ->and($note->state)->toBe(NoteState::Outdated);
});

it('leaves ready notes on their version when the new version is over the id caps', function () {
    [$thread, $priya, $file] = sharedFileNotesWorld();
    postNote($thread, $priya, sharedFileNotePayload($file, ['anchor' => ['tag' => 'h3', 'selector' => 'h3', 'text' => 'Meridian Clinics']]))->assertCreated();

    $tooManyTags = str_replace('</body>', str_repeat('<i>x</i>', SharedFileIds::MAX_TAGS) . '</body>', dealBoardHtml());
    $started = microtime(true);
    $second = collectSharedHtml($thread->refresh(), $tooManyTags);

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();

    expect(microtime(true) - $started)->toBeLessThan(5.0)
        ->and($second->currentVersion())->toBe(2)
        ->and($note->state)->toBe(NoteState::Ready)
        ->and($note->anchor['version'])->toBe(1);
});

it('leaves ready notes on their version, without parsing the new copy, when the bounded id pass refused it', function () {
    [$thread, $priya, $file] = sharedFileNotesWorld();
    postNote($thread, $priya, sharedFileNotePayload($file, ['anchor' => ['tag' => 'h3', 'selector' => 'h3', 'text' => 'Meridian Clinics']]))->assertCreated();
    $reads = recordArtifactReads();
    $heavy = str_replace('</body>', str_repeat('<div ' . implode(' ', array_map(fn (int $i): string => "a{$i}=1", range(1, 150))) . '>x</div>', 12000) . '</body>', dealBoardHtml());

    $second = collectSharedHtml($thread->refresh(), $heavy);

    $readsDuringCollection = $reads->getArrayCopy();
    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();

    expect($readsDuringCollection)->not->toContain($second->versionPath(2))
        ->and($second->currentVersion())->toBe(2)
        ->and(Storage::disk('artifacts')->get($second->versionPath(2)))->toBe($heavy)
        ->and($note->state)->toBe(NoteState::Ready)
        ->and($note->anchor['version'])->toBe(1);
});

it('reads neither copy of a new version over the byte cap when it refreshes notes', function () {
    [$thread, $priya, $file] = sharedFileNotesWorld();
    postNote($thread, $priya, sharedFileNotePayload($file, ['anchor' => ['tag' => 'h3', 'selector' => 'h3', 'text' => 'Meridian Clinics']]))->assertCreated();
    $reads = recordArtifactReads();

    $second = collectSharedHtml($thread->refresh(), str_replace('</body>', '<!--' . str_repeat(' ', SharedFileIds::MAX_BYTES) . '--></body>', dealBoardHtml()));

    expect($second->currentVersion())->toBe(2)
        ->and($reads->getArrayCopy())->not->toContain($second->versionPath(2))
        ->and($reads->getArrayCopy())->not->toContain($second->disk_path)
        ->and(ThreadNote::query()->where('thread_id', $thread->id)->sole()->anchor['version'])->toBe(1);
});

it('leaves ready notes on their version, without parsing the new copy, when its written copy would parse into a larger tree, with little memory to spare', function () {
    [$thread, $priya, $file] = sharedFileNotesWorld();
    postNote($thread, $priya, sharedFileNotePayload($file, ['anchor' => ['tag' => 'h3', 'selector' => 'h3', 'text' => 'Meridian Clinics']]))->assertCreated();
    $reads = recordArtifactReads();
    $block = '<form><math><mtext></form><form><mglyph><style></math><p>' . implode('', array_map(fn (int $i): string => "<b a={$i}>", range(1, 100))) . str_repeat('<p>x', 5000) . '</style></mglyph></form></mtext></math></form>';
    $growing = str_replace('</body>', $block . '</body>', dealBoardHtml());
    $limit = ini_get('memory_limit');
    ini_set('memory_limit', (string) (memory_get_usage(true) + 96 * 1024 * 1024));

    try {
        $second = collectSharedHtml($thread->refresh(), $growing);
    } finally {
        ini_set('memory_limit', $limit);
    }

    $readsDuringCollection = $reads->getArrayCopy();
    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();

    expect($readsDuringCollection)->not->toContain($second->versionPath(2))
        ->and($second->currentVersion())->toBe(2)
        ->and(Storage::disk('artifacts')->get($second->versionPath(2)))->toBe($growing)
        ->and($note->state)->toBe(NoteState::Ready)
        ->and($note->anchor['version'])->toBe(1);
});
