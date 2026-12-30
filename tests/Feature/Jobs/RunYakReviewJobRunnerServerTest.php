<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\HostReading;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Exceptions\AccountSlotUnavailable;
use App\Exceptions\ClaudeAuthException;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxNotCreated;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\Middleware\ClaimsTaskAtomically;
use App\Jobs\Middleware\EnsureRepoReady;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\Middleware\WaitsForReviewPlace;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\PrReview;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\YakTask;
use App\Services\DeepReview\FirstReviewStatus;
use App\Services\IncusSandboxManager;
use App\Services\ReviewOutputParser;
use App\Services\Sandboxes\RunnerFault;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use Illuminate\Contracts\Queue\Job as QueuedJob;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\FakeAgentRunner;
use Tests\Support\ReviewJobWorld;

/** A review with a finding that blocks the merge, so a deep pass follows the first review where it is on. */
function runnerReviewWorld(bool $isDeep = true): ReviewJobWorld
{
    $world = new ReviewJobWorld(['pr_review_deep_enabled' => $isDeep]);
    $world->findings = [ReviewJobWorld::finding()];

    return $world;
}

/**
 * Adds runner servers that answer and hold a ready copy of the repository.
 *
 * @return ArrayObject<string, HostReading> the readings; remove one to make its server stop answering
 */
function runnerReviewServers(ReviewJobWorld $world, string ...$names): ArrayObject
{
    $readings = new ArrayObject;
    test()->partialMock(SandboxServers::class)->shouldReceive('reading')
        ->andReturnUsing(fn (string $server): ?HostReading => $readings[$server] ?? null);
    app(IncusSandboxManager::class)->shouldReceive('isTemplateUpToDate')->andReturn(true);
    $world->repository->update(['sandbox_snapshot' => 'yak-tpl-widgets/ready-v1']);

    foreach ($names as $name) {
        $readings[$name] = new HostReading(now()->getTimestamp(), 64 * 1024 ** 3, 48 * 1024 ** 3, 1.0, 10, 10, 100);
        SandboxServer::factory()->create(['name' => $name]);
        SandboxTemplateCopy::factory()->ready()->create([
            'server' => $name,
            'repository_id' => $world->repository->id,
            'source' => 'yak-tpl-widgets/ready-v1',
            'version' => '1',
            'container' => TemplateCopies::containerName('yak-tpl-widgets', '1', $world->repository->id),
        ]);
    }

    return $readings;
}

function runnerReviewTimeout(): never
{
    $process = new SymfonyProcess(['incus', 'exec', 'token-value']);
    $process->setTimeout(60);

    throw new ProcessTimedOutException(new SymfonyProcessTimedOutException($process, SymfonyProcessTimedOutException::TYPE_GENERAL), Process::result());
}

/** An agent whose first review answers, and whose deep review is the callback. */
function runnerReviewDeepAgent(Closure $deep): AgentRunner
{
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->twice()->andReturnUsing(fn (AgentRunRequest $request): AgentRunResult => $request->agents === [] ? ReviewJobWorld::result('s-fast') : $deep());

    return $agent;
}

/** An agent that is asked once and does what the callback does. */
function runnerReviewAgent(Closure $answer): AgentRunner
{
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->once()->andReturnUsing($answer);

    return $agent;
}

function runnerReviewDeepResult(): AgentRunResult
{
    return ReviewJobWorld::result('s-deep', ReviewJobWorld::deepReply());
}

function runnerReviewLogCount(ReviewJobWorld $world, string $like): int
{
    return TaskLog::where('yak_task_id', $world->task->id)->where('message', 'like', $like)->count();
}

/** What a re-run does to a cancelled review, up to the point where its own job runs or still waits. */
function runnerReviewRunAgain(ReviewJobWorld $world, bool $isRunning = true): void
{
    PrReview::where('yak_task_id', $world->task->id)->delete();
    YakTask::whereKey($world->task->id)->update([
        'status' => $isRunning ? TaskStatus::Running : TaskStatus::Pending,
        'started_at' => $isRunning ? now()->addMinute() : null,
        'context' => json_encode(['pr_number' => 42, 'head_sha' => 'newer']),
    ]);
}

