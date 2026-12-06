<?php

use App\Enums\NoteSurface;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadNote;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Feature/Threads/Notes/NoteTestHelpers.php';
require_once __DIR__ . '/../Support/App/AppEmbedHelpers.php';

const NOTES_TRAY = '[data-testid="notes-tray"]';

/**
 * The patch of one changed file: lines 22 to 24 are new, the lines around them are context.
 */
function notesDiffPatch(): string
{
    return implode("\n", [
        '@@ -20,5 +20,8 @@',
        ' const first = 1;',
        ' const second = 2;',
        "+const stamp = toLocaleDateString('en-US', {",
        "+  month: 'short',",
        '+});',
        ' const third = 3;',
        ' const fourth = 4;',
        ' const fifth = 5;',
        '',
    ]);
}

/**
 * Priya's team thread with one finished turn and one changed file, built through the product's own entry points.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function notesBrowserWorld(): array
{
    // The turn helpers push runner lines through the in-memory broker the feature suite binds.
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    app()->singleton(SandboxManager::class, FakeSandboxManager::class);

    [$thread, $priya, $jonas] = recapWorld();
    $diff = ThreadDiff::factory()->for($thread)->create(['files_count' => 1, 'additions' => 3, 'deletions' => 0]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'resources/js/board/DealCard.tsx', 'additions' => 3, 'deletions' => 0, 'patch' => notesDiffPatch()]);

    return [$thread->refresh(), $priya, $jonas];
}

function notesPage(Thread $thread, User $user, string $theme = 'light', int $width = 1300): mixed
{
    test()->actingAs($user);
    $pending = visit(route('threads.show', $thread));

    return ($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize($width, 900);
}

it('shows the tray with the count and places of ready notes and sends them', function () {
    [$thread, $priya] = notesBrowserWorld();
    postNote($thread, $priya, notePayload('Use the shared formatDate helper here.'))->assertCreated();
    $runsBefore = TaskRun::query()->where('thread_id', $thread->id)->count();

    $page = notesPage($thread, $priya)->click('[data-testid="thread-dock-toggle-files"]');

    $page->assertSeeIn(NOTES_TRAY, '1 note for Claude')
        ->assertSeeIn(NOTES_TRAY, 'on DealCard.tsx')
        ->click('[data-testid="notes-tray-send"]')
        ->wait(1)
        ->assertPresent(NOTES_TRAY . '[data-tray-state="working"]')
        ->assertSeeIn(NOTES_TRAY, 'Claude is working on 1 note');

    expect(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe($runsBefore + 1);
});

it('says the notes wait in the queue while Claude works', function () {
    [$thread, $priya] = notesBrowserWorld();
    recapAsk($thread, $priya, 'Also check the footer.');
    startRecapTurn($thread, TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail());
    postNote($thread, $priya, notePayload('First note.', 22))->assertCreated();
    postNote($thread, $priya, notePayload('Second note.', 40, ['const x = 1;']))->assertCreated();

    $page = notesPage($thread, $priya)->click('[data-testid="thread-dock-toggle-files"]');

    $page->assertSeeIn(NOTES_TRAY, '2 notes for Claude')
        ->click('[data-testid="notes-tray-send"]')
        ->wait(1)
        ->assertPresent(NOTES_TRAY . '[data-tray-state="waiting"]')
        ->assertSeeIn(NOTES_TRAY, '2 notes wait in the queue');
});

it('shows no tray in a thread without notes and makes no notes request until the dock opens', function () {
    [$thread, $priya] = notesBrowserWorld();
    $requests = "performance.getEntriesByType('resource').filter((entry) => entry.name.includes('/notes')).length";

    $page = notesPage($thread, $priya)->wait(1);

    $page->assertScript($requests, 0)
        ->click('[data-testid="thread-dock-toggle-files"]')
        ->wait(1)
        ->assertScript($requests, 1)
        ->assertMissing(NOTES_TRAY);

    expect(ThreadNote::query()->where('thread_id', $thread->id)->count())->toBe(0);
});

/**
 * A changed file of the thread with its own patch.
 */
function notesDiffFile(Thread $thread, string $path, string $patch): void
{
    $diff = $thread->diff()->firstOrFail();
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => $path, 'additions' => 1, 'deletions' => 1, 'patch' => $patch]);
}

