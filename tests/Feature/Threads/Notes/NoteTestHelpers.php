<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ThreadSandboxState;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../../Support/LiveQuestionHelpers.php';
require_once __DIR__ . '/../../../Support/RecapHelpers.php';

/**
 * A thread Priya started and Jonas can see, with an idle head task.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function notesWorld(): array
{
    [$thread] = threadWithTask();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread->forceFill(['visibility' => 'team', 'created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id])->save();
    app(ThreadParticipants::class)->record($thread, $priya);

    return [$thread->refresh(), $priya, $jonas];
}

/**
 * The request body the Files view sends for a range of lines.
 *
 * @param  list<string>  $lines
 * @return array<string, mixed>
 */
function notePayload(string $body = 'Use the shared formatDate helper here.', int $startLine = 22, array $lines = ["toLocaleDateString('en-US', {", '  month: "short",', '})'], string $path = 'resources/js/board/DealCard.tsx', string $repo = 'acme/widgets', string $side = 'new'): array
{
    return [
        'body' => $body,
        'surface' => 'code',
        'anchor' => ['repo' => $repo, 'path' => $path, 'side' => $side, 'startLine' => $startLine, 'endLine' => $startLine + count($lines) - 1, 'lines' => $lines],
    ];
}

function postNote(Thread $thread, User $author, ?array $payload = null)
{
    return test()->actingAs($author)->postJson(route('threads.notes.store', $thread), $payload ?? notePayload());
}

/**
 * The same world with every runner command faked, for tests that start turns.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function notesWorldWithRunner(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'steer', 'interrupt')->byDefault();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0)->byDefault();

    return notesWorld();
}

function sendNotes(Thread $thread, User $sender, ?string $sendKey = null)
{
    return test()->actingAs($sender)->postJson(route('threads.notes.send', $thread), ['send_key' => $sendKey ?? (string) Str::uuid()]);
}

function reportNote(Thread $thread, array $input): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'report_note_outcome', $input));
}

/**
 * Runs the send once, right before the next statement that writes `thread_notes`: the send lands between the edit's or
 * the remove's check and its write.
 */
function sendJustBeforeTheNextNoteWrite(Thread $thread, User $sender): void
{
    $hasSent = false;

    DB::beforeExecuting(function (string $query) use ($thread, $sender, &$hasSent): void {
        if ($hasSent || ! preg_match('/^(update|delete from) "thread_notes"/', $query)) {
            return;
        }

        $hasSent = true;
        app(ThreadNotes::class)->send($thread->refresh(), $sender, (string) Str::uuid());
    });
}

/**
 * The collection of a sandbox whose shared folder holds these files (name to content), through the product's own entry
 * point. The sandbox runs and answers with an archive of the capture folder. The caller fakes the artifacts disk once,
 * so earlier versions stay.
 *
 * @param  array<string, string>  $files
 * @return array<string, Artifact> the shared files by name
 */
function collectSharedFiles(Thread $thread, array $files, ?TaskRun $run = null): array
{
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test'])->save();
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);

    $source = sys_get_temp_dir() . '/yak-shared-' . uniqid();
    File::ensureDirectoryExists("{$source}/.yak-artifacts/shared");

    foreach ($files as $name => $content) {
        File::put("{$source}/.yak-artifacts/shared/{$name}", $content);
    }

    $archive = Process::run(['tar', '-cf', '-', '-C', $source, '.yak-artifacts'])->output();
    File::deleteDirectory($source);

    $sandboxes->queueExecResult(Process::result('', '', 0));
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result((string) strlen($archive)));
    $sandboxes->queueExecResult(Process::result(base64_encode($archive)));

    app(ThreadArtifacts::class)->collect($thread->refresh(), $run);

    return Artifact::query()->shared()->with('versions')->whereIn('filename', array_keys($files))->get()->keyBy('filename')->all();
}

/**
 * The collection of a sandbox whose shared folder holds one HTML file.
 */
function collectSharedHtml(Thread $thread, string $html, string $name = 'board.html', ?TaskRun $run = null): Artifact
{
    return collectSharedFiles($thread, [$name => $html], $run)[$name];
}

/**
 * A thread whose sandbox shared one HTML file (the deal board fixture) with the team.
 *
 * @return array{0: Thread, 1: User, 2: Artifact}
 */
function sharedFileNotesWorld(): array
{
    [$thread, $priya] = notesWorldWithRunner();
    Storage::fake('artifacts');
    $file = collectSharedHtml($thread, (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html')));

    return [$thread->refresh(), $priya, $file];
}

/**
 * The request body the Preview tab sends for an element of a shared file.
 *
 * @param  array<string, mixed>  $overrides  replaces keys of the anchor, or `body` and `surface`
 * @return array<string, mixed>
 */
function sharedFileNotePayload(Artifact $file, array $overrides = []): array
{
    $anchor = array_replace([
        'artifactId' => $file->public_id,
        'version' => $file->currentVersion(),
        'yakId' => null,
        'selector' => 'body > div:nth-of-type(2)',
        'tag' => 'div',
        'text' => 'Meridian Clinics',
    ], $overrides['anchor'] ?? []);

    return array_replace(['body' => 'Make this card wider.', 'surface' => 'shared_file'], $overrides, ['anchor' => $anchor]);
}
