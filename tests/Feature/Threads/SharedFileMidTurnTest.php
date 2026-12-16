<?php

use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Jobs\CollectSharedFileJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../../Support/RecapHelpers.php';

beforeEach(function () {
    Storage::fake('artifacts');
    $this->dealBoard = (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html'));
});

/**
 * A running turn on a thread with a running sandbox, started through the product's entry point.
 *
 * @return array{0: Thread, 1: TaskRun, 2: YakTask}
 */
function midTurnWorld(): array
{
    [$thread, $priya] = recapWorld();
    $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test'])->save();
    test()->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, test()->sandboxes);
    $run = startRecapTurn($thread, recapAsk($thread, $priya, 'Make a deal board'));
    // Starting the turn looked for teammates' shells; the tests count their own sandbox calls.
    test()->sandboxes->calls = [];

    return [$thread->refresh(), $run, $thread->pullRequestTask()];
}

/**
 * @return array<string, mixed>
 */
function sharedWriteLine(string $name, string $type = 'create'): array
{
    return ['type' => 'user', 'message' => ['role' => 'user', 'content' => []], 'tool_use_result' => ['type' => $type, 'filePath' => "/workspace/.yak-artifacts/shared/{$name}", 'content' => 'x']];
}

function pullOnce(FakeSandboxManager $sandboxes, string $content): void
{
    $sandboxes->queueExecResult(Process::result((string) strlen($content)));
    $sandboxes->queueExecResult(Process::result(base64_encode($content)));
}

/** The sandbox answers the turn-end collection of the whole capture folder with one shared file in it. */
function queueSharedArchive(FakeSandboxManager $sandboxes, string $name, string $content): void
{
    $source = sys_get_temp_dir() . '/yak-shared-' . uniqid();
    File::ensureDirectoryExists("{$source}/.yak-artifacts/shared");
    File::put("{$source}/.yak-artifacts/shared/{$name}", $content);
    $archive = Process::run(['tar', '-cf', '-', '-C', $source, '.yak-artifacts'])->output();
    File::deleteDirectory($source);

    $sandboxes->queueExecResult(Process::result('', '', 0));
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result((string) strlen($archive)));
    $sandboxes->queueExecResult(Process::result(base64_encode($archive)));
}

it('queues one collection when Claude writes a shared file', function () {
    [$thread, $run] = midTurnWorld();
    Queue::fake();

    pushRecapLine($thread, sharedWriteLine('board.html'));

    Queue::assertPushed(CollectSharedFileJob::class, fn (CollectSharedFileJob $job): bool => $job->threadId === $thread->id
        && $job->taskRunId === $run->id
        && $job->name === 'board.html'
        && $job->delay !== null);
    Queue::assertPushed(CollectSharedFileJob::class, 1);
});

/**
 * @return array<string, mixed>
 */
function shellResultLine(): array
{
    return ['type' => 'user', 'message' => ['role' => 'user', 'content' => []], 'tool_use_result' => ['stdout' => 'built', 'stderr' => '', 'interrupted' => false]];
}

it('looks at the shared HTML files after a shell command, and at nothing when the thread has none', function () {
    [$thread, $run] = midTurnWorld();
    Queue::fake();

    pushRecapLine($thread, shellResultLine());

    Queue::assertNothingPushed();
    expect($this->sandboxes->calls)->toBe([]);

    pullOnce($this->sandboxes, $this->dealBoard);
    (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->handle(app(ThreadArtifacts::class));
    $this->sandboxes->calls = [];

    pushRecapLine($thread, shellResultLine());

    Queue::assertPushed(CollectSharedFileJob::class, fn (CollectSharedFileJob $job): bool => $job->name === 'board.html' && $job->onlyIfChanged && $job->taskRunId === $run->id && $job->delay !== null);
    Queue::assertPushed(CollectSharedFileJob::class, 1);
    expect($this->sandboxes->calls)->toBe([]);
});

it('reads the shared files of a thread without any once, not every half minute', function () {
    [$thread] = midTurnWorld();
    Queue::fake();
    pushRecapLine($thread, shellResultLine());

    $this->travel(10)->minutes();
    DB::enableQueryLog();
    DB::flushQueryLog();
    pushRecapLine($thread, shellResultLine());
    $artifactQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'artifacts'));
    DB::disableQueryLog();

    expect($artifactQueries)->toBeEmpty();
    Queue::assertNothingPushed();
});

it('looks at no file that is not HTML after a shell command', function () {
    [$thread, $run, $task] = midTurnWorld();
    pullOnce($this->sandboxes, "name,value\nHarbor Supply,12\n");
    (new CollectSharedFileJob($thread->id, $run->id, 'deals.csv'))->handle(app(ThreadArtifacts::class));
    expect($task->artifacts()->shared()->count())->toBe(1);
    Queue::fake();

    pushRecapLine($thread, shellResultLine());

    Queue::assertNothingPushed();
});

