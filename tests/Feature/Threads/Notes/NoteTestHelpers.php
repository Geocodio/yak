<?php

use App\Contracts\SandboxShell;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ThreadSandboxState;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\SharedFiles\SharedFileIds;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Notes\ThreadNotes;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\YakToolRouter;
use Dom\HTMLDocument;
use Illuminate\Contracts\Process\ProcessResult;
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
        if ($hasSent || ! preg_match('/^(update|delete from) [`"]thread_notes[`"]/', $query)) {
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
    $sandboxes->queueExecResult(Process::result(strlen($archive) . "\n/tmp/yak-pull.test"));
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

/** The path the notes script gives the Meridian Clinics heading of the deal board fixture. */
const MERIDIAN_HEADING_PATH = 'body > main:nth-of-type(1) > section:nth-of-type(1) > div:nth-of-type(1) > article:nth-of-type(2) > h3:nth-of-type(1)';

/**
 * The request body the Preview tab sends for an element of a shared file: by default the Meridian Clinics heading of
 * the deal board fixture, as the page sends it for a heading without a `data-yak-id`.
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
        'selector' => MERIDIAN_HEADING_PATH,
        'tag' => 'h3',
        'text' => 'Meridian Clinics',
        'elementPath' => MERIDIAN_HEADING_PATH,
    ], $overrides['anchor'] ?? []);

    return array_replace(['body' => 'Make this card wider.', 'surface' => 'shared_file'], $overrides, ['anchor' => $anchor]);
}

/**
 * The anchor the notes script sends for an element of the file's kept copy, built the way the script builds it: the
 * element's `data-yak-id` (unique in the kept copy, so it is the selector), its tag, its text and its nth-of-type path.
 *
 * @return array{yakId: ?string, selector: string, tag: string, text: string, elementPath: string}
 */
function pageAnchorOf(Artifact $file, string $selector, int $index = 0): array
{
    $document = HTMLDocument::createFromString((string) Storage::disk('artifacts')->get($file->versionPath($file->currentVersion())), LIBXML_NOERROR);
    $element = $document->querySelectorAll($selector)->item($index) ?? throw new LogicException("No {$selector} in the kept copy.");
    $steps = [];

    for ($node = $element; $node !== null && $node->localName !== 'body'; $node = $node->parentElement) {
        $position = 1;
        for ($sibling = $node->previousElementSibling; $sibling !== null; $sibling = $sibling->previousElementSibling) {
            $position += $sibling->localName === $node->localName ? 1 : 0;
        }
        array_unshift($steps, "{$node->localName}:nth-of-type({$position})");
    }

    $yakId = $element->getAttribute('data-yak-id');

    return [
        'yakId' => $yakId,
        'selector' => '[data-yak-id="' . $yakId . '"]',
        'tag' => $element->localName,
        'text' => SharedFileIds::textOf($element),
        'elementPath' => 'body > ' . implode(' > ', $steps),
    ];
}

/**
 * A thread whose install allows notes on the running app and whose sandbox runs, as the Preview tab needs.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function appNotesWorld(): array
{
    config(['yak.threads.app_notes' => true]);
    [$thread, $priya, $jonas] = notesWorldWithRunner();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test'])->save();

    return [$thread->refresh(), $priya, $jonas];
}

/**
 * The request body the Preview tab sends for an element of the running app: by default a call entry on one page.
 *
 * @param  array<string, mixed>  $overrides  replaces keys of the anchor, or `body` and `surface`
 * @return array<string, mixed>
 */
function appNotePayload(array $overrides = []): array
{
    $anchor = array_replace([
        'path' => '/contacts/northwind',
        'selector' => 'body > main:nth-of-type(1) > ul:nth-of-type(1) > li:nth-of-type(2)',
        'tag' => 'li',
        'text' => 'Call with Marta Visser',
        'elementPath' => 'body > main:nth-of-type(1) > ul:nth-of-type(1) > li:nth-of-type(2)',
        'frameWidth' => 1280,
        'rect' => ['x' => 40.5, 'y' => 320, 'width' => 600, 'height' => 48],
    ], $overrides['anchor'] ?? []);

    return array_replace(['body' => 'Show who logged each call.', 'surface' => 'app'], $overrides, ['anchor' => $anchor]);
}

/**
 * A white page picture, as the sandbox's browser writes it.
 */
function notePagePng(int $width = 1280, int $height = 900): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * The shell the job pulls the picture with: it writes what `$onPull` gives (or throws what it throws) and records the
 * remote path it was asked for.
 */
function noteFakeShell(Closure $onPull): SandboxShell
{
    return new class($onPull) implements SandboxShell
    {
        /** @var list<string> */
        public array $pulled = [];

        public function __construct(private readonly Closure $onPull) {}

        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null): ProcessResult
        {
            return Process::result();
        }

        public function pullFile(string $containerName, string $remotePath, string $localPath): void
        {
            $this->pulled[] = $remotePath;
            file_put_contents($localPath, ($this->onPull)($localPath));
        }

        public function pullDirectory(string $containerName, string $remotePath, string $localPath): void {}

        public function pushFile(string $containerName, string $localPath, string $remotePath): void {}

        public function fileExists(string $containerName, string $path): bool
        {
            return false;
        }
    };
}

/**
 * A sandbox whose browser answers the picture job's scroll with `$scrolledTo`, as `yak-browser eval` prints it; every
 * other command behaves as in the plain fake, and queued results still come first.
 */
function noteFakeSandboxes(int $scrolledTo = 0): FakeSandboxManager
{
    return new class($scrolledTo) extends FakeSandboxManager
    {
        public function __construct(private readonly int $scrolledTo) {}

        public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
        {
            $result = parent::exec($thread, $command, $stdin, $env, $timeout);

            return ($command[3] ?? null) === 'eval' && $result->successful() && $result->output() === '' ? Process::result("{$this->scrolledTo}\n") : $result;
        }
    };
}
