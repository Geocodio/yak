<?php

use App\Contracts\SandboxShell;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\SandboxWake;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishResearchFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishResearchTurnJob;
use App\Jobs\AfterTurn\FinishRetryTurnJob;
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
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

/** A finisher that records what it was asked to do. */
class TurnsRecordingFinishJob extends FinishThreadTurnJob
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
    Queue::fake();
    TurnsRecordingFinishJob::$events = [];
    TurnsRecordingFinishJob::$throws = null;
    $this->collaborators = fakeAfterTurnCollaborators();
});

function turnsQueuedFinisher(TaskRun $run): TurnsRecordingFinishJob
{
    $job = new TurnsRecordingFinishJob($run->id);
    $job->withFakeQueueInteractions();

    return $job;
}

it('finishes the turn in the thread sandbox, holding it awake meanwhile and leaving it running', function () {
    [, $run] = endedTurn();
    $calls = [];
    foreach (['holdAwake', 'ensureAwake', 'releaseHold', 'pauseIfIdle'] as $method) {
        $this->collaborators['sandbox']->shouldReceive($method)->andReturnUsing(function () use ($method, &$calls) {
            $calls[] = $method;

            return $method === 'ensureAwake' ? SandboxWake::ready() : null;
        });
    }

    runFinisher($run, TurnsRecordingFinishJob::class);

    expect(TurnsRecordingFinishJob::$events)->toBe(['finishTurn:yak-thread-test', 'afterTurn'])
        ->and($calls)->toBe(['holdAwake', 'ensureAwake', 'releaseHold']);
});

it('releases while the sandbox cannot wake and keeps waiting to save until it fails for good', function () {
    $collaborators = fakeAfterTurnCollaborators(SandboxWake::waitingForSlot());
    [$task, $run] = endedTurn();
    $run->update(['saving_since' => now()]);
    $job = turnsQueuedFinisher($run);

    $job->handle(app(ThreadSandbox::class), app(SandboxManager::class));

    $job->assertReleased(60);
    expect(TurnsRecordingFinishJob::$events)->toBe(['afterTurn'])
        ->and($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($run->refresh()->saving_since)->not->toBeNull();
    $collaborators['sandbox']->shouldNotHaveReceived('pauseIfIdle');

    (new TurnsRecordingFinishJob($run->id))->failed(new RuntimeException('timed out'));

    expect(TurnsRecordingFinishJob::$events)->toBe(['afterTurn', 'reportFailure:timed out'])
        ->and($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($run->refresh()->saving_since)->toBeNull();
});

it('does not finish a task that is already terminal', function () {
    [, $run] = endedTurn(taskAttributes: ['status' => TaskStatus::Cancelled]);

    runFinisher($run, TurnsRecordingFinishJob::class);

    expect(TurnsRecordingFinishJob::$events)->toBe(['afterTurn']);
});

it('reports a failure raised while finishing and leaves the sandbox to the idle sweep', function () {
    TurnsRecordingFinishJob::$throws = new RuntimeException('push rejected');
    [$task, $run] = endedTurn();

    runFinisher($run, TurnsRecordingFinishJob::class);

    expect(TurnsRecordingFinishJob::$events)->toBe(['finishTurn:yak-thread-test', 'reportFailure:push rejected', 'afterTurn'])
        ->and($task->refresh()->status)->toBe(TaskStatus::Failed);
    $this->collaborators['sandbox']->shouldNotHaveReceived('pauseIfIdle');
});

it('fails the task when its repository is gone', function () {
    [, $run] = endedTurn();
    Repository::query()->delete();

    runFinisher($run, TurnsRecordingFinishJob::class);

    expect(TurnsRecordingFinishJob::$events[0])->toStartWith('reportFailure:Repository');
});

it('wakes the sandbox and tries the git token again, and never fails the task over it', function (int $failures) {
    $attempts = 0;
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('refresh')->twice()->andReturnUsing(function () use (&$attempts, $failures) {
        if (++$attempts <= $failures) {
            throw new RuntimeException('Could not write a GitHub token into the sandbox');
        }
    });
    $credentials->shouldReceive('retirePersonTokens')->once();
    app()->instance(ThreadGitHubCredentials::class, $credentials);
    [$task, $run] = endedTurn();
    $wakes = 0;
    $this->collaborators['sandbox']->shouldReceive('ensureAwake')->andReturnUsing(function () use (&$wakes) {
        $wakes++;

        return SandboxWake::ready();
    });

    (new TurnsRecordingFinishJob($run->id))->handle(app(ThreadSandbox::class), Mockery::mock(IncusThreadSandboxManager::class));

    expect(TurnsRecordingFinishJob::$events)->toBe(['finishTurn:yak-thread-test', 'afterTurn'])
        ->and($task->refresh()->status)->toBe(TaskStatus::Running)
        ->and($wakes)->toBe(2);
})->with(['the first try fails' => 1, 'both tries fail' => 2]);

it('ends the wait for the changes of its turn and of those before it, and tells the page', function () {
    [$task, $run, $thread] = endedTurn();
    $later = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed, 'saving_since' => now()]);
    $run->update(['saving_since' => now()]);
    $revision = $thread->refresh()->page_revision;

    runFinisher($run, TurnsRecordingFinishJob::class);

    expect($run->refresh()->saving_since)->toBeNull()
        ->and($later->refresh()->saving_since)->not->toBeNull()
        ->and($thread->refresh()->page_revision)->toBeGreaterThan($revision);

    $run->update(['saving_since' => now()]);
    runFinisher($later, TurnsRecordingFinishJob::class);

    expect(TaskRun::query()->whereNotNull('saving_since')->exists())->toBeFalse();
});