it('pulls a file the shell changed once and skips it while the stamp stays the same', function () {
    [$thread, $run, $task] = midTurnWorld();
    pullOnce($this->sandboxes, $this->dealBoard);
    (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->handle(app(ThreadArtifacts::class));
    $changed = str_replace('Harbor Supply', 'Lakeside Supply', $this->dealBoard);

    $this->sandboxes->queueExecResult(Process::result('1765000000 4096'));
    pullOnce($this->sandboxes, $changed);
    (new CollectSharedFileJob($thread->id, $run->id, 'board.html', onlyIfChanged: true))->handle(app(ThreadArtifacts::class));

    $callsAfterPull = count($this->sandboxes->calls);
    $this->sandboxes->queueExecResult(Process::result('1765000000 4096'));
    (new CollectSharedFileJob($thread->id, $run->id, 'board.html', onlyIfChanged: true))->handle(app(ThreadArtifacts::class));

    expect($task->artifacts()->shared()->sole()->currentVersion())->toBe(2)
        ->and(count($this->sandboxes->calls))->toBe($callsAfterPull + 1);
});

it('bounds the stamp read at 15 seconds', function () {
    [$thread, $run] = midTurnWorld();
    $this->sandboxes->queueExecResult(Process::result('1765000000 4096'));
    pullOnce($this->sandboxes, $this->dealBoard);

    (new CollectSharedFileJob($thread->id, $run->id, 'board.html', onlyIfChanged: true))->handle(app(ThreadArtifacts::class));

    expect($this->sandboxes->calls[0]['arguments']['timeout'])->toBe(15);
});

it('pulls nothing when the stamp cannot be read', function () {
    [$thread, $run] = midTurnWorld();
    $this->sandboxes->queueExecResult(Process::result('', 'No such file', 1));

    (new CollectSharedFileJob($thread->id, $run->id, 'board.html', onlyIfChanged: true))->handle(app(ThreadArtifacts::class));

    expect(count($this->sandboxes->calls))->toBe(1);
});

it('queues nothing for a Read line or a file outside the shared folder', function () {
    [$thread] = midTurnWorld();
    Queue::fake();

    pushRecapLine($thread, ['type' => 'user', 'message' => ['role' => 'user', 'content' => []], 'tool_use_result' => ['type' => 'text', 'file' => ['filePath' => '/workspace/.yak-artifacts/shared/board.html']]]);
    pushRecapLine($thread, ['type' => 'user', 'message' => ['role' => 'user', 'content' => []], 'tool_use_result' => ['type' => 'update', 'filePath' => '/workspace/src/board.html']]);

    Queue::assertNothingPushed();
});

it('collects the file as a new version of the running turn and changes the show key', function () {
    [$thread, $run, $task] = midTurnWorld();
    $before = ThreadShowChanged::key($thread->id);

    pullOnce($this->sandboxes, $this->dealBoard);
    (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->handle(app(ThreadArtifacts::class));
    $afterFirst = ThreadShowChanged::key($thread->id);

    pullOnce($this->sandboxes, str_replace('Harbor Supply', 'Lakeside Supply', $this->dealBoard));
    (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->handle(app(ThreadArtifacts::class));

    $file = $task->artifacts()->shared()->with('versions')->sole();

    expect($file->currentVersion())->toBe(2)
        ->and($file->versions->sole()->task_run_id)->toBe($run->id)
        ->and($afterFirst)->not->toBe($before)
        ->and(ThreadShowChanged::key($thread->id))->not->toBe($afterFirst);
});

it('adds no second version when the turn-end collection finds the same file', function () {
    [$thread, $run, $task] = midTurnWorld();

    pullOnce($this->sandboxes, $this->dealBoard);
    (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->handle(app(ThreadArtifacts::class));

    queueSharedArchive($this->sandboxes, 'board.html', $this->dealBoard);
    app(ThreadArtifacts::class)->collect($thread, $run);

    expect($task->artifacts()->shared()->sole()->versions()->count())->toBe(0);
});

it('does nothing when the turn ended before the job ran', function () {
    [$thread, $run, $task] = midTurnWorld();
    $run->forceFill(['turn_state' => TurnState::Completed])->save();

    (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->handle(app(ThreadArtifacts::class));

    expect($task->artifacts()->shared()->count())->toBe(0);
});

it('gives the job back when the collection lock is busy', function () {
    [$thread, $run, $task] = midTurnWorld();
    $this->travelBack();
    $lock = Cache::lock("artifacts:collect:{$task->id}", 30);
    expect($lock->get())->toBeTrue();

    $job = (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->withFakeQueueInteractions();

    try {
        $job->handle(app(ThreadArtifacts::class));
    } finally {
        $lock->release();
    }

    $job->assertReleased(3);

    expect($task->artifacts()->shared()->count())->toBe(0);
});

it('keeps the show key when nothing changed', function () {
    [$thread, $run] = midTurnWorld();
    pullOnce($this->sandboxes, $this->dealBoard);
    (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->handle(app(ThreadArtifacts::class));
    $before = ThreadShowChanged::key($thread->id);

    pullOnce($this->sandboxes, $this->dealBoard);
    (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->handle(app(ThreadArtifacts::class));

    expect(ThreadShowChanged::key($thread->id))->toBe($before);
});
