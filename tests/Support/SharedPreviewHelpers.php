<?php

use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../Feature/Threads/Notes/NoteTestHelpers.php';

const SHARED_PREVIEW_FRAME = '[data-testid="output-frame"]';
const SHARED_PREVIEW_CARD = '.cards article:nth-of-type(2) h3';

/**
 * Priya's team thread with one finished turn and one shared HTML file (the deal board fixture) collected through the
 * product's own entry point. The file is tall, so there is something to scroll.
 *
 * @return array{0: Thread, 1: User, 2: User, 3: Artifact}
 */
function sharedPreviewWorld(): array
{
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    app()->singleton(SandboxManager::class, FakeSandboxManager::class);

    [$thread, $priya, $jonas] = recapWorld();
    // Typing in the composer and opening Files tell the sandbox's idle timer.
    app(ThreadSandbox::class)->shouldReceive('touch', 'markSessionOpen')->byDefault();
    Storage::fake('artifacts');
    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    $file = collectSharedHtml($thread, sharedPreviewHtml(), 'board.html', $run);

    return [$thread->refresh(), $priya, $jonas, $file];
}

function sharedPreviewHtml(string $extraBody = ''): string
{
    return str_replace('</body>', $extraBody . '<div style="height: 3000px"></div></body>', (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html')));
}

function sharedPreviewPage(Thread $thread, User $user, string $theme = 'light', int $width = 1300): mixed
{
    test()->actingAs($user);
    $pending = visit(route('threads.show', $thread));

    return ($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize($width, 900);
}

/** Opens Preview and picks the shared file in the picker. */
function openSharedPreviewFile(mixed $page, Artifact $file): mixed
{
    return $page->click('[data-testid="thread-dock-toggle-preview"]')
        ->click('[data-testid="preview-target-picker"]')
        ->click("[data-testid=\"preview-target-file:{$file->public_id}\"]")
        ->withinFrame(SHARED_PREVIEW_FRAME, fn ($frame) => $frame->assertPresent(SHARED_PREVIEW_CARD));
}

