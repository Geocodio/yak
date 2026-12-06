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
