<?php

use App\Enums\NoteState;
use App\Enums\ThreadSandboxState;
use App\Events\ThreadDiffUpdated;
use App\Events\ThreadEventBroadcast;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadNote;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;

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
