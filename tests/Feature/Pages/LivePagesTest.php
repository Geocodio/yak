<?php

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SavedPage;

require_once __DIR__ . '/../Threads/Notes/NoteTestHelpers.php';

/*
 * The thread page of two people working in one thread, for the page tests of the live layer (tests/Pages/live).
 * UPDATE_PAGE_FIXTURES=1 saves it again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
});

it('saves a team thread with a shared file, a running app, a change and notes', function (): void {
    app()->instance(SandboxManager::class, new FakeSandboxManager);
    Storage::fake('artifacts');
    config(['yak.threads.app_notes' => true]);
    app()->bind(ThreadPreviewHosts::class, fn (): ThreadPreviewHosts => new class extends ThreadPreviewHosts
    {
        public function hostnameFor(Thread $thread): string
        {
            return 'app.example.test';
        }

        public function urlFor(Thread $thread, string $path = '/'): string
        {
            return 'https://app.example.test/' . ltrim($path, '/');
        }
    });

    $thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'visibility' => 'team', 'title' => 'Rename the Won column', 'repo' => 'acme/app']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Rename the Won column', 'repo' => 'acme/app', 'started_by_user_id' => $this->jane->id]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);
    $this->actingAs($this->jane);

    $board = (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html'));
    $file = collectSharedHtml($thread, $board, 'board.html');
    $file = collectSharedHtml($thread->refresh(), str_replace('</body>', '<p>Second version</p></body>', $board), 'board.html');
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test'])->save();
    Cache::put("thread-preview:state:{$thread->id}", 'ready');

    Thread::factory()->create(['public_id' => 'thread02', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'visibility' => 'team', 'title' => 'Fix the login redirect', 'repo' => 'acme/app']);

    $diff = ThreadDiff::factory()->for($thread)->create(['files_count' => 2, 'additions' => 4, 'deletions' => 0]);
    $change = ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'resources/js/board/DealCard.tsx', 'additions' => 3, 'deletions' => 0, 'patch' => implode("\n", [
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
    ])]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'resources/js/board/Other.tsx', 'additions' => 1, 'deletions' => 0, 'patch' => "@@ -1,1 +1,2 @@\n a\n+b\n"]);
    postNote($thread, $this->jane, sharedFileNotePayload($file->refresh(), ['body' => 'Make this card wider.']));

    SavedPage::thread('thread/live/team', $thread->refresh(), [
        route('threads.notes.index', $thread),
        "/threads/{$thread->public_id}/diff/files/{$change->id}",
        "/threads/{$thread->public_id}/diff/files/" . ($change->id + 1),
    ]);
});

it('saves a second thread of the team, to move to from the first', function (): void {
    $thread = Thread::factory()->create(['public_id' => 'thread02', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'visibility' => 'team', 'title' => 'Fix the login redirect', 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'description' => 'Fix the login redirect', 'repo' => 'acme/app']);
    Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'visibility' => 'team', 'title' => 'Rename the Won column', 'repo' => 'acme/app']);
    $this->actingAs($this->jane);

    SavedPage::thread('thread/live/other', $thread);
});
