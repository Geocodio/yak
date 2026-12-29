<?php

use App\Contracts\SandboxShell;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\SandboxWake;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\AfterTurn\FinishThreadTurnJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Telemetry\RunRecorder;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadSandbox;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

/**
 * A finisher that records what it was asked to do.
 */
class RecordingFinishJob extends FinishThreadTurnJob
{
    /** @var list<string> */
    public static array $events = [];

    public static ?Throwable $throws = null;

    protected function finishTurn(Repository $repository, AgentRunResult $result, SandboxShell $shell, string $container, RunRecorder $recorder): void
    {
        self::$events[] = 'finishTurn:' . $container;

        if (self::$throws !== null) {
            throw self::$throws;
        }
    }

    protected function reportFailure(string $message, ?Throwable $cause = null): void
    {
        self::$events[] = 'reportFailure:' . $message;
        $this->task->update(['status' => TaskStatus::Failed]);
    }

    protected function afterTurn(): void
    {
        self::$events[] = 'afterTurn';
    }
}

beforeEach(function () {
    RecordingFinishJob::$events = [];
    RecordingFinishJob::$throws = null;
});

it('finishes the turn in the thread sandbox, leaves it awake for a reply and runs afterTurn', function () {
    $collaborators = fakeAfterTurnCollaborators();
    [, $run] = endedTurn();

    runFinisher($run, RecordingFinishJob::class);

    expect(RecordingFinishJob::$events)->toBe(['finishTurn:yak-thread-test', 'afterTurn']);
    $collaborators['sandbox']->shouldNotHaveReceived('pauseIfIdle');
});

it('holds the sandbox awake for the whole job, then lets go without pausing it', function () {
    $collaborators = fakeAfterTurnCollaborators();
    [, $run] = endedTurn();
    $calls = [];
    foreach (['holdAwake', 'ensureAwake', 'releaseHold', 'pauseIfIdle'] as $method) {
        $collaborators['sandbox']->shouldReceive($method)->andReturnUsing(function () use ($method, &$calls) {
            $calls[] = $method;

            return $method === 'ensureAwake' ? SandboxWake::ready() : null;
        });
    }

    runFinisher($run, RecordingFinishJob::class);

    expect($calls)->toBe(['holdAwake', 'ensureAwake', 'releaseHold']);
});

it('releases and does not finish while the sandbox cannot wake', function () {
    $collaborators = fakeAfterTurnCollaborators(SandboxWake::waitingForSlot());
    [$task, $run] = endedTurn();
    $job = new RecordingFinishJob($run->id);
    $job->withFakeQueueInteractions();

    $job->handle(app(ThreadSandbox::class), app(SandboxManager::class));

    $job->assertReleased(60);
    expect(RecordingFinishJob::$events)->toBe(['afterTurn'])
        ->and($task->refresh()->status)->toBe(TaskStatus::Running);
    $collaborators['sandbox']->shouldNotHaveReceived('pauseIfIdle');
});

it('does not finish a task that is already terminal', function () {
    fakeAfterTurnCollaborators();
    [, $run] = endedTurn(taskAttributes: ['status' => TaskStatus::Cancelled]);

    runFinisher($run, RecordingFinishJob::class);

    expect(RecordingFinishJob::$events)->toBe(['afterTurn']);
});

it('reports a failure raised while finishing and leaves the sandbox to the idle sweep', function () {
    $collaborators = fakeAfterTurnCollaborators();
    RecordingFinishJob::$throws = new RuntimeException('push rejected');
    [$task, $run] = endedTurn();

    runFinisher($run, RecordingFinishJob::class);

    expect(RecordingFinishJob::$events)->toBe(['finishTurn:yak-thread-test', 'reportFailure:push rejected', 'afterTurn'])
        ->and($task->refresh()->status)->toBe(TaskStatus::Failed);
    $collaborators['sandbox']->shouldNotHaveReceived('pauseIfIdle');
});

it('reports a queue failure through reportFailure', function () {
    fakeAfterTurnCollaborators();
    [$task, $run] = endedTurn();

    (new RecordingFinishJob($run->id))->failed(new RuntimeException('timed out'));

    expect(RecordingFinishJob::$events)->toBe(['reportFailure:timed out'])
        ->and($task->refresh()->status)->toBe(TaskStatus::Failed);
});

it('fails the task when its repository is gone', function () {
    fakeAfterTurnCollaborators();
    [$task, $run] = endedTurn();
    Repository::query()->delete();

    runFinisher($run, RecordingFinishJob::class);

    expect(RecordingFinishJob::$events[0])->toStartWith('reportFailure:Repository');
});