/** Selects the lines `from` to `to` on one side of the diff, with a click and a shift click. */
function selectDiffLines(mixed $page, string $side, int $from, int $to): mixed
{
    $page->click("[data-testid=\"diff-line-{$side}-{$from}\"]");

    return $to === $from ? $page : $page->withKeyDown('Shift', fn () => $page->click("[data-testid=\"diff-line-{$side}-{$to}\"]"));
}

it('adds a note to a range of a diff', function () {
    [$thread, $priya] = notesBrowserWorld();

    $page = notesPage($thread, $priya)->click('[data-testid="thread-dock-toggle-files"]')->wait(1);
    selectDiffLines($page, 'new', 22, 24)
        ->click('[data-testid="note-add-button"]')
        ->assertSeeIn('[data-testid="note-editor"]', 'New note · lines 22 to 24')
        ->type('[data-testid="note-editor-body"]', 'Use the shared formatDate helper here.')
        ->click('[data-testid="note-editor-save"]')
        ->wait(1)
        ->assertMissing('[data-testid="note-editor"]')
        ->click('[data-testid="note-pin"]')
        ->assertSeeIn('[data-testid="note-pin-bubble"]', 'Note 1 · lines 22 to 24')
        ->assertSeeIn('[data-testid="note-pin-bubble"]', 'Use the shared formatDate helper here.');

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();
    expect($note->anchor)->toMatchArray(['repo' => 'acme/widgets', 'path' => 'resources/js/board/DealCard.tsx', 'side' => 'new', 'startLine' => 22, 'endLine' => 24])
        ->and($note->anchor['lines'])->toBe(["const stamp = toLocaleDateString('en-US', {", "  month: 'short',", '});'])
        ->and($note->author_user_id)->toBe($priya->id);
});

it('adds a note to a removed line on the old side', function () {
    [$thread, $priya] = notesBrowserWorld();
    notesDiffFile($thread, 'app/Format.php', implode("\n", ['@@ -10,3 +10,3 @@', ' keep();', '-oldCall();', '+newCall();', ' keep();', '']));

    $page = notesPage($thread, $priya)->click('[data-testid="thread-dock-toggle-files"]')->wait(1);
    selectDiffLines($page, 'old', 11, 11)
        ->click('[data-testid="note-add-button"]')
        ->type('[data-testid="note-editor-body"]', 'Why was this removed?')
        ->click('[data-testid="note-editor-save"]')
        ->wait(1);

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();
    expect($note->anchor)->toMatchArray(['path' => 'app/Format.php', 'side' => 'old', 'startLine' => 11, 'endLine' => 11])
        ->and($note->anchor['lines'])->toBe(['oldCall();']);
});

it('cancels a draft without storing anything', function () {
    [$thread, $priya] = notesBrowserWorld();

    $page = notesPage($thread, $priya)->click('[data-testid="thread-dock-toggle-files"]')->wait(1);
    selectDiffLines($page, 'new', 22, 22)
        ->click('[data-testid="note-add-button"]')
        ->type('[data-testid="note-editor-body"]', 'Never mind.')
        ->keys('[data-testid="note-editor-body"]', 'Escape')
        ->assertMissing('[data-testid="note-editor"]')
        ->assertMissing('[data-testid="note-add-button"]');

    expect(ThreadNote::query()->count())->toBe(0);
});

it('offers no selection on a context repository diff', function () {
    [$thread, $priya] = notesBrowserWorld();
    $thread->repositories()->create(['repo' => 'acme/docs', 'role' => 'context', 'sandbox_path' => '/home/yak/extras/docs']);
    $diff = $thread->diff()->firstOrFail();
    $docs = $diff->repositories()->create(['repo' => 'acme/docs', 'role' => 'context', 'base_sha' => 'a', 'head_sha' => 'b', 'files_count' => 1, 'additions' => 3, 'is_throwaway' => true]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'guide.md', 'thread_diff_repository_id' => $docs->id, 'patch' => notesDiffPatch()]);

    notesPage($thread, $priya)->click('[data-testid="thread-dock-toggle-files"]')
        ->click('[data-testid="changes-tab-acme/docs"]')
        ->wait(1)
        ->assertPresent('[data-testid="changes-diff-viewer"]')
        ->assertMissing('[data-testid^="diff-line-"]');
});

it('offers no selection on a closed thread', function () {
    [$thread, $priya] = notesBrowserWorld();
    $thread->forceFill(['status' => 'closed'])->save();

    notesPage($thread, $priya)->click('[data-testid="thread-dock-toggle-files"]')
        ->wait(1)
        ->assertPresent('[data-testid="changes-diff-viewer"]')
        ->assertMissing('[data-testid^="diff-line-"]');
});

