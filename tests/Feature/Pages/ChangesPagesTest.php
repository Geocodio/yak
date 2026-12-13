<?php

use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\InMemoryThreadEventWindow;
use Tests\Support\SavedPage;

/*
 * The thread pages of the changes area that the page tests (tests/Pages/changes) open. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->actingAs($this->jane);
});

/** A thread of Jane's in the usual repository. */
function changesThread(array $attributes = []): Thread
{
    return Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => test()->jane->id, 'owner_user_id' => test()->jane->id, 'title' => 'Fix the login redirect', 'repo' => 'acme/app', ...$attributes]);
}

/** The patch of one changed file: lines 22 to 24 are new, the lines around them are context. */
function changesDiffPatch(): string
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

/** The stored diff of a thread: a file with the patch above, one that left a line behind, and two renames. */
function changesDiff(Thread $thread): ThreadDiff
{
    $diff = ThreadDiff::factory()->for($thread)->create(['files_count' => 4, 'additions' => 5, 'deletions' => 1]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'resources/js/board/DealCard.tsx', 'additions' => 3, 'deletions' => 0, 'patch' => changesDiffPatch()]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'app/Format.php', 'additions' => 1, 'deletions' => 1, 'patch' => implode("\n", ['@@ -10,3 +10,3 @@', ' keep();', '-oldCall();', '+newCall();', ' keep();', ''])]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'src/new-name.php', 'old_path' => 'src/old-name.php', 'status' => 'renamed', 'additions' => 0, 'deletions' => 0]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'src/other.php', 'old_path' => null, 'status' => 'renamed', 'additions' => 1, 'deletions' => 0]);

    return $diff;
}

it('saves a thread with a stored diff and sub-threads', function (): void {
    $thread = changesThread();
    $diff = changesDiff($thread);
    $scout = Thread::factory()->child($thread)->create(['public_id' => 'thread02', 'name' => 'scout', 'title' => 'Scout the API']);
    Thread::factory()->child($thread)->create(['public_id' => 'thread03', 'name' => 'builder', 'title' => 'Build the client']);
    ThreadDiff::factory()->for($scout)->withFiles(3)->create();

    $patches = $diff->files()->get()->map(fn (ThreadDiffFile $file): string => route('threads.diff.files.show', [$thread, $file]))->all();

    SavedPage::thread('thread/changes/diff', $thread, [...$patches, route('threads.stack.children.diff', [$thread, $scout])]);
});

it('saves a thread whose diff has a scratch file of a context repository', function (): void {
    $thread = changesThread();
    $diff = changesDiff($thread);
    $thread->repositories()->create(['repo' => 'acme/docs', 'role' => 'context', 'sandbox_path' => '/home/yak/extras/docs']);
    $docs = $diff->repositories()->create(['repo' => 'acme/docs', 'role' => 'context', 'base_sha' => 'a', 'head_sha' => 'b', 'files_count' => 1, 'additions' => 3, 'is_throwaway' => true]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'guide.md', 'thread_diff_repository_id' => $docs->id, 'patch' => changesDiffPatch()]);
    $patches = $diff->files()->get()->map(fn (ThreadDiffFile $file): string => route('threads.diff.files.show', [$thread, $file]))->all();

    SavedPage::thread('thread/changes/context', $thread, $patches);
});

it('saves a sub-thread with its brief, its totals and its pull request', function (): void {
    $parent = changesThread(['title' => 'Ship the importer']);
    $child = Thread::factory()->child($parent)->create(['public_id' => 'thread02', 'created_by_user_id' => $this->jane->id, 'title' => 'Build the client', 'brief' => 'Build the API client.', 'branch' => 'yak/imp/client']);
    ThreadDiff::factory()->create(['thread_id' => $child->id, 'files_count' => 1, 'additions' => 7, 'deletions' => 2]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'pull_request_url' => 'https://github.com/acme/app/pull/9', 'pull_request_number' => 9]);

    SavedPage::thread('thread/changes/child', $child);
});

it('saves a thread without a diff', function (): void {
    SavedPage::thread('thread/changes/empty', changesThread(['sandbox_state' => ThreadSandboxState::None]));
});

require_once __DIR__ . '/../Threads/Notes/NoteTestHelpers.php';

