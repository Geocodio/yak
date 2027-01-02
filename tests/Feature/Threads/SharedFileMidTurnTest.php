<?php

use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Jobs\CollectSharedFileJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/Notes/NoteTestHelpers.php';

beforeEach(function () {
    Storage::fake('artifacts');
});

/**
 * A running turn on a thread with a running sandbox.
 *
 * @return array{0: Thread, 1: TaskRun, 2: YakTask}
 */
function midTurnSharedWorld(): array
{
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-test', 'runner_generation' => 1]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'finished_at' => null]);

    return [$thread, $run, $task];
}

/** Runs the job while the sandbox answers its one pull with this content. */
function runSharedPull(Thread $thread, TaskRun $run, string $content, string $name = 'deals.csv'): void
{
    app(SandboxManager::class)->queueExecResult(Process::result(strlen($content) . "\n/tmp/yak-pull.test"));
    app(SandboxManager::class)->queueExecResult(Process::result(base64_encode($content)));
    (new CollectSharedFileJob($thread->id, $run->id, $name))->handle(app(ThreadArtifacts::class));
}

it('queues one collection for each file the runner names, and none for a shell command', function () {
    [$thread, $run] = midTurnSharedWorld();
    fakeTurnCollaborators();
    Queue::fake();

    pushRecapLine($thread, ['type' => 'user', 'message' => ['role' => 'user', 'content' => []], 'tool_use_result' => ['stdout' => 'built', 'stderr' => '', 'interrupted' => false]]);

    Queue::assertNotPushed(CollectSharedFileJob::class);

    pushRecapLine($thread, ['type' => 'runner', 'event' => 'shared_files_changed', 'names' => ['board.html', 'deals.csv', ['x']]]);

    Queue::assertPushed(CollectSharedFileJob::class, 2);

    foreach (['board.html', 'deals.csv'] as $name) {
        Queue::assertPushed(CollectSharedFileJob::class, fn (CollectSharedFileJob $job): bool => $job->threadId === $thread->id && $job->taskRunId === $run->id && $job->name === $name);
    }

    expect(app(SandboxManager::class)->calls)->toBe([]);
});

it('adds a version and changes the show key only when the bytes changed', function () {
    [$thread, $run, $task] = midTurnSharedWorld();
    $start = ThreadShowChanged::key($thread->id);

    runSharedPull($thread, $run, 'a,b');
    $first = ThreadShowChanged::key($thread->id);
    runSharedPull($thread, $run, 'a,b');
    $unchanged = ThreadShowChanged::key($thread->id);
    runSharedPull($thread, $run, 'c,d');
    $changed = ThreadShowChanged::key($thread->id);
    collectSharedFiles($thread, ['deals.csv' => 'c,d'], $run);

    $file = $task->artifacts()->shared()->with('versions')->sole();
    expect($first)->not->toBe($start)
        ->and($unchanged)->toBe($first)
        ->and($changed)->not->toBe($first)
        ->and($file->currentVersion())->toBe(2)
        ->and($file->versions->sole()->task_run_id)->toBe($run->id);
});

it('tells the open pages about a file that is copied after the turn has ended', function () {
    [$thread, $run] = midTurnSharedWorld();
    Event::fake([ThreadEventBroadcast::class]);

    collectSharedFiles($thread, ['deals.csv' => 'a,b'], $run);

    $key = ThreadShowChanged::key($thread->id);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->threadId === $thread->id && $event->type === 'thread' && ($event->data['showKey'] ?? null) === $key);
});

it('tells the open pages about a new version of a file', function () {
    [$thread, $run] = midTurnSharedWorld();
    collectSharedFiles($thread, ['deals.csv' => 'a,b'], $run);
    Event::fake([ThreadEventBroadcast::class]);

    collectSharedFiles($thread, ['deals.csv' => 'a,b,c'], $run);

    $key = ThreadShowChanged::key($thread->id);
    Event::assertDispatched(ThreadEventBroadcast::class, fn (ThreadEventBroadcast $event): bool => $event->threadId === $thread->id && $event->type === 'thread' && ($event->data['showKey'] ?? null) === $key);
});

it('pulls nothing for a name that leaves the folder', function (string $name) {
    [$thread, $run] = midTurnSharedWorld();

    (new CollectSharedFileJob($thread->id, $run->id, $name))->handle(app(ThreadArtifacts::class));

    expect(app(SandboxManager::class)->calls)->toBe([]);
})->with(['../x.html', '..', '.env', 'a/../../x.csv', '/etc/passwd']);

it('pulls nothing when the turn ended before the job ran', function () {
    [$thread, $run, $task] = midTurnSharedWorld();
    $run->forceFill(['turn_state' => TurnState::Completed])->save();

    (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->handle(app(ThreadArtifacts::class));

    expect(app(SandboxManager::class)->calls)->toBe([])
        ->and($task->artifacts()->shared()->count())->toBe(0);
});

it('gives the job back when the collection lock is busy', function () {
    [$thread, $run, $task] = midTurnSharedWorld();
    $lock = Cache::lock("artifacts:collect:{$task->id}", 30);
    expect($lock->get())->toBeTrue();

    $job = (new CollectSharedFileJob($thread->id, $run->id, 'board.html'))->withFakeQueueInteractions();
    $job->handle(app(ThreadArtifacts::class));
    $lock->release();

    $job->assertReleased(3);
    expect(app(SandboxManager::class)->calls)->toBe([])
        ->and($task->artifacts()->shared()->count())->toBe(0);
});