/** Nobody hears of the lost server, and the task waits for its next try without a place. */
function runnerReviewExpectWaitsAgain(ReviewJobWorld $world, RunYakReviewJob $job, string $reason): void
{
    $task = $world->task->fresh();

    expect($task->status)->toBe(TaskStatus::Pending)
        // The run that lost its server counts, unlike a wait.
        ->and($task->attempts)->toBe(1)
        ->and($task->sandbox_host)->toBeNull()
        ->and($task->error_log)->toBeNull()
        ->and($world->comments)->toBe([])
        ->and($world->checkCreates)->toHaveCount(1)
        ->and(array_filter($world->checkUpdates, fn (array $update): bool => ($update[3]['status'] ?? null) === 'completed'))->toBe([])
        ->and(runnerReviewLogCount($world, "{$reason} The check starts again on another server."))->toBe(1)
        ->and(runnerReviewLogCount($world, '%failed%'))->toBe(0);
    Queue::assertNotPushed(SendNotificationJob::class);
    $job->assertReleased(5);
}

it('runs the review on the chosen runner and gives its sandbox the name of that server', function () {
    $world = runnerReviewWorld();
    runnerReviewServers($world, 'runner-1');

    $world->attempt();

    expect($world->servers)->toBe(['runner-1'])
        ->and($world->agent->calls[0]->containerName)->toBe('runner-1:yak-task-' . $world->task->id)
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
});

it('waits without a trace when no server has a place', function () {
    $world = runnerReviewWorld();
    config()->set('yak.sandbox.one_shot_places', 1);
    YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'local']);

    $job = $world->attempt();

    $task = $world->task->fresh();
    expect($task->status)->toBe(TaskStatus::Pending)
        ->and($task->attempts)->toBe(0)
        ->and($task->sandbox_host)->toBeNull()
        ->and($task->started_at)->toBeNull()
        ->and($world->servers)->toBe([])
        ->and($world->checkCreates)->toBe([])
        ->and(TaskRun::where('yak_task_id', $task->id)->count())->toBe(0)
        ->and(TaskLog::where('yak_task_id', $task->id)->count())->toBe(0);
    $job->assertReleased(30);
});

it('waits in the queue without a claim or a request while no server has a place', function () {
    $world = runnerReviewWorld();
    app()->forgetInstance(GitHubAppService::class);
    config()->set('yak.sandbox.one_shot_places', 1);
    $running = YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'local']);
    $before = $world->task->fresh()->getAttributes();
    $try = function () use ($world): array {
        $job = new RunYakReviewJob($world->task->fresh());
        $job->withFakeQueueInteractions();
        // The check of the repository on GitHub has its own tests.
        $middleware = array_filter($job->middleware(), fn (object $step): bool => ! $step instanceof EnsureRepoReady);
        $isReached = false;
        (new Pipeline(app()))->send($job)->through($middleware)->then(function () use (&$isReached): void {
            $isReached = true;
        });

        return [$job, $isReached];
    };

    [$job, $isReached] = $try();
    $job->assertReleased(30);
    expect($isReached)->toBeFalse()
        ->and($world->task->fresh()->getAttributes())->toBe($before)
        ->and(array_map(get_class(...), (new RunYakReviewJob($world->task))->middleware()))
        ->toBe([PausesDuringDrain::class, WaitsForReviewPlace::class, ClaimsTaskAtomically::class, EnsureRepoReady::class]);
    Http::assertNothingSent();

    $running->delete();
    [$job, $isReached] = $try();
    $job->assertNotReleased();
    expect($isReached)->toBeTrue();
});

it('drops the job of a cancelled review also while no server has a place', function () {
    $world = runnerReviewWorld();
    config()->set('yak.sandbox.one_shot_places', 0);
    $world->task->forceFill(['status' => TaskStatus::Cancelled])->saveQuietly();
    $isPassed = false;

    (new WaitsForReviewPlace)->handle(new RunYakReviewJob($world->task->fresh()), function () use (&$isPassed): void {
        $isPassed = true;
    });

    expect($isPassed)->toBeTrue();
});

it('gives the agent only the time that the start of the sandbox left', function () {
    $world = runnerReviewWorld();
    $world->onCreate = fn () => test()->travel(2)->minutes();

    $world->attempt();

    expect($world->agent->calls[0]->timeoutSeconds)->toBe(3300);
});