/**
 * Jane's team thread with one finished turn and one changed file, built through the product's own entry points. Sam Lee
 * is the teammate.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function changesNotesWorld(): array
{
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    app()->singleton(SandboxManager::class, FakeSandboxManager::class);

    [$thread, $jane, $sam] = recapWorld();
    $jane->update(['name' => 'Jane Cooper']);
    $sam->update(['name' => 'Sam Lee']);
    DB::table('tasks')->update(['source' => 'dashboard', 'external_url' => null]);
    // The first turn kept the name of its author.
    DB::table('thread_turn_messages')->update(['author_name' => 'Jane Cooper']);
    DB::table('task_runs')->update(['prompt' => '[Yak: request from Jane Cooper]' . "\n\nRename the Won column"]);
    $thread->forceFill(['public_id' => 'thread01', 'title' => 'Fix the login redirect', 'repo' => 'acme/app'])->save();
    $diff = ThreadDiff::factory()->for($thread)->create(['files_count' => 1, 'additions' => 3, 'deletions' => 0]);
    ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'resources/js/board/DealCard.tsx', 'additions' => 3, 'deletions' => 0, 'patch' => changesDiffPatch()]);

    return [$thread->refresh(), $jane, $sam];
}

/** @param list<string> $lines */
function changesNote(Thread $thread, User $author, string $body, int $startLine, array $lines): void
{
    postNote($thread, $author, notePayload($body, $startLine, $lines, repo: 'acme/app'))->assertCreated();
}

function changesNoteLines(): array
{
    return ["const stamp = toLocaleDateString('en-US', {", "  month: 'short',", '});'];
}

/** Saves the thread with what the notes view fetches beside it. */
function saveNotesPage(string $name, Thread $thread): void
{
    $patches = $thread->diff->files->map(fn (ThreadDiffFile $file): string => route('threads.diff.files.show', [$thread, $file]))->all();

    SavedPage::thread($name, $thread->refresh(), [...$patches, route('threads.notes.index', $thread)]);
}

it('saves a thread with a note that waits on the list', function (): void {
    [$thread, $jane] = changesNotesWorld();
    changesNote($thread, $jane, 'Use the shared formatDate helper here.', 22, changesNoteLines());

    saveNotesPage('thread/changes/notes', $thread);
});

it('saves a thread whose notes went to Yak in one set', function (): void {
    [$thread, $jane] = changesNotesWorld();
    changesNote($thread, $jane, 'Use the shared helper.', 22, changesNoteLines());
    changesNote($thread, $jane, 'Rename this.', 25, ['const third = 3;']);
    sendNotes($thread, $jane)->assertOk();

    saveNotesPage('thread/changes/notes-sent', $thread);
});

it('saves a thread whose notes Claude settled, one asked by a teammate', function (): void {
    [$thread, $jane, $sam] = changesNotesWorld();
    changesNote($thread, $sam, 'Use the shared helper.', 22, changesNoteLines());
    changesNote($thread, $jane, 'Rename this.', 25, ['const third = 3;']);
    sendNotes($thread, $jane)->assertOk();
    $run = TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    startRecapTurn($thread, $run);
    reportNote($thread, ['note' => 1, 'outcome' => 'done', 'summary' => 'Used the helper.']);
    reportNote($thread, ['note' => 2, 'outcome' => 'not_done', 'summary' => 'The name is public API.']);
    pushRecapLine($thread, resultEvent('Done.'));
    pushRecapLine($thread, ['type' => 'command_lifecycle', 'command_uuid' => $run->prompt_uuid, 'state' => 'completed']);
    $this->travel((int) config('yak.threads.turn_grace_seconds') + 1)->seconds();
    app(ThreadDriver::class)->tick();

    saveNotesPage('thread/changes/notes-settled', $thread);
});

/**
 * Adds a run to the thread's log. A step is a Bash call with a result: [command, output, isError], or [command, null]
 * for a call that has none yet. The run's events follow the sequence given.
 *
 * @param  list<array{0: string, 1: ?string, 2?: bool}>  $steps
 * @param  list<array<string, mixed>>  $extraEntries
 * @return array{0: TaskRun, 1: int, 2: list<int>} the run, the next free sequence and the sequence of each step
 */
function changesLogRun(Thread $thread, YakTask $task, array $steps, int $sequence, string $turnState = 'completed', array $extraEntries = []): array
{
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => $turnState, 'started_at' => now()->subHours(3), 'num_turns' => count($steps), 'total_ms' => 14 * 60_000]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence++, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);
    $ids = [];

    foreach ($steps as $index => $step) {
        $callId = "toolu_{$run->id}_{$index}";
        $ids[] = $sequence;
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence++, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'blocks' => [['type' => 'tool_use', 'id' => $callId, 'name' => 'Bash', 'input' => ['command' => $step[0]]]]]]);

        if ($step[1] !== null) {
            ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence++, 'type' => 'entry', 'payload' => ['role' => 'tool_result', 'toolUseId' => $callId, 'isError' => $step[2] ?? false, 'text' => $step[1]]]);
        }
    }

    foreach ($extraEntries as $entry) {
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence++, 'type' => 'entry', 'payload' => $entry]);
    }

    return [$run, $sequence, $ids];
}

