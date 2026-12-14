<?php

use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadNote;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;

require_once __DIR__ . '/../Feature/Threads/Notes/NoteTestHelpers.php';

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

/** Selects the lines `from` to `to` on one side of the diff, with a click and a shift click. */
function selectDiffLines(mixed $page, string $side, int $from, int $to): mixed
{
    $page->click("[data-testid=\"diff-line-{$side}-{$from}\"]");

    return $to === $from ? $page : $page->withKeyDown('Shift', fn () => $page->click("[data-testid=\"diff-line-{$side}-{$to}\"]"));
}

it('adds a note to a range of a diff, sends it, and finds it in the conversation with a jump to its pin', function () {
    [$thread, $priya] = notesBrowserWorld();
    test()->actingAs($priya);

    $page = visit(route('threads.show', $thread))->resize(1300, 900)->click('[data-testid="thread-dock-toggle-files"]');
    selectDiffLines($page, 'new', 22, 24)
        ->click('[data-testid="note-add-button"]')
        ->assertSeeIn('[data-testid="note-editor"]', 'New note · lines 22 to 24')
        ->type('[data-testid="note-editor-body"]', 'Use the shared formatDate helper here.')
        ->click('[data-testid="note-editor-save"]')
        ->assertMissing('[data-testid="note-editor"]')
        ->assertSeeIn('[data-testid="notes-tray"]', '1 note for Yak')
        ->click('[data-testid="notes-tray-send"]')
        ->assertSeeIn('[data-testid="note-set-card"]', '1 note for Yak')
        ->assertSeeIn('[data-testid="note-set-card"]', 'DealCard.tsx, lines 22 to 24')
        ->assertSeeIn('[data-testid="note-set-card"]', 'Use the shared formatDate helper here.');

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();
    expect($note->anchor)->toMatchArray(['repo' => 'acme/widgets', 'path' => 'resources/js/board/DealCard.tsx', 'side' => 'new', 'startLine' => 22, 'endLine' => 24])
        ->and($note->anchor['lines'])->toBe(["const stamp = toLocaleDateString('en-US', {", "  month: 'short',", '});'])
        ->and($note->author_user_id)->toBe($priya->id)
        ->and($note->send_key)->not->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $thread->id)->latest('id')->first())->not->toBeNull();

    $page->click('[data-testid="note-set-row"][data-note-number="1"] [data-testid="note-set-show-pin"]')
        ->assertPresent('[data-testid="files-panel"]')
        ->assertPresent('[data-testid="note-pin"][data-note-number="1"]')
        ->assertNoJavaScriptErrors();
});
