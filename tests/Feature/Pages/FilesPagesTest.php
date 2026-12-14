<?php

use App\Enums\NoteState;
use App\Enums\NoteSurface;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadNote;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\SavedPage;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/*
 * The thread pages with shared files, notes, the Preview tab and the Files tab that the page tests in tests/Pages/files
 * open. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    Storage::fake('artifacts');
    // Addresses in the saved page point at the host that the page tests serve.
    URL::forceRootUrl('http://yak.test');
    config(['yak.deployments.hostname_suffix' => 'yak.example.com', 'yak.threads.app_notes' => true]);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    $this->thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'title' => 'Fix the login redirect', 'repo' => 'acme/app', 'preview_hostname' => 't-acmeapp01.yak.example.com']);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'public_id' => 'task0001', 'description' => 'Fix the login redirect', 'repo' => 'acme/app']);
    $this->actingAs($this->jane);
});

/** A turn that someone asked for, so that a file version can say who asked. */
function filesTurnBy(User $person, int $sequence): TaskRun
{
    $run = TaskRun::factory()->create(['yak_task_id' => test()->task->id, 'thread_id' => test()->thread->id, 'turn_state' => TurnState::Completed, 'started_at' => now()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $person->id, 'author_name' => $person->name]);
    ThreadEvent::factory()->create(['thread_id' => test()->thread->id, 'sequence' => $sequence, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);
    ThreadEvent::factory()->create(['thread_id' => test()->thread->id, 'sequence' => $sequence + 1, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'messageId' => "m{$sequence}", 'blocks' => [['type' => 'text', 'text' => 'Done.', 'html' => '<p>Done.</p>']]]]);

    return $run;
}

/** A team thread with the board page in two versions, a chart and a table, Jane and Priya both working in it. */
function filesThreadWithSharedFiles(): void
{
    test()->thread->forceFill(['visibility' => 'team', 'shared_work_started_at' => now()->subMinutes(30)])->save();
    app(ThreadParticipants::class)->record(test()->thread, test()->jane);
    app(ThreadParticipants::class)->record(test()->thread, test()->priya);
    [$first, $second] = [filesTurnBy(test()->jane, 1), filesTurnBy(test()->priya, 4)];
    test()->thread->forceFill(['event_sequence' => 5])->save();
    $board = Artifact::factory()->shared('board.html')->create(['yak_task_id' => test()->task->id, 'anchor_sequence' => 2, 'task_run_id' => $first->id, 'created_at' => now()->subHour(), 'kept_from_version' => 1, 'public_id' => 'board01']);
    $board->versions()->create(['version' => 2, 'content_hash' => 'two', 'anchor_sequence' => 5, 'task_run_id' => $second->id, 'created_at' => now()]);
    Artifact::factory()->shared('latency.png')->create(['yak_task_id' => test()->task->id, 'public_id' => 'chart01']);
    Artifact::factory()->shared('results.csv')->create(['yak_task_id' => test()->task->id, 'public_id' => 'table01']);
}

/** The state that a saved page holds for the preview: the page tests depend on it. */
function savedPreviewState(string $name): string
{
    return json_decode((string) file_get_contents(base_path("tests/Fixtures/pages/{$name}.json")), true)['props']['thread']['preview']['state'];
}

it('saves a thread with shared files', function (): void {
    filesThreadWithSharedFiles();

    SavedPage::thread('thread/files/shared-files', $this->thread->refresh(), [route('threads.notes.index', $this->thread)]);
    expect(savedPreviewState('thread/files/shared-files'))->toBe('destroyed');
});

/** The thread of the Preview tab: the app ready, a note on the board and a note on the app, both ready to send. */
function filesThreadWithNotes(): void
{
    filesThreadWithSharedFiles();
    test()->thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test'])->save();
    Cache::put('thread-preview:state:' . test()->thread->id, 'ready');
    ThreadRepository::factory()->create(['thread_id' => test()->thread->id, 'repo' => 'acme/app']);
    test()->thread->forceFill(['last_note_number' => 2])->save();
    ThreadNote::factory()->create([
        'thread_id' => test()->thread->id, 'author_user_id' => test()->jane->id, 'author_name' => 'Jane Cooper', 'number' => 1,
        'surface' => NoteSurface::SharedFile, 'body' => 'Make this card wider.', 'state' => NoteState::Ready,
        'anchor' => ['artifactId' => 'board01', 'fileName' => 'board.html', 'version' => 2, 'yakId' => null, 'selector' => '.cards article:nth-of-type(2) h3', 'tag' => 'h3', 'text' => 'Meridian Clinics', 'elementPath' => null, 'claudeYakId' => null],
    ]);
    ThreadNote::factory()->create([
        'thread_id' => test()->thread->id, 'author_user_id' => test()->jane->id, 'author_name' => 'Jane Cooper', 'number' => 2,
        'surface' => NoteSurface::App, 'body' => 'Add the call date here.', 'state' => NoteState::Ready,
        'anchor' => ['path' => '/', 'selector' => '#marta', 'tag' => 'li', 'text' => 'Call with Marta Visser', 'elementPath' => null, 'frameWidth' => 900, 'rect' => ['x' => 24, 'y' => 96, 'width' => 400, 'height' => 30], 'screenshotAttachmentId' => null],
    ]);
}

it('saves a thread with notes on a shared file and on the running app, and the app ready', function (): void {
    filesThreadWithNotes();

    SavedPage::thread('thread/files/preview', $this->thread->refresh(), [route('threads.notes.index', $this->thread), route('threads.preview.status', $this->thread)]);
    expect(savedPreviewState('thread/files/preview'))->toBe('ready');
});

it('saves a thread whose notes were sent to Claude, as a note set in the conversation', function (): void {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'steer', 'interrupt')->byDefault();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0)->byDefault();
    $this->thread->forceFill(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet'])->save();
    filesThreadWithNotes();
    app(ThreadNotes::class)->send($this->thread->refresh(), $this->jane, '00000000-0000-4000-8000-000000000001');

    SavedPage::thread('thread/files/note-set', $this->thread->refresh(), [route('threads.notes.index', $this->thread), route('threads.preview.status', $this->thread)]);
    expect(savedPreviewState('thread/files/note-set'))->toBe('ready');
});

it('saves a thread with the Files tab: a tree and a file', function (): void {
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test'])->save();
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app']);
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);
    $sandboxes->queueExecResult(Process::result("f\t3\ta.txt\0"));
    $sandboxes->queueExecResult(Process::result(strlen('old') . "\n" . base64_encode('old') . "\n-\n"));

    SavedPage::thread('thread/files/editor', $this->thread->refresh(), [route('threads.files.tree', $this->thread) . '?scope=repo&path=', route('threads.files.show', $this->thread) . '?scope=repo&path=a.txt']);
    expect(savedPreviewState('thread/files/editor'))->toBe('starting_dev_server');
});