/** Saves a thread with the full log of its runs: the page at a step, and the answers of the log for each run. */
function saveLogPage(string $name, Thread $thread, array $runs, int $openStep, array $pages = [0]): void
{
    $thread->forceFill(['event_sequence' => ThreadEvent::query()->where('thread_id', $thread->id)->max('sequence')])->save();
    // Only the first run is long enough for a second page.
    $fetches = collect($runs)->flatMap(fn (TaskRun $run, int $index): array => collect($index === 0 ? $pages : [0])->map(fn (int $cursor): string => route('threads.runs.log', [$thread, $run]) . ($cursor === 0 ? '' : "?cursor={$cursor}"))->all())->all();

    SavedPage::thread($name, $thread->refresh(), $fetches, "?log={$openStep}");
}

it('saves a thread with the full log of two finished runs', function (): void {
    $thread = changesThread();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'status' => TaskStatus::Success, 'pr_url' => null, 'started_at' => now()]);
    $steps = [['vendor/bin/pest', "FAIL  tests/Unit/DatabaseTest\nTests: 1 failed", true], ['bin/deploy.sh', null], ['cat big.log', implode("\n", array_map(fn (int $line): string => "line {$line} of a long output", range(1, 200)))]];

    foreach (range(4, 58) as $number) {
        $steps[] = ["echo step-{$number}", (string) $number];
    }

    $steps[] = ['echo late', 'needle in the late output'];
    [$first, $sequence, $ids] = changesLogRun($thread, $task, $steps, 1);
    $second = changesLogRun($thread, $task, [['echo three', 'three']], $sequence, extraEntries: [
        ['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => "## For the reviewer\n\n" . str_repeat('The PR replaces the container stage. ', 20) . "\n\n## Verdict\n\n**Approve with suggestions**"]]],
        ['role' => 'result', 'isError' => true, 'text' => 'Structured review missing required key: verdict'],
        ['role' => 'system', 'model' => null],
    ]);

    saveLogPage('thread/changes/log', $thread, [$first, $second[0]], $ids[0], [0, 99]);
});

it('saves a thread whose run is still going, with a step that has no output yet', function (): void {
    $thread = changesThread();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'status' => TaskStatus::Running, 'pr_url' => null, 'started_at' => now()]);
    [$run, , $ids] = changesLogRun($thread, $task, [['bin/deploy.sh', null], ['bin/status.sh', 'ok']], 1, 'running');

    saveLogPage('thread/changes/log-running', $thread, [$run], $ids[0]);
});

it('saves a thread whose sandbox runs, for the terminal', function (): void {
    SavedPage::thread('thread/changes/terminal', changesThread(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_state_changed_at' => now()]));
});

it('saves a thread with a running sandbox and a file in it', function (): void {
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    $thread = changesThread(['sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);
    $bytes = "one\ntwo\nthree\nfour\nfive\n";
    $sandboxes->queueExecResult(Process::result("f\t3\ta.txt\0"));
    $sandboxes->queueExecResult(Process::result(strlen($bytes) . "\n" . base64_encode($bytes) . "\n-\n"));
    postNote($thread, $this->jane, notePayload('Stays with its line.', 4, ['four'], 'a.txt', 'acme/app'))->assertCreated();
    $sandboxes->queueExecResult(Process::result("f\t3\ta.txt\0"));
    $sandboxes->queueExecResult(Process::result(strlen($bytes) . "\n" . base64_encode($bytes) . "\n-\n"));

    SavedPage::thread('thread/changes/source', $thread, [route('threads.files.tree', [$thread, 'scope' => 'repo', 'path' => '']), route('threads.files.show', [$thread, 'scope' => 'repo', 'path' => 'a.txt']), route('threads.notes.index', $thread)]);
});

it('saves the walkthrough page of a pull request', function (): void {
    $thread = Thread::factory()->private($this->jane)->create(['public_id' => 'thread01']);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/app', 'pull_request_url' => 'https://github.com/acme/app/pull/7', 'pull_request_number' => 7, 'pull_request_title' => 'Add the status badge to the repository page']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'github', 'pr_url' => 'https://github.com/acme/app/pull/7']);
    Artifact::factory()->for($task, 'task')->create(['type' => 'video_cut', 'role' => 'cut', 'filename' => 'reviewer-cut.mp4', 'disk_path' => "{$task->id}/reviewer-cut.mp4"]);
    VideoMetric::factory()->create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_RENDERED, 'duration_seconds' => 88.0]);

    SavedPage::matches('walkthroughs/show', // The video address is absolute, and the page test serves one address only.
        $this->get('http://yak.test' . route('walkthroughs.show', $task, false)));
});