it('shows each pin outcome when Claude is done', function () {
    [$thread, $priya] = notesBrowserWorld();
    postNote($thread, $priya, notePayload('Use the shared helper.', 22, ["const stamp = toLocaleDateString('en-US', {", "  month: 'short',", '});']))->assertCreated();
    postNote($thread, $priya, notePayload('Rename this.', 25, ['const third = 3;']))->assertCreated();

    $page = notesPage($thread, $priya)->click('[data-testid="thread-dock-toggle-files"]')->wait(1);
    $page->click('[data-testid="notes-tray-send"]')->wait(1);

    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    startRecapTurn($thread, $run);
    expect(reportNote($thread, ['note' => 1, 'outcome' => 'done', 'summary' => 'Used the helper.'])->isError)->toBeFalse();
    expect(reportNote($thread, ['note' => 2, 'outcome' => 'not_done', 'summary' => 'The name is public API.'])->isError)->toBeFalse();
    pushRecapLine($thread, resultEvent('Done.'));
    pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'completed']);
    $this->travel((int) config('yak.threads.turn_grace_seconds') + 1)->seconds();
    app(ThreadDriver::class)->tick();
    expect($run->refresh()->turn_state)->toBe(TurnState::Completed);

    $page->wait(8)
        ->assertPresent(NOTES_TRAY . '[data-tray-state="done"]')
        ->assertSeeIn(NOTES_TRAY, '2 notes done')
        ->assertPresent('[data-testid="note-pin"][data-note-number="1"][data-note-state="done"]')
        ->assertPresent('[data-testid="note-pin"][data-note-number="2"][data-note-state="done"]')
        ->click('[data-testid="note-pin"][data-note-number="1"]')
        ->assertSeeIn('[data-testid="note-pin-bubble"]', 'Done by Claude')
        ->assertSeeIn('[data-testid="note-pin-bubble"]', 'Used the helper.')
        ->click('[data-testid="note-pin"][data-note-number="2"]')
        ->assertSeeIn('[data-testid="note-pin-bubble"]', 'Not done by Claude')
        ->assertSeeIn('[data-testid="note-pin-bubble"]', 'The name is public API.');
});

/**
 * A private thread with a running sandbox whose one file, `a.txt`, holds five lines.
 *
 * @return array{0: Thread, 1: FakeSandboxManager}
 */
function notesSourceWorld(): array
{
    $owner = User::factory()->create();
    test()->actingAs($owner);
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);
    $thread = Thread::factory()->private($owner)->create(['sandbox_state' => ThreadSandboxState::Running, 'repo' => 'acme/widgets']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets']);
    $bytes = "one\ntwo\nthree\nfour\nfive\n";
    $sandboxes->queueExecResult(Process::result("f\t3\ta.txt\0"));
    foreach ([1, 2] as $_) {
        $sandboxes->queueExecResult(Process::result(strlen($bytes) . "\n" . base64_encode($bytes) . "\n-\n"));
    }

    return [$thread, $sandboxes];
}

function openSourceFile(Thread $thread): mixed
{
    return visit(route('threads.show', $thread))
        ->resize(1300, 900)
        ->click('[data-testid="thread-dock-toggle-files"]')
        ->click('[data-testid="files-tree-item"]')
        ->wait(1);
}

it('adds a note to a range of a source file', function () {
    [$thread] = notesSourceWorld();

    $page = openSourceFile($thread);
    $page->click('[data-testid="file-editor"] .cm-content')
        ->keys('[data-testid="file-editor"] .cm-content', ['ControlOrMeta+Home', 'ArrowDown', 'ArrowDown', 'Shift+ArrowDown', 'Shift+ArrowDown', 'Shift+End'])
        ->click('[data-testid="note-add-button"]')
        ->assertSeeIn('[data-testid="note-editor"]', 'New note · lines 3 to 5')
        ->type('[data-testid="note-editor-body"]', 'Make these a list.')
        ->click('[data-testid="note-editor-save"]')
        ->wait(1)
        ->assertPresent('[data-testid="note-pin"][data-note-number="1"][data-note-line="3"]');

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();
    expect($note->anchor)->toMatchArray(['repo' => 'acme/widgets', 'path' => 'a.txt', 'side' => 'file', 'startLine' => 3, 'endLine' => 5])
        ->and($note->anchor['lines'])->toBe(['three', 'four', 'five']);
});

