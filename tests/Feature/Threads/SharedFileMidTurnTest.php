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

    return [$thread->refresh(), $run, $thread->pullRequestTask()];
}

/**
 * @param  list<mixed>  $names
 * @return array<string, mixed>
 */
function sharedFilesChangedLine(array $names): array
{
    return ['type' => 'runner', 'event' => 'shared_files_changed', 'names' => $names];
}

function pullOnce(FakeSandboxManager $sandboxes, string $content): void
{
    $sandboxes->queueExecResult(Process::result(strlen($content) . "\n/tmp/yak-pull.test"));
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
    $sandboxes->queueExecResult(Process::result(strlen($archive) . "\n/tmp/yak-pull.test"));
    $sandboxes->queueExecResult(Process::result(base64_encode($archive)));
}

it('queues one collection for each file the runner names', function () {
    [$thread, $run] = midTurnWorld();
    Queue::fake();

    pushRecapLine($thread, sharedFilesChangedLine(['board.html', 'deals.csv', ['x']]));

    Queue::assertPushed(CollectSharedFileJob::class, 2);
    Queue::assertPushed(CollectSharedFileJob::class, fn (CollectSharedFileJob $job): bool => $job->threadId === $thread->id
        && $job->taskRunId === $run->id
        && $job->name === 'deals.csv');
});

it('queues nothing for a shell command', function () {
    [$thread] = midTurnWorld();
    Queue::fake();

    pushRecapLine($thread, ['type' => 'user', 'message' => ['role' => 'user', 'content' => []], 'tool_use_result' => ['stdout' => 'built', 'stderr' => '', 'interrupted' => false]]);

    Queue::assertNothingPushed();
    expect($this->sandboxes->calls)->toBe([]);
});

it('pulls nothing for a name that leaves the folder', function () {
    [$thread, $run] = midTurnWorld();

    (new CollectSharedFileJob($thread->id, $run->id, '../x.html'))->handle(app(ThreadArtifacts::class));

    expect($this->sandboxes->calls)->toBe([]);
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
