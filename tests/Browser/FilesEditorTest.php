<?php

use App\Enums\RunnerState;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->actingAs($this->owner);
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
});

function filesEditorThread(RunnerState $runner = RunnerState::Idle): Thread
{
    $thread = Thread::factory()->private(test()->owner)->create(['sandbox_state' => ThreadSandboxState::Running, 'runner_state' => $runner]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets']);

    return $thread;
}

function queueTree($test): void
{
    $test->sandboxes->queueExecResult(Process::result("f\t3\ta.txt\0"));
}

function queueFileRead($test, string $bytes): void
{
    $test->sandboxes->queueExecResult(Process::result(strlen($bytes) . "\n" . base64_encode($bytes) . "\n-\n"));
}

function openFilesPanel($test, Thread $thread)
{
    return visit(route('threads.show', $thread))->click('[data-testid="thread-dock-toggle-files"]')
        ->click('[data-testid="files-tree-item"]');
}

it('opens a file, edits it and saves with Cmd+S', function () {
    $thread = filesEditorThread();
    queueTree($this);
    queueFileRead($this, 'old');
    queueFileRead($this, 'old');
    $this->sandboxes->queueExecResult(Process::result());
    queueFileRead($this, 'oldx');

    $page = openFilesPanel($this, $thread);

    $page->assertPresent('[data-testid="file-editor"]')
        ->assertPresent('[data-testid="files-status-bar"]')
        ->assertSeeIn('[data-testid="file-language"]', 'Plain text')
        ->assertPresent('[data-testid="file-tab-close"]')
        ->click('[data-testid="file-editor"] .cm-content')
        ->keys('[data-testid="file-editor"] .cm-content', 'x')
        ->assertSeeIn('[data-testid="file-save-state"]', 'Unsaved')
        ->keys('[data-testid="file-editor"] .cm-content', 'ControlOrMeta+s')
        ->assertSeeIn('[data-testid="file-save-state"]', 'Saved');
});