it('shows a note made on the diff in the editor too', function () {
    [$thread] = notesSourceWorld();
    test()->actingAs($thread->owner)->postJson(route('threads.notes.store', $thread), notePayload('From the diff.', 4, ['four'], 'a.txt'))->assertCreated();

    openSourceFile($thread)
        ->assertPresent('[data-testid="note-pin"][data-note-number="1"][data-note-line="4"]')
        ->assertPresent('[data-testid="note-range"]');
});

it('moves the gutter pin with the line when the person types above it', function () {
    [$thread] = notesSourceWorld();
    test()->actingAs($thread->owner)->postJson(route('threads.notes.store', $thread), notePayload('Stays with its line.', 3, ['three'], 'a.txt'))->assertCreated();

    openSourceFile($thread)
        ->assertPresent('[data-testid="note-pin"][data-note-line="3"]')
        ->click('[data-testid="file-editor"] .cm-content')
        ->keys('[data-testid="file-editor"] .cm-content', ['ControlOrMeta+Home', 'Enter', 'Enter'])
        ->assertPresent('[data-testid="note-pin"][data-note-line="5"]')
        ->assertMissing('[data-testid="note-pin"][data-note-line="3"]');
});

/**
 * Priya pins two notes and sends them; Claude starts on them. The sandbox holds the file the first note points at.
 *
 * @return array{0: Thread, 1: User, 2: TaskRun}
 */
function sentNotesWorld(): array
{
    [$thread, $priya] = notesBrowserWorld();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running])->save();
    postNote($thread, $priya, notePayload('Use the shared helper.', 22, ['line 22', 'line 23', 'line 24']))->assertCreated();
    postNote($thread, $priya, notePayload('Rename this.', 25, ['line 25']))->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    // The turn start has used the sandbox; what is queued now is what the Files view reads.
    $bytes = implode("\n", array_map(fn (int $line): string => "line {$line}", range(1, 30))) . "\n";
    app(ThreadSandbox::class)->shouldReceive('markSessionOpen', 'markSessionClosed')->byDefault();
    // The tree and the file are read at the same moment, so the sandbox answers by what is asked, not in turn.
    app()->instance(SandboxManager::class, new class($bytes) extends FakeSandboxManager
    {
        public function __construct(private readonly string $bytes) {}

        public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
        {
            $script = (string) ($command[2] ?? '');

            if (str_contains($script, 'find ')) {
                return Process::result("f\t3\ta.txt\0");
            }

            return str_contains($script, 'base64') ? Process::result(strlen($this->bytes) . "\n" . base64_encode($this->bytes) . "\n-\n") : Process::result();
        }

        public function state(Thread $thread): ThreadSandboxState
        {
            return ThreadSandboxState::Running;
        }
    });

    return [$thread, $priya, TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail()];
}

it('lists the sent notes in the conversation and jumps to a pin', function () {
    [$thread, $priya] = sentNotesWorld();

    notesPage($thread, $priya)->wait(1)
        ->assertPresent('[data-testid="note-set-card"]')
        ->assertSeeIn('[data-testid="note-set-card"]', '2 notes for Claude')
        ->assertSeeIn('[data-testid="note-set-card"]', 'DealCard.tsx, lines 22 to 24')
        ->assertSeeIn('[data-testid="note-set-card"]', 'Use the shared helper.')
        ->click('[data-testid="note-set-row"][data-note-number="1"] [data-testid="note-set-show-pin"]')
        ->wait(2)
        ->assertPresent('[data-testid="files-panel"]')
        ->assertPresent('[data-testid="note-pin"][data-note-number="1"][data-note-line="22"]');
});

it('marks a row done when Claude reported it', function () {
    [$thread, $priya, $run] = sentNotesWorld();
    startRecapTurn($thread, $run);
    expect(reportNote($thread, ['note' => 1, 'outcome' => 'done', 'summary' => 'Used the helper.'])->isError)->toBeFalse();
    expect(reportNote($thread, ['note' => 2, 'outcome' => 'not_done', 'summary' => 'The name is public API.'])->isError)->toBeFalse();
    pushRecapLine($thread, resultEvent('Done.'));
    pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'completed']);
    $this->travel((int) config('yak.threads.turn_grace_seconds') + 1)->seconds();
    app(ThreadDriver::class)->tick();

    notesPage($thread, $priya)->wait(1)
        ->assertPresent('[data-testid="note-set-row"][data-note-number="1"] [data-testid="note-mini"][data-done="true"]')
        ->assertPresent('[data-testid="note-set-row"][data-note-number="2"] [data-testid="note-mini"][data-done="true"]')
        ->assertSeeIn('[data-testid="note-set-row"][data-note-number="2"]', 'Not done: The name is public API.');
});