it('runs the review again elsewhere when its sandbox cannot be made on a runner', function (SandboxCommandFailed $failure, string $reason, bool $isPaused) {
    $world = runnerReviewWorld();
    $world->onCreate = fn (string $server) => $server === 'runner-1' ? throw $failure : null;
    runnerReviewServers($world, 'runner-1');

    runnerReviewExpectWaitsAgain($world, $world->attempt(), $reason);
    expect(app(SandboxServers::class)->isPaused('runner-1'))->toBe($isPaused);

    $world->attempt();

    expect($world->servers)->toBe(['runner-1', 'local'])
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
})->with([
    'the server is at fault' => [fn () => new SandboxNotCreated('The sandbox could not be made on runner-1.'), 'The sandbox could not be made on runner-1.', true],
    'no usable copy' => [fn () => new SandboxNotCreated('No template copy.', isServerFault: false), 'The sandbox could not be made on runner-1.', false],
    'no answer' => [fn () => SandboxServerUnreachable::named('runner-1'), 'runner-1 stopped answering.', false],
]);

it('keeps the real reason of a sandbox that cannot be made on the main server', function () {
    $world = runnerReviewWorld();
    $world->onCreate = fn () => throw new SandboxNotCreated('The variable could not be set.');

    $world->attempt();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($world->task->fresh()->error_log)->toBe('The variable could not be set.');
});

it('runs a review whose git fails on a runner again, and fails it on the main server with the real reason', function () {
    $world = runnerReviewWorld();
    $world->failingCommand = 'git checkout';
    runnerReviewServers($world, 'runner-1');

    runnerReviewExpectWaitsAgain($world, $world->attempt(), 'The check could not run on runner-1.');
    expect(app(SandboxServers::class)->isPaused('runner-1'))->toBeFalse();

    $world->attempt();

    expect($world->servers)->toBe(['runner-1', 'local'])
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($world->task->fresh()->error_log)->toBe('Could not check out the head commit.');
    Queue::assertPushed(SendNotificationJob::class);
});

it('keeps the command line of a runner that hangs out of every record', function () {
    $world = runnerReviewWorld();
    $world->onRun = fn (string $container) => str_starts_with($container, 'runner-1:') ? runnerReviewTimeout() : null;
    runnerReviewServers($world, 'runner-1');

    $world->attempt();

    $task = $world->task->fresh();
    expect($task->status)->toBe(TaskStatus::Pending)
        ->and(TaskRun::where('yak_task_id', $task->id)->sole()->error_message)->toBe('A command on runner-1 did not finish.')
        ->and(TaskLog::where('yak_task_id', $task->id)->get()->toJson())->not->toContain('token-value');
});

it('logs only the class of an error on a runner', function () {
    $log = Log::spy();
    $log->shouldReceive('channel')->andReturnSelf();
    $exception = null;

    try {
        runnerReviewTimeout();
    } catch (ProcessTimedOutException $exception) {
    }

    $fault = RunnerFault::from($exception, 'runner-1', false);

    expect($fault?->getPrevious())->toBeNull();
    $log->shouldHaveReceived('warning')->with('An error on a sandbox server stopped a check', ['server' => 'runner-1', 'exception' => ProcessTimedOutException::class]);
});

it('ends on the main server after both runners are lost, and records each lost run', function () {
    $world = runnerReviewWorld(isDeep: false);
    runnerReviewServers($world, 'runner-1', 'runner-2');
    $agent = (new FakeAgentRunner)
        ->queueException(SandboxServerUnreachable::named('runner-1'))
        ->queueException(SandboxServerUnreachable::named('runner-2'))
        ->queueResult(ReviewJobWorld::result('s-fast'));

    $world->attempt($agent)->assertReleased(5);
    $world->attempt($agent)->assertReleased(5);
    $world->attempt($agent)->assertNotReleased();

    expect($world->servers)->toBe(['runner-1', 'runner-2', 'local'])
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($world->reviews)->toHaveCount(1)
        ->and(TaskRun::where('yak_task_id', $world->task->id)->orderBy('id')->pluck('error_subtype')->all())->toBe(['sandbox_server_lost', 'sandbox_server_lost', null]);
});