it('wakes the sandbox and refreshes the git token again when the first attempt hits a frozen instance', function () {
    fakeAfterTurnCollaborators();
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('refresh')->twice()->andReturnUsing(function () {
        static $attempts = 0;
        if (++$attempts === 1) {
            throw new RuntimeException('Could not write a GitHub token into the sandbox');
        }
    });
    $credentials->shouldReceive('retirePersonTokens')->once();
    app()->instance(ThreadGitHubCredentials::class, $credentials);
    [$task, $run] = endedTurn();

    (new RecordingFinishJob($run->id))->handle(app(ThreadSandbox::class), Mockery::mock(IncusThreadSandboxManager::class));

    expect(RecordingFinishJob::$events)->toBe(['finishTurn:yak-thread-test', 'afterTurn'])
        ->and($task->refresh()->status)->toBe(TaskStatus::Running);
});

it('does not fail the task when the git token cannot be refreshed even after waking', function () {
    fakeAfterTurnCollaborators();
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('refresh')->twice()->andThrow(new RuntimeException('Could not write a GitHub token into the sandbox'));
    $credentials->shouldReceive('retirePersonTokens')->once();
    app()->instance(ThreadGitHubCredentials::class, $credentials);
    [$task, $run] = endedTurn();

    (new RecordingFinishJob($run->id))->handle(app(ThreadSandbox::class), Mockery::mock(IncusThreadSandboxManager::class));

    expect(RecordingFinishJob::$events)->toBe(['finishTurn:yak-thread-test', 'afterTurn'])
        ->and($task->refresh()->status)->toBe(TaskStatus::Running);
});

it('ends the wait for the changes of its turn and of those before it, and tells the page', function () {
    fakeAfterTurnCollaborators();
    [$task, $run, $thread] = endedTurn();
    $turn = ['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed, 'saving_since' => now()];
    $later = TaskRun::factory()->create($turn);
    $run->update(['saving_since' => now()]);
    $revision = $thread->refresh()->page_revision;

    runFinisher($run, RecordingFinishJob::class);

    expect($run->refresh()->saving_since)->toBeNull()
        ->and($later->refresh()->saving_since)->not->toBeNull()
        ->and($thread->refresh()->page_revision)->toBeGreaterThan($revision);

    $run->update(['saving_since' => now()]);
    runFinisher($later, RecordingFinishJob::class);

    expect(TaskRun::query()->whereNotNull('saving_since')->exists())->toBeFalse();
});

it('keeps the wait while it cannot start, and ends it when it fails for good', function () {
    fakeAfterTurnCollaborators(SandboxWake::waitingForSlot());
    [, $run] = endedTurn();
    $run->update(['saving_since' => now()]);
    $job = new RecordingFinishJob($run->id);
    $job->withFakeQueueInteractions();

    $job->handle(app(ThreadSandbox::class), app(SandboxManager::class));

    expect($run->refresh()->saving_since)->not->toBeNull();

    (new RecordingFinishJob($run->id))->failed(new RuntimeException('timed out'));

    expect($run->refresh()->saving_since)->toBeNull();
});

it('waits for a server that went silent, and gives a failed command there one more try', function (Closure $failure, bool $isSilent) {
    fakeAfterTurnCollaborators();
    [, $run, $thread] = endedTurn();
    $thread->update(['sandbox_host' => 'runner-1']);
    RecordingFinishJob::$throws = $failure();

    $try = function () use ($run): RecordingFinishJob {
        $job = (new RecordingFinishJob($run->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    };

    $try()->assertReleased(60);
    // The clean-up after a turn runs on each try, and the person hears nothing yet.
    expect(RecordingFinishJob::$events)->toBe(['finishTurn:yak-thread-test', 'afterTurn']);

    $isSilent ? $try()->assertReleased(60) : $try()->assertNotReleased();
    expect(in_array('reportFailure:' . SandboxCommandFailed::SENTENCE, RecordingFinishJob::$events, true))->toBe(! $isSilent)
        ->and(RecordingFinishJob::$events)->not->toContain('reportFailure:boom');
})->with([
    'silent' => [fn () => SandboxServerUnreachable::named('runner-1'), true],
    'a failed command' => [fn () => new SandboxCommandFailed('boom'), false],
]);

it('keeps the sandbox of a sub-thread for the next try, and removes it after the last one', function (?SandboxWake $wake, int $removals) {
    fakeAfterTurnCollaborators($wake);
    [, $run, $thread] = endedTurn();
    $parent = Thread::factory()->create();
    $thread->update(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id]);
    $this->mock(ChildOutcomeRecorder::class)->shouldIgnoreMissing()->shouldReceive('removeSandboxAfterTurn')->times($removals);

    runFinisher($run, RecordingFinishJob::class);
})->with([
    'the sandbox cannot wake yet' => [fn () => SandboxWake::waitingForSlot(), 0],
    'the turn is finished' => [null, 1],
]);