it('queues the finisher that fits the kind of turn and the mode of the task', function (TaskRunKind $kind, TaskMode $mode, string $finisher) {
    [, $run] = endedTurn(taskAttributes: ['mode' => $mode], kind: $kind);

    event(new TurnCompleted($run));

    Queue::assertPushed($finisher, fn ($job) => $job->taskRunId === $run->id);
})->with([
    'code follow-up' => [TaskRunKind::FollowUp, TaskMode::Fix, FinishFollowUpTurnJob::class],
    'research follow-up' => [TaskRunKind::FollowUp, TaskMode::Research, FinishResearchFollowUpTurnJob::class],
    'retry' => [TaskRunKind::Retry, TaskMode::Fix, FinishRetryTurnJob::class],
    'research' => [TaskRunKind::Research, TaskMode::Research, FinishResearchTurnJob::class],
]);

it('waits for a server that went silent, and gives a failed command there one more try', function (Closure $failure, bool $isSilent) {
    [, $run, $thread] = endedTurn();
    $thread->update(['sandbox_host' => 'runner-1']);
    reachableServer('runner-1');
    TurnsRecordingFinishJob::$throws = $failure();

    $try = function () use ($run): TurnsRecordingFinishJob {
        $job = (new TurnsRecordingFinishJob($run->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    };

    $try()->assertReleased(60);
    // The clean-up after a turn runs on each try, and the person hears nothing yet.
    expect(TurnsRecordingFinishJob::$events)->toBe(['finishTurn:yak-thread-test', 'afterTurn']);

    $isSilent ? $try()->assertReleased(60) : $try()->assertNotReleased();
    expect(in_array('reportFailure:' . SandboxCommandFailed::SENTENCE, TurnsRecordingFinishJob::$events, true))->toBe(! $isSilent)
        ->and(TurnsRecordingFinishJob::$events)->not->toContain('reportFailure:boom');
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

    runFinisher($run, TurnsRecordingFinishJob::class);
})->with([
    'the sandbox cannot wake yet' => [fn () => SandboxWake::waitingForSlot(), 0],
    'the turn is finished' => [null, 1],
]);