it('tries each runner once, also when the losses are more than an hour apart', function () {
    $world = runnerReviewWorld(isDeep: false);
    runnerReviewServers($world, 'runner-1', 'runner-2', 'runner-3');
    $agent = (new FakeAgentRunner)
        ->queueException(SandboxServerUnreachable::named('runner-1'))
        ->queueException(SandboxServerUnreachable::named('runner-2'))
        ->queueException(SandboxServerUnreachable::named('runner-3'))
        ->queueResult(ReviewJobWorld::result('s-fast'));

    foreach (range(1, 4) as $try) {
        $world->attempt($agent);
        $this->travel(50)->minutes();
    }

    expect($world->servers)->toBe(['runner-1', 'runner-2', 'runner-3', 'local'])
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
});

it('waits for the full main server after its only runner is lost', function () {
    $world = runnerReviewWorld(isDeep: false);
    runnerReviewServers($world, 'runner-1');
    $agent = (new FakeAgentRunner)->queueException(SandboxServerUnreachable::named('runner-1'))->queueResult(ReviewJobWorld::result('s-fast'));
    config()->set('yak.sandbox.one_shot_places', 1);
    $other = YakTask::factory()->running()->create(['mode' => TaskMode::Review, 'sandbox_host' => 'local']);

    $world->attempt($agent)->assertReleased(5);
    $this->travel(2)->hours();
    $world->attempt($agent)->assertReleased(30);
    $other->update(['status' => TaskStatus::Success]);
    $world->attempt($agent);

    expect($world->servers)->toBe(['runner-1', 'local'])
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
});

it('runs a review again whose lost runner also hangs when its sandbox is removed', function () {
    $world = runnerReviewWorld();
    $world->onDestroy = fn () => runnerReviewTimeout();
    runnerReviewServers($world, 'runner-1');

    $world->attempt((new FakeAgentRunner)->queueException(SandboxServerUnreachable::named('runner-1')))->assertReleased(5);

    expect($world->task->fresh()->status)->toBe(TaskStatus::Pending);
});

it('throws an answer away when the server is gone before the first review is posted', function (bool $isError) {
    $world = runnerReviewWorld(isDeep: false);
    $readings = runnerReviewServers($world, 'runner-1');

    $job = $world->attempt(runnerReviewAgent(function () use ($readings, $isError): AgentRunResult {
        $readings->offsetUnset('runner-1');

        return ReviewJobWorld::result('s-fast', isError: $isError);
    }));

    $task = $world->task->fresh();
    expect($world->reviews)->toBe([])
        ->and($task->status)->toBe(TaskStatus::Pending)
        ->and((float) $task->cost_usd)->toBe(0.25);
    Queue::assertNotPushed(SendNotificationJob::class);
    $job->assertReleased(5);

    $world->attempt();

    expect($world->servers)->toBe(['runner-1', 'local'])
        ->and($world->reviews)->toHaveCount(1);
})->with(['a review' => [false], 'an error' => [true]]);

it('waits out a short gap after the answer and posts the review with one agent run each', function (int $gapSeconds) {
    $world = runnerReviewWorld();
    $readings = runnerReviewServers($world, 'runner-1');
    $reading = $readings['runner-1'];
    $backAt = null;
    // The server goes silent as each agent answers.
    $goSilent = function (AgentRunResult $result) use ($readings, &$backAt, $gapSeconds): AgentRunResult {
        $readings->offsetUnset('runner-1');
        $backAt = now()->addSeconds($gapSeconds);

        return $result;
    };
    Sleep::whenFakingSleep(function () use (&$backAt, $readings, $reading): void {
        if (now() >= $backAt) {
            $readings['runner-1'] = $reading;
        }
    });
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->twice()->andReturnUsing(fn (AgentRunRequest $request): AgentRunResult => $goSilent(
        $request->agents === [] ? ReviewJobWorld::result('s-fast') : runnerReviewDeepResult(),
    ));

    $world->attempt($agent)->assertNotReleased();

    expect($world->servers)->toBe(['runner-1'])
        ->and($world->reviews)->toHaveCount(2)
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
})->with(['one failed read' => [1], 'a gap of 100 seconds' => [100]]);