it('reads well at phone width in the embed', function () {
    [$thread, $priya] = notesWorldWithRunner();
    [, $headers] = phoneWithHeaders(['user_id' => $priya->id]);
    app(ThreadNotes::class)->add($thread, $priya, 'Use the shared helper.', NoteSurface::Code, notePayload()['anchor']);
    app(ThreadNotes::class)->add($thread, $priya, 'Rename this.', NoteSurface::Code, notePayload('x', 40, ['const x = 1;'])['anchor']);
    app(ThreadNotes::class)->send($thread, $priya, (string) Str::uuid());

    visitEmbedThread($thread, $headers, 375, 800)
        ->assertPresent('[data-testid="note-set-card"]')
        ->assertSeeIn('[data-testid="note-set-card"]', '2 notes for Claude')
        ->assertMissing('[data-testid="note-set-show-pin"]')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertNoJavaScriptErrors();
});

/**
 * The first note is `author`'s; Priya sends the set, Claude reports it done and the turn ends.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function settledNotesWorld(bool $isFromTeammate): array
{
    [$thread, $priya, $jonas] = notesBrowserWorld();
    $author = $isFromTeammate ? $jonas : $priya;
    postNote($thread, $author, notePayload('Use the shared helper.', 22, ["const stamp = toLocaleDateString('en-US', {", "  month: 'short',", '});']))->assertCreated();
    sendNotes($thread, $priya)->assertOk();

    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    startRecapTurn($thread, $run);
    expect(reportNote($thread, ['note' => 1, 'outcome' => 'done', 'summary' => 'Used the helper.'])->isError)->toBeFalse();
    pushRecapLine($thread, resultEvent('Done.'));
    pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'completed']);
    test()->travel((int) config('yak.threads.turn_grace_seconds') + 1)->seconds();
    app(ThreadDriver::class)->tick();

    return [$thread->refresh(), $priya, $jonas];
}

it('alone, notes are numbered and neutral', function () {
    [$thread, $priya] = settledNotesWorld(isFromTeammate: false);

    $page = notesPage($thread, $priya)->click('[data-testid="thread-dock-toggle-files"]')->wait(2);
    $page->assertPresent('[data-testid="note-pin"][data-note-number="1"]')
        ->assertPresent('[data-testid="note-mark"]')
        ->assertAttribute('[data-testid="note-mark"]', 'title', 'from note 1')
        ->assertMissing('[data-testid="note-pin"][data-person-colour]')
        ->assertMissing('[data-testid="note-mark"][data-person-colour]')
        ->assertMissing('[data-testid="note-mini"][data-person-colour]')
        ->assertMissing('[data-testid="note-set-card"] [data-person-colour]')
        ->click('[data-testid="note-pin"][data-note-number="1"]')
        ->assertSeeIn('[data-testid="note-pin-bubble"]', 'Note 1 · lines 22 to 24')
        ->assertDontSeeIn('[data-testid="note-pin-bubble"]', 'Priya')
        ->assertDontSeeIn('[data-testid="note-set-card"]', 'Priya')
        ->assertDontSee('asked by');

    expect($thread->participants()->count())->toBe(1);
});

it('with a teammate, a note shows its author\'s name and colour', function () {
    [$thread, $priya] = settledNotesWorld(isFromTeammate: true);

    $page = notesPage($thread, $priya)->click('[data-testid="thread-dock-toggle-files"]')->wait(2);
    $page->assertPresent('[data-testid="note-pin"][data-note-number="1"][data-person-colour]')
        ->assertAttribute('[data-testid="note-mark"]', 'title', 'asked by Jonas')
        ->assertPresent('[data-testid="note-mark"][data-person-colour]')
        ->click('[data-testid="note-pin"][data-note-number="1"]')
        ->assertSeeIn('[data-testid="note-pin-bubble"]', 'Jonas')
        ->assertPresent('[data-testid="note-set-card"] [data-person-colour]');
});