it('runs only the deep review again when its server fails after the first review is posted', function (Closure $arrange) {
    $world = runnerReviewWorld();
    $arrange()($world);
    runnerReviewServers($world, 'runner-1');

    $job = $world->attempt();

    $review = $world->review();
    expect($world->reviews)->toHaveCount(1)
        ->and($review->deep_review['status'])->toBe('pending')
        ->and($review->pipeline)->not->toHaveKey('deep')
        ->and($world->statusEdits)->toBe([])
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($world->comments)->toBe([])
        ->and(runnerReviewLogCount($world, '%failed%'))->toBe(0);
    $job->assertReleased(5);

    $agent = (new FakeAgentRunner)->queueResult(runnerReviewDeepResult());
    $world->attempt($agent);

    // The second one is the deep review itself: the first review is on GitHub exactly once.
    expect($world->servers)->toBe(['runner-1', 'local'])
        ->and($agent->calls)->toHaveCount(1)
        ->and($agent->calls[0]->agents)->not->toBe([])
        ->and($world->reviews)->toHaveCount(2)
        ->and($world->review()->deep_review)->toMatchArray(['status' => 'done', 'fast_github_review_id' => 7001])
        ->and($world->checkCreates)->toHaveCount(1)
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
})->with([
    'the run is lost' => [fn () => fn (ReviewJobWorld $world) => $world->deep = SandboxServerUnreachable::named('runner-1')],
    'the sandbox gives no address' => [fn () => fn (ReviewJobWorld $world) => $world->deep = new RuntimeException('The sandbox has no IPv4 address on eth0')],
    'git fails on a server that still looks reachable' => [fn () => fn (ReviewJobWorld $world) => $world->onRun = fn (string $container, string $command) => str_starts_with($container, 'runner-1:') && str_contains($command, 'git reset --hard') ? Process::result(exitCode: 1) : null],
    // The first review reads files too, so only the read after the deep agent hangs.
    'the server hangs while the deep review is posted' => [fn () => function (ReviewJobWorld $world): void {
        $isPrepared = false;
        $world->deep = ReviewJobWorld::result('s-deep', str_replace('"suggestion":null', '"suggestion":"```original\nold\n```\n```suggestion\nnew\n```"', ReviewJobWorld::deepReply()));
        $world->onRun = function (string $container, string $command) use (&$isPrepared) {
            $isPrepared = $isPrepared || str_contains($command, 'git reset --hard');

            return $isPrepared && str_starts_with($container, 'runner-1:') && str_contains($command, 'git show') ? runnerReviewTimeout() : null;
        };
    }],
]);

it('keeps an error of the deep review itself on a runner a failure', function () {
    $world = runnerReviewWorld();
    $world->deep = ReviewJobWorld::result('s-deep', 'No result.');
    runnerReviewServers($world, 'runner-1');

    $world->attempt()->assertNotReleased();

    expect($world->review()->deep_review['status'])->toBe('failed')
        ->and($world->comments)->toHaveCount(1);
});

it('does not run a review again when the answer of the agent on a runner cannot be read', function () {
    $world = runnerReviewWorld(isDeep: false);
    runnerReviewServers($world, 'runner-1');
    $this->mock(ReviewOutputParser::class)->shouldReceive('parse')->andThrow(new RuntimeException('No JSON in the answer.'));

    $world->attempt()->assertNotReleased();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($world->task->fresh()->error_log)->toBe('No JSON in the answer.');
});

it('does not run a deep review again when Claude refuses the login on a runner', function () {
    $world = runnerReviewWorld();
    $world->deep = new ClaudeAuthException('token expired');
    runnerReviewServers($world, 'runner-1');

    $world->attempt()->assertNotReleased();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($world->review()->deep_review['failure'])->toBe('Claude could not sign in.');
});

it('never puts a cancelled task back in the queue', function (?string $runner, Closure $failure) {
    $world = runnerReviewWorld(isDeep: false);
    runnerReviewServers($world, ...array_filter([$runner]));

    $job = $world->attempt(runnerReviewAgent(function () use ($world, $failure): never {
        YakTask::whereKey($world->task->id)->update(['status' => TaskStatus::Cancelled]);

        throw $failure();
    }));

    expect($world->task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and(runnerReviewLogCount($world, '%starts again%'))->toBe(0);
    $job->assertNotReleased();
})->with([
    'a lost runner' => ['runner-1', fn () => SandboxServerUnreachable::named('runner-1')],
    'a busy account' => [null, fn () => new AccountSlotUnavailable('busy')],
]);

it('posts nothing for a review that was cancelled while its agent finished', function () {
    $world = runnerReviewWorld(isDeep: false);

    $world->attempt(runnerReviewAgent(function () use ($world): AgentRunResult {
        YakTask::whereKey($world->task->id)->update(['status' => TaskStatus::Cancelled]);

        return ReviewJobWorld::result('s-fast');
    }))->assertNotReleased();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($world->reviews)->toBe([]);
});

it('leaves a review alone that was cancelled and run again while the old agent finished', function (bool $isRunning, Closure $answer) {
    $world = runnerReviewWorld(isDeep: false);

    $world->attempt(runnerReviewAgent(function () use ($world, $isRunning, $answer): AgentRunResult {
        runnerReviewRunAgain($world, $isRunning);

        return $answer();
    }))->assertNotReleased();

    $task = $world->task->fresh();
    expect($task->status)->toBe($isRunning ? TaskStatus::Running : TaskStatus::Pending)
        ->and(json_decode($task->context, true))->toBe(['pr_number' => 42, 'head_sha' => 'newer'])
        ->and($task->error_log)->toBeNull()
        ->and($world->reviews)->toBe([])
        // The newer run has a sandbox of the same name.
        ->and($world->sandboxesDestroyed)->toBe($isRunning ? 0 : 1);
})->with([
    'the new run works' => [true],
    'the new run waits' => [false],
])->with([
    'the agent answers' => [fn () => ReviewJobWorld::result('s-fast')],
    'the agent fails' => [fn () => throw new RuntimeException('The stream ended.')],
]);

it('posts no deep review for a review that was cancelled while the deep agent finished', function () {
    $world = runnerReviewWorld();

    $world->attempt(runnerReviewDeepAgent(function () use ($world): AgentRunResult {
        YakTask::whereKey($world->task->id)->update(['status' => TaskStatus::Cancelled]);

        return runnerReviewDeepResult();
    }))->assertNotReleased();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Cancelled)
        ->and($world->reviews)->toHaveCount(1);
});

it('says nothing about a deep review that was cancelled and run again while its agent finished', function () {
    $world = runnerReviewWorld();

    $world->attempt(runnerReviewDeepAgent(function () use ($world): AgentRunResult {
        runnerReviewRunAgain($world);

        return runnerReviewDeepResult();
    }))->assertNotReleased();

    $task = $world->task->fresh();
    expect($task->status)->toBe(TaskStatus::Running)
        ->and(json_decode($task->context, true))->toBe(['pr_number' => 42, 'head_sha' => 'newer'])
        ->and($world->reviews)->toHaveCount(1)
        ->and($world->comments)->toBe([]);
});

it('throws the deep answer away when the server is gone before it is posted', function () {
    $world = runnerReviewWorld();
    $readings = runnerReviewServers($world, 'runner-1');

    $job = $world->attempt(runnerReviewDeepAgent(function () use ($readings): AgentRunResult {
        $readings->offsetUnset('runner-1');

        return runnerReviewDeepResult();
    }));

    expect($world->reviews)->toHaveCount(1)
        ->and($world->review()->deep_review['status'])->toBe('pending')
        ->and(TaskRun::where('yak_task_id', $world->task->id)->where('kind', TaskRunKind::ReviewDeep)->sole()->error_subtype)->toBe('sandbox_server_lost');
    $job->assertReleased(5);
});

it('ends the deep review of a cancelled task on a runner instead of leaving it waiting', function () {
    $world = runnerReviewWorld();
    runnerReviewServers($world, 'runner-1');

    $job = $world->attempt(runnerReviewDeepAgent(function () use ($world): never {
        YakTask::whereKey($world->task->id)->update(['status' => TaskStatus::Cancelled]);

        throw new SandboxCommandFailed('The agent runner exited.');
    }));

    expect($world->review()->deep_review['status'])->toBe('failed');
    $job->assertNotReleased();
});

it('never posts a deep review twice when something fails after it is posted', function () {
    $world = runnerReviewWorld();
    runnerReviewServers($world, 'runner-1');
    $calls = 0;
    $this->mock(FirstReviewStatus::class)->shouldReceive('finish')->andReturnUsing(function () use (&$calls): void {
        if (++$calls === 1) {
            runnerReviewTimeout();
        }
    });

    $world->attempt()->assertNotReleased();

    expect($world->reviews)->toHaveCount(2)
        ->and($world->review()->deep_review['status'])->toBe('done');
});

it('keeps the word of the person who resumed a held deep review for its next try', function (Closure $failure) {
    $world = runnerReviewWorld();
    $world->deep = new AccountSlotUnavailable('busy');
    runnerReviewServers($world, 'runner-1');
    $world->attempt();
    $review = $world->review();
    $review->update(['deep_review' => [...$review->deep_review, 'usage_override' => true]]);
    ClaudeAccountUsageSample::factory()->for(ClaudeAccount::factory()->system()->create(['is_default' => true]))->fiveHour()->create(['utilisation' => 0.99, 'resets_at' => now()->addHours(2)]);
    $agent = (new FakeAgentRunner)->queueException($failure())->queueResult(runnerReviewDeepResult());

    $world->attempt($agent);
    expect($review->fresh()->deep_review)->toMatchArray(['status' => 'pending', 'usage_override' => true]);

    $world->attempt($agent);
    expect($review->fresh()->deep_review['status'])->toBe('done');
})->with([
    'a lost runner' => [fn () => SandboxServerUnreachable::named('runner-1')],
    'a busy account' => [fn () => new AccountSlotUnavailable('busy')],
]);

it('ends a review that waited too long for a place, and tells it once', function () {
    $world = runnerReviewWorld();
    $world->task->update(['source' => 'slack', 'slack_channel' => 'C1', 'slack_thread_ts' => '1.1']);

    (new RunYakReviewJob($world->task->fresh()))->failed(new MaxAttemptsExceededException('App\Jobs\RunYakReviewJob has been attempted too many times.'));
    (new RunYakReviewJob($world->task->fresh()))->failed(new MaxAttemptsExceededException('again'));

    expect($world->task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($world->task->fresh()->error_log)->toBe('The check waited too long for its turn and was stopped. Run it again.')
        ->and(runnerReviewLogCount($world, 'Yak could not finish its check'))->toBe(1);
    Queue::assertPushedTimes(SendNotificationJob::class, 1);
});

it('leaves a review that was queued again waiting when its old job fails', function () {
    $world = runnerReviewWorld();

    (new RunYakReviewJob($world->task->fresh()))->failed(new RuntimeException('Repository has no workspace yet; setup started.'));

    expect($world->task->fresh()->status)->toBe(TaskStatus::Pending);
});

it('leaves a task alone when a failed copy of the job is not the one it waits for', function (TaskStatus $status, string $uuid) {
    $world = runnerReviewWorld();
    $world->task->update(['status' => $status, 'queue_job_uuid' => 'newer-job']);
    $queued = mock(QueuedJob::class)->shouldIgnoreMissing();
    $queued->shouldReceive('uuid')->andReturn($uuid);

    (new RunYakReviewJob($world->task->fresh()))->setJob($queued)->failed(new MaxAttemptsExceededException('retry window over'));

    expect($world->task->fresh()->status)->toBe($status);
})->with([
    'another copy runs it' => [TaskStatus::Running, 'newer-job'],
    'a newer job waits' => [TaskStatus::Pending, 'older-job'],
]);

it('never puts the newer run of a task back in the queue', function () {
    $world = runnerReviewWorld(isDeep: false);

    $world->attempt(runnerReviewAgent(function () use ($world): never {
        YakTask::whereKey($world->task->id)->update(['started_at' => now()->addMinutes(10), 'sandbox_host' => 'runner-9']);

        throw new AccountSlotUnavailable('busy');
    }))->assertNotReleased();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Running)
        ->and($world->task->fresh()->sandbox_host)->toBe('runner-9');
});

it('goes back to the queue when the choice of a server fails', function () {
    Exceptions::fake();
    $world = runnerReviewWorld();
    $this->mock(SandboxPlacement::class)->shouldReceive('placeReview')->andThrow(new RuntimeException('Redis went away'));

    $world->attempt()->assertReleased(30);

    expect($world->task->fresh()->status)->toBe(TaskStatus::Pending);
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Redis went away');
});

it('goes back to the queue also when the lost server cannot be marked', function () {
    Exceptions::fake();
    $world = runnerReviewWorld();
    $placement = $this->mock(SandboxPlacement::class);
    $placement->shouldReceive('placeReview')->andReturn('runner-1');
    $placement->shouldReceive('avoid')->andThrow(new RuntimeException('Redis went away'));

    $world->attempt((new FakeAgentRunner)->queueException(SandboxServerUnreachable::named('runner-1')))->assertReleased(5);

    expect($world->task->fresh()->status)->toBe(TaskStatus::Pending);
});
