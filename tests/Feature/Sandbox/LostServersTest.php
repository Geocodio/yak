<?php

use App\Enums\GitHubVisibility;
use App\Enums\RepositoryRole;
use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Exceptions\SandboxServerUnreachable;
use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\ThreadActionRunsData;
use App\Http\Resources\ThreadNoticeData;
use App\Jobs\AfterTurn\CollectTurnArtifactsJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\RetryThreadRestoreJob;
use App\Jobs\RunYakJob;
use App\Jobs\Sandboxes\DeleteUnnamedSandboxJob;
use App\Jobs\Threads\EndLostSandboxTokensJob;
use App\Jobs\Threads\RebuildElsewhereJob;
use App\Jobs\Threads\ResumeWaitingTurnJob;
use App\Models\ActionRun;
use App\Models\Artifact;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\SandboxWarmup;
use App\Models\StepHold;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\PullRequestBodyUpdater;
use App\Services\Remote\ActionRuns;
use App\Services\Sandboxes\LostServers;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\SandboxAddress;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadChannel;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnFinisher;
use App\Services\Threads\WipPreserver;
use Illuminate\Http\Client\Request;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Tests\Support\FakeSessionFileSync;

const LOST_GB = 1024 ** 3;

beforeEach(function (): void {
    Queue::fake()->except(ResumeWaitingTurnJob::class);
    Http::preventStrayRequests();
    Sleep::fake(syncWithCarbon: true);
    $this->freezeSecond();
    config()->set([
        'yak.sandbox.servers' => 'runner-1',
        'yak.sandbox.ready_timeout_seconds' => 2,
        'yak.sandbox.base_extras_hash' => '',
        'yak.threads.awake_cap' => 4,
        'yak.threads.person_awake_cap' => 4,
        'yak.threads.memory_floor_gb' => 8,
        'yak.mcp_config_path' => null,
    ]);
    $files = ['/proc/meminfo' => "MemTotal: 67108864 kB\nMemAvailable: 16777216 kB\n", '/proc/loadavg' => '0.5 0.5 0.5', '/proc/cpuinfo' => "processor : 0\n"];
    app()->instance(SandboxManager::class, new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class), fn (string $path): ?string => $files[$path] ?? null));
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->repository = Repository::factory()->create(['slug' => 'widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/ready-v3', 'github_visibility' => GitHubVisibility::Private]);
    $this->commands = [];
    $this->listed = '';
    // A sandbox has no files of a turn, unless a test says otherwise.
    $this->failsWith = $this->answers = [];
    $this->hasTurnFiles = false;
    $this->onCopy = $this->onFetch = null;
    Process::fake(function (PendingProcess $process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        test()->commands = [...test()->commands, $command];

        if (str_starts_with($command, 'incus copy') && test()->onCopy !== null) {
            (test()->onCopy)();
        }

        if (str_contains($command, 'git fetch') && test()->onFetch !== null) {
            (test()->onFetch)();
        }

        foreach (test()->answers as $part => $answer) {
            if (str_contains($command, $part)) {
                return $answer($process->command);
            }
        }

        foreach (test()->failsWith as $part => $error) {
            if (str_contains($command, $part)) {
                if ($error === 'timeout') {
                    $timedOut = new Symfony\Component\Process\Process(['incus']);
                    throw new ProcessTimedOutException(new SymfonyTimedOut($timedOut->setTimeout(1), SymfonyTimedOut::TYPE_GENERAL), new FakeProcessResult);
                }

                return Process::result(errorOutput: $error, exitCode: 1);
            }
        }

        if (! test()->hasTurnFiles && preg_match("#test -e '[^']*/\.yak-artifacts'$#", $command) === 1) {
            return Process::result(exitCode: 1);
        }

        return Process::result(match (true) {
            str_starts_with($command, 'incus list runner-1:') => test()->listed,
            str_starts_with($command, 'incus info') => "Status: RUNNING\n",
            str_contains($command, SandboxAddress::command()) => '2: eth0    inet 10.100.0.9/24 scope global eth0',
            default => '',
        });
    });
    serverTakesThreads('runner-1');
});

/** @param  list<string>  $command */
function runsHere(array $command): FakeProcessResult
{
    $process = new Symfony\Component\Process\Process($command);
    $process->run();

    return new FakeProcessResult(exitCode: (int) $process->getExitCode(), output: $process->getOutput(), errorOutput: $process->getErrorOutput());
}

function serverTakesThreads(string $name): SandboxServer
{
    serverAnswers($name);
    SandboxTemplateCopy::factory()->ready()->create(['server' => $name, 'repository_id' => test()->repository->id, 'source' => 'yak-tpl-widgets/ready-v3', 'container' => TemplateCopies::containerName('yak-tpl-widgets', '3', test()->repository->id)]);

    return SandboxServer::factory()->create(['name' => $name, 'accepts_threads' => true]);
}

function serverAnswers(string $name): void
{
    reachableServer($name, ['memory_total' => 64 * LOST_GB, 'memory_available' => 60 * LOST_GB, 'load1' => 0.1, 'cpu_threads' => 8]);
}

/** The server stops answering now, and the clock moves on. */
function goesSilent(string $name = 'runner-1', int $seconds = 180): void
{
    unset(app('test.reachable-servers')["broker:host@{$name}"]);
    SandboxServer::query()->where('name', $name)->update(['unreachable_since' => now()]);
    Cache::forever(SandboxServers::silentSinceKey($name), now()->getTimestamp());
    test()->travel($seconds)->seconds();
}

function returns(string $name = 'runner-1'): void
{
    serverAnswers($name);
    SandboxServer::query()->where('name', $name)->update(['unreachable_since' => null]);
    Cache::forget(SandboxServers::silentSinceKey($name));
}

/**
 * A thread on the runner in the middle of a turn that Claude works on.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: Thread, 1: TaskRun}
 */
function busyThreadOn(string $server = 'runner-1', array $attributes = []): array
{
    $account = ClaudeAccount::factory()->create();
    $thread = Thread::factory()->create(['repo' => 'widgets', 'branch' => 'yak/work', 'claude_account_id' => $account->id]);
    $thread->forceFill([
        'sandbox_host' => $server,
        'sandbox_container' => "yak-thread-{$thread->id}",
        'sandbox_ip' => '10.101.0.7',
        'sandbox_state' => ThreadSandboxState::Running,
        'runner_generation' => 1000,
        'applied_generation' => 1000,
        'applied_sequence' => 5,
        'runner_state' => RunnerState::Busy,
        ...$attributes,
    ])->save();
    $task = YakTask::factory()->running()->create(['thread_id' => $thread->id, 'repo' => 'widgets', 'branch_name' => 'yak/work']);
    $uuid = (string) Str::uuid();
    $run = TaskRun::factory()->create([
        'thread_id' => $thread->id,
        'yak_task_id' => $task->id,
        'claude_account_id' => $account->id,
        'turn_state' => TurnState::Running,
        'prompt' => 'Do the thing',
        'prompt_uuid' => $uuid,
        'started_at' => now(),
        'agent_started_at' => now(),
        'finished_at' => null,
    ]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'uuid' => $uuid, 'state' => TurnMessageState::Started]);
    app(BrokerStreams::class)->register(ThreadChannel::for($thread));

    return [$thread->refresh(), $run->refresh()];
}

/** @return list<array<string, mixed>> what Yak told the runners of the thread, on every server */
function saidToRunners(Thread $thread, string $type): array
{
    return collect(['', '@runner-1', '@runner-2'])
        ->flatMap(fn (string $server): array => app(BrokerStreams::class)->commands("threads:{$thread->id}{$server}"))
        ->where('type', $type)->values()->all();
}

/** @param  array<string, mixed>  $attributes */
function waitingMessage(Thread $thread, array $attributes = []): PendingSteeringMessage
{
    $root = $thread->tasks()->first() ?? YakTask::factory()->success()->create(['thread_id' => $thread->id, 'repo' => 'widgets']);

    return PendingSteeringMessage::query()->create(['root_task_id' => $root->id, 'text' => 'Also tidy the footer', 'source' => 'thread', 'mode' => SteeringMode::Queue, 'uuid' => (string) Str::uuid(), ...$attributes]);
}

/** @return list<string> */
function ranFor(string $part): array
{
    return array_values(array_filter(test()->commands, fn (string $command): bool => str_contains($command, $part)));
}

function rebuildsElsewhere(Thread $thread): ActionRun
{
    $run = app(LostServers::class)->startRebuild($thread, User::factory()->create());
    app()->call([new RebuildElsewhereJob($run->id), 'handle']);

    return $run->refresh();
}

describe('while the server does not answer', function (): void {
    test('the minute command blocks the threads that work or wait there, after two minutes', function (): void {
        [$busy] = busyThreadOn();
        [$elsewhere] = busyThreadOn('local');
        $idle = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-idle', 'sandbox_state' => ThreadSandboxState::Stopped]);
        $waiting = Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-waiting', 'sandbox_state' => ThreadSandboxState::Stopped]);
        waitingMessage($waiting);
        $lostAt = now();

        $this->travel(40)->seconds();
        $this->artisan('yak:sandbox-servers')->assertSuccessful();
        $this->travel(60)->seconds();
        $this->artisan('yak:sandbox-servers')->assertSuccessful();
        expect($busy->fresh()->blocked_reason)->toBeNull();

        $this->travel(65)->seconds();
        $this->artisan('yak:sandbox-servers')->assertSuccessful();

        expect($busy->fresh()->blocked_reason)->toBe(ThreadBlockReason::ServerUnreachable)
            ->and($busy->fresh()->blocked_at->diffInSeconds($lostAt, true))->toBeLessThanOrEqual(40)
            ->and($waiting->fresh()->blocked_reason)->toBe(ThreadBlockReason::ServerUnreachable)
            ->and($idle->fresh()->blocked_reason)->toBeNull()
            ->and($elsewhere->fresh()->blocked_reason)->toBeNull();
    });

    test('time in which Yak itself was away counts for neither limit', function (): void {
        [$thread] = busyThreadOn(attributes: ['automation_run_id' => AutomationRun::factory()->create()->id]);
        $look = function (int ...$waits): void {
            foreach ($waits as $seconds) {
                $this->travel($seconds)->seconds();
                $this->artisan('yak:sandbox-servers')->assertSuccessful();
            }
        };
        $look(5);

        // Two gaps in a row: each look after one is the first look again.
        $look(1200, 60, 1200, 60);

        expect($thread->fresh()->blocked_reason)->toBeNull();
        Queue::assertNotPushed(RebuildElsewhereJob::class);

        $look(60);
        expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::ServerUnreachable);

        // Another gap while the thread is blocked starts the ten minutes again.
        $look(1200, ...array_fill(0, 9, 60));
        Queue::assertNotPushed(RebuildElsewhereJob::class);

        $look(60);
        Queue::assertPushed(RebuildElsewhereJob::class, 1);
    });

    test('a normal loss blocks after two minutes and moves an automation after ten, with one missed look in between', function (bool $isRedis): void {
        $isRedis && cacheNumbersAsRedisDoes();
        [$thread] = busyThreadOn(attributes: ['automation_run_id' => AutomationRun::factory()->create()->id]);
        $this->travel(31)->seconds();
        $blockedAfter = $movedAfter = null;

        foreach (range(0, 11) as $minute) {
            if ($minute !== 5) {
                $this->artisan('yak:sandbox-servers')->assertSuccessful();
            }

            $blockedAfter ??= $thread->fresh()->blocked_reason === null ? null : $minute;
            $movedAfter ??= Queue::pushed(RebuildElsewhereJob::class)->isEmpty() ? null : $minute;
            $this->travel(60)->seconds();
        }

        expect([$blockedAfter, $movedAfter])->toBe([2, 10]);
    })->with(['another cache' => false, 'a Redis cache' => true]);

    test('an idle thread is blocked by its first wake, without a command', function (): void {
        $thread = Thread::factory()->create(['repo' => 'widgets', 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-idle', 'sandbox_state' => ThreadSandboxState::Stopped]);
        goesSilent(seconds: 31);

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeFalse()
            ->and($thread->fresh()->only('blocked_reason', 'sandbox_state', 'sandbox_container'))->toBe(['blocked_reason' => ThreadBlockReason::ServerUnreachable, 'sandbox_state' => ThreadSandboxState::Stopped, 'sandbox_container' => 'yak-thread-idle'])
            ->and($this->commands)->toBe([]);
        Sleep::assertNeverSlept();
    });

    test('nothing ends the turn or lets go of the sandbox, however long it takes', function (RunnerState $runnerState): void {
        [$thread, $run] = busyThreadOn(attributes: ['runner_state' => $runnerState, 'runner_started_at' => now()]);
        $run->update(['account_slot_held_at' => now()]);
        // One driver lives through the outage, so its check for silent turns is reached.
        app()->instance(ThreadDriver::class, app(ThreadDriver::class));
        goesSilent();

        foreach (range(1, 6) as $ignored) {
            app(ThreadDriver::class)->tick();
            app(RunnerRecovery::class)->recoverDue();
            app(LostServers::class)->sweep();

            foreach (['yak:reap-orphaned-tasks', 'yak:reap-account-slots', 'yak:thread-sandboxes', 'yak:sandbox-servers'] as $command) {
                $this->artisan($command);
            }

            $this->travel(1)->hours();
        }

        expect($run->fresh()->only('turn_state', 'finished_at'))->toBe(['turn_state' => TurnState::Running, 'finished_at' => null])
            ->and($run->fresh()->account_slot_held_at)->not->toBeNull()
            ->and($run->task->fresh()->status)->toBe(TaskStatus::Running)
            ->and($thread->fresh()->only('blocked_reason', 'runner_state', 'sandbox_state', 'sandbox_host', 'sandbox_container'))->toBe(['blocked_reason' => ThreadBlockReason::ServerUnreachable, 'runner_state' => $runnerState, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_host' => 'runner-1', 'sandbox_container' => "yak-thread-{$thread->id}"])
            ->and(saidToRunners($thread, 'turn'))->toBe([])
            ->and(ranFor("yak-thread-{$thread->id}"))->toBe([]);
        Queue::assertNotPushed(RebuildElsewhereJob::class);
    })->with([RunnerState::Busy, RunnerState::Starting, RunnerState::None]);

    test('a block that a person or an admin has to lift stays', function (): void {
        [$thread] = busyThreadOn(attributes: ['blocked_reason' => ThreadBlockReason::CredentialExposure]);
        goesSilent();

        app(LostServers::class)->sweep();

        expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::CredentialExposure);
    });
});

describe('when the server answers again', function (): void {
    test('the block goes and the same turn runs on, without the lost time on its clock', function (): void {
        [$thread, $run] = busyThreadOn();
        goesSilent(seconds: 3 * 3600);
        app(LostServers::class)->sweep();
        returns();

        app(ThreadDriver::class)->tick();

        expect($thread->fresh()->only('blocked_reason', 'blocked_at', 'runner_state'))->toBe(['blocked_reason' => null, 'blocked_at' => null, 'runner_state' => RunnerState::Busy])
            ->and($run->fresh()->turn_state)->toBe(TurnState::Running)
            ->and($run->fresh()->agent_started_at->eq(now()))->toBeTrue()
            ->and(saidToRunners($thread, 'turn'))->toBe([]);

        app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut("threads:{$thread->id}@runner-1", 1000, 6, ['type' => 'assistant']));
        expect($thread->fresh()->applied_sequence)->toBe(6);
    });

    test('a turn that worked before the silence is not taken for a stuck one', function (): void {
        [$thread, $run] = busyThreadOn();
        app()->instance(ThreadDriver::class, app(ThreadDriver::class));
        $this->travel(1)->hours();
        $thread->fresh()->forceFill(['last_activity_at' => now()])->save();
        goesSilent(seconds: 3600);
        app(LostServers::class)->sweep();
        returns();

        app(ThreadDriver::class)->tick();
        app(ThreadDriver::class)->tick();

        expect($run->fresh()->only('turn_state', 'restart_count'))->toBe(['turn_state' => TurnState::Running, 'restart_count' => 0])
            ->and($thread->fresh()->runner_state)->toBe(RunnerState::Busy)
            ->and(saidToRunners($thread, 'start_runner'))->toBe([]);
    });

    test('a turn whose broker restarted is resumed as after any lost runner', function (): void {
        [$thread, $run] = busyThreadOn();
        $thread->forceFill(['runner_state' => RunnerState::None, 'runner_restart_at' => now()])->save();
        goesSilent();
        app(RunnerRecovery::class)->recoverDue();
        expect(saidToRunners($thread, 'start_runner'))->toBe([]);

        returns();
        $this->travel(6)->seconds();
        serverAnswers('runner-1');
        app(RunnerRecovery::class)->recoverDue();

        expect(saidToRunners($thread, 'start_runner'))->toHaveCount(1)
            ->and($run->fresh()->only('turn_state', 'restart_count'))->toBe(['turn_state' => TurnState::Running, 'restart_count' => 1]);
    });

    test('the button is refused and the thread goes on', function (): void {
        [$thread, $run] = busyThreadOn();
        goesSilent();
        app(LostServers::class)->sweep();
        returns();

        $this->actingAs($thread->creator ?? User::factory()->create())
            ->post(route('threads.rebuild-elsewhere', $thread))
            ->assertRedirect()->assertSessionHas('error');

        expect($thread->fresh()->only('blocked_reason', 'sandbox_host'))->toBe(['blocked_reason' => null, 'sandbox_host' => 'runner-1'])
            ->and($run->fresh()->turn_state)->toBe(TurnState::Running);
        Queue::assertNotPushed(RebuildElsewhereJob::class);
    });

    test('a server that answers between the press and the job keeps its sandbox', function (): void {
        [$thread] = busyThreadOn();
        goesSilent();
        app(LostServers::class)->sweep();
        $action = app(LostServers::class)->startRebuild($thread, null);
        returns();

        app()->call([new RebuildElsewhereJob($action->id), 'handle']);

        expect($action->fresh()->status)->toBe('failed')
            ->and($thread->fresh()->only('blocked_reason', 'sandbox_host', 'sandbox_container'))->toBe(['blocked_reason' => null, 'sandbox_host' => 'runner-1', 'sandbox_container' => "yak-thread-{$thread->id}"]);
        Queue::assertNotPushed(DeleteUnnamedSandboxJob::class);
    });
});

describe('the rebuild on another server', function (): void {
    test('it tries again while something holds the sandbox, and gives up after 15 minutes', function (): void {
        [$thread] = busyThreadOn();
        goesSilent();
        app(LostServers::class)->sweep();
        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), 3600);
        $lock->get();

        $action = rebuildsElsewhere($thread);

        // The first one is the press itself.
        Queue::assertPushed(RebuildElsewhereJob::class, 2);
        expect($action->status)->toBe('pending');

        $this->travel(16)->minutes();
        app()->call([new RebuildElsewhereJob($action->id), 'handle']);

        Queue::assertPushed(RebuildElsewhereJob::class, 2);
        expect($action->fresh()->only('status', 'message'))->toBe(['status' => 'failed', 'message' => 'Yak could not leave the lost server. Try again in a minute.'])
            ->and($thread->fresh()->sandbox_host)->toBe('runner-1');
    });

    test('the thread leaves the server, gets a new sandbox and runs its message once more', function (): void {
        [$thread, $run] = busyThreadOn();
        $oldUuid = $run->prompt_uuid;
        $token = app(AuthProxyPlaceholders::class)->issue($thread, $run->claudeAccount, '10.101.0.7');
        goesSilent();
        app(LostServers::class)->sweep();

        $action = rebuildsElsewhere($thread);
        $thread->refresh();
        $run->refresh();

        expect($action->status)->toBe('done')
            ->and($thread->only('blocked_reason', 'sandbox_host', 'sandbox_container', 'sandbox_state'))->toBe(['blocked_reason' => null, 'sandbox_host' => 'local', 'sandbox_container' => "yak-thread-{$thread->id}", 'sandbox_state' => ThreadSandboxState::Running])
            ->and($thread->left_sandbox_servers)->toHaveKey('runner-1')
            ->and(app(AuthProxyPlaceholders::class)->resolve($token, '10.101.0.7'))->toBeNull()
            ->and($run->turn_state)->toBe(TurnState::Running)
            ->and($run->prompt_uuid)->not->toBe($oldUuid)
            ->and(array_column(saidToRunners($thread, 'turn'), 'uuid'))->toBe([$run->prompt_uuid])
            ->and(ranFor('runner-1:'))->toBe([]);
        Queue::assertPushed(DeleteUnnamedSandboxJob::class, fn (DeleteUnnamedSandboxJob $job): bool => [$job->server, $job->container] === ['runner-1', "yak-thread-{$thread->id}"]);

        // The same job once more after a crash changes nothing.
        $action->forceFill(['status' => 'pending', 'finished_at' => null])->save();
        app()->call([new RebuildElsewhereJob($action->id), 'handle']);
        app(ThreadDriver::class)->tick();

        expect($action->fresh()->status)->toBe('done')
            ->and(saidToRunners($thread, 'turn'))->toHaveCount(1)
            ->and($thread->fresh()->sandbox_host)->toBe('local');
    });

    test('the runner on the main server counts, although a channel of the thread was still open there', function (): void {
        [$thread] = busyThreadOn();
        app(BrokerStreams::class)->register("threads:{$thread->id}");
        goesSilent();
        app(LostServers::class)->sweep();

        rebuildsElsewhere($thread);

        // The broker opened that channel before the thread left, so its runner has a lower number than the time of leaving.
        app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut("threads:{$thread->id}", 7, 1, ['type' => 'runner', 'event' => 'started']));
        expect($thread->fresh()->only('sandbox_host', 'runner_generation'))->toBe(['sandbox_host' => 'local', 'runner_generation' => 7]);
    });

    test('the files that the prompt names are copied into the new sandbox', function (): void {
        Storage::fake('artifacts');
        [$thread, $run] = busyThreadOn();
        $file = TaskAttachment::factory()->create(['yak_task_id' => $run->yak_task_id, 'original_name' => 'shot.png']);
        $foreign = TaskAttachment::factory()->create(['original_name' => 'secret.png']);
        foreach ([$file, $foreign] as $attachment) {
            File::ensureDirectoryExists(dirname($attachment->absolutePath()));
            File::put($attachment->absolutePath(), 'png');
        }
        $run->update(['prompt' => "Do it\n\n- `/home/yak/attachments/{$file->id}/shot.png`\n- `/home/yak/attachments/{$foreign->id}/secret.png`"]);
        goesSilent();
        app(LostServers::class)->sweep();

        rebuildsElsewhere($thread);

        expect($run->fresh()->turn_state)->toBe(TurnState::Running)
            ->and(implode("\n", ranFor('base64 -d')))->toContain("/home/yak/attachments/{$file->id}/shot.png")->not->toContain('secret.png');
    });

    test('a second press joins the pending one', function (): void {
        [$thread] = busyThreadOn();
        goesSilent();
        app(LostServers::class)->sweep();

        $first = app(LostServers::class)->startRebuild($thread, null);
        $second = app(LostServers::class)->startRebuild($thread, null);

        // Also once the thread has left the server.
        app(ThreadSandbox::class)->abandon($thread);
        $third = app(LostServers::class)->startRebuild($thread->fresh(), null);

        expect($second->is($first))->toBeTrue()->and($third->is($first))->toBeTrue();
        Queue::assertPushed(RebuildElsewhereJob::class, 1);
    });

    test('a sandbox is never given up while its server answers', function (): void {
        [$thread] = busyThreadOn();

        expect(fn () => app(ThreadSandbox::class)->abandon($thread))->toThrow(ThreadActionRefused::class);
        expect($thread->fresh()->sandbox_container)->toBe("yak-thread-{$thread->id}");
    });

    test('the placeholder of the old sandbox is dead, also for a new one with the same name and address', function (): void {
        [$thread, $run] = busyThreadOn();
        $placeholder = app(AuthProxyPlaceholders::class)->issue($thread, $run->claudeAccount, '10.101.0.7');
        $row = $thread->only('sandbox_host', 'sandbox_container', 'sandbox_ip', 'sandbox_state');
        expect(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.101.0.7'))->not->toBeNull();
        goesSilent();

        app(ThreadSandbox::class)->abandon($thread);
        $thread->refresh()->forceFill($row)->save();

        expect(app(AuthProxyPlaceholders::class)->resolve($placeholder, '10.101.0.7'))->toBeNull();
    });

    test('the new sandbox does not go to the server that was given up, also when it just came back', function (): void {
        [$thread] = busyThreadOn();
        goesSilent();
        app(ThreadSandbox::class)->abandon($thread);
        $this->travel(11)->seconds();
        returns();

        app(ThreadTurns::class)->resumeWaiting();

        expect($thread->fresh()->sandbox_host)->toBe('local');
    });

    test('a job that stopped after the thread got its new sandbox lets the waiting turn go on', function (bool $hasTurn): void {
        [$thread, $run] = busyThreadOn();
        $hasTurn || $run->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
        goesSilent();
        app(LostServers::class)->sweep();
        $action = app(LostServers::class)->startRebuild($thread, null);
        app(ThreadSandbox::class)->abandon($thread);
        app(ThreadSandbox::class)->ensureAwake($thread->refresh());
        expect($thread->fresh()->sandbox_host)->toBe('local');

        app()->call([new RebuildElsewhereJob($action->id), 'handle']);

        expect($action->fresh()->status)->toBe('done')
            ->and($thread->fresh()->only('blocked_reason', 'sandbox_host'))->toBe(['blocked_reason' => null, 'sandbox_host' => 'local'])
            ->and(saidToRunners($thread, 'turn'))->toHaveCount($hasTurn ? 1 : 0);
        Queue::assertNotPushed(RetryThreadRestoreJob::class);
    })->with([true, false]);

    test('a turn that another worker starts right now is waited for', function (): void {
        [$thread, $run] = busyThreadOn();
        $run->forceFill(['turn_state' => TurnState::Pending, 'agent_started_at' => null])->save();
        goesSilent();
        app(LostServers::class)->sweep();
        $starting = Cache::lock("thread-turns:advance:{$run->id}", 60);
        $starting->get();

        expect(rebuildsElsewhere($thread)->status)->toBe('pending')
            ->and($thread->fresh()->sandbox_host)->toBe('runner-1');

        $starting->release();
        app()->call([Queue::pushed(RebuildElsewhereJob::class)->last(), 'handle']);
        expect($thread->fresh()->sandbox_host)->toBe('local')
            ->and(saidToRunners($thread, 'turn'))->toHaveCount(1);
    });

    test('a sandbox in use is waited for', function (): void {
        [$thread] = busyThreadOn();
        goesSilent();
        app(LostServers::class)->sweep();
        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), 60);
        $lock->get();

        expect(rebuildsElsewhere($thread)->status)->toBe('pending')
            ->and($thread->fresh()->sandbox_host)->toBe('runner-1');
        Queue::assertPushed(RebuildElsewhereJob::class, 2);
    });

    test('a message sent into the turn waits for Claude again', function (): void {
        [$thread, $run] = busyThreadOn();
        $steer = waitingMessage($thread, ['mode' => SteeringMode::Steer, 'delivered_at' => now()]);
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Started, 'pending_steering_message_id' => $steer->id]);
        goesSilent();
        app(LostServers::class)->sweep();

        rebuildsElsewhere($thread);

        expect(PendingSteeringMessage::queuedRequestsFor($thread)->pluck('id')->all())->toBe([$steer->id])
            ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->pluck('uuid')->all())->toBe([$run->fresh()->prompt_uuid]);
    });

    test('a turn with a step that waits for a person ends, and nothing is sent again', function (): void {
        [$thread, $run] = busyThreadOn();
        StepHold::factory()->create(['thread_id' => $thread->id]);
        $uuid = $run->prompt_uuid;
        goesSilent();
        app(LostServers::class)->sweep();

        expect(rebuildsElsewhere($thread)->status)->toBe('done');
        app(ThreadDriver::class)->tick();

        expect($run->fresh()->only('turn_state', 'prompt_uuid'))->toBe(['turn_state' => TurnState::Interrupted, 'prompt_uuid' => $uuid])
            ->and($thread->fresh()->runner_state)->toBe(RunnerState::None)
            ->and(StepHold::isOpenIn($thread->id))->toBeTrue()
            ->and(saidToRunners($thread, 'turn'))->toBe([]);
    });

    test('all that share the sandbox leave with it', function (): void {
        [$parent] = busyThreadOn();
        [$child, $childRun] = busyThreadOn(attributes: ['sandbox_container' => $parent->sandbox_container, 'parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Research]);
        $token = app(AuthProxyPlaceholders::class)->issue($child, $childRun->claudeAccount, '10.101.0.7');
        goesSilent();
        app(LostServers::class)->sweep();

        app(ThreadSandbox::class)->abandon($parent);

        expect($child->fresh()->only('sandbox_host', 'sandbox_container', 'sandbox_state'))->toBe(['sandbox_host' => null, 'sandbox_container' => null, 'sandbox_state' => ThreadSandboxState::Destroyed])
            ->and($childRun->fresh()->turn_state)->toBe(TurnState::Pending)
            ->and(app(AuthProxyPlaceholders::class)->resolve($token, '10.101.0.7'))->toBeNull();
    });

    test('it waits in the normal line while no other server has a place', function (): void {
        config(['yak.threads.awake_cap' => 1]);
        Thread::factory()->create(['sandbox_container' => 'yak-thread-busy', 'sandbox_state' => ThreadSandboxState::Running]);
        [$thread, $run] = busyThreadOn();
        goesSilent();
        app(LostServers::class)->sweep();

        rebuildsElsewhere($thread);

        expect($thread->fresh()->only('blocked_reason', 'sandbox_host'))->toBe(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'sandbox_host' => null])
            ->and($run->fresh()->turn_state)->toBe(TurnState::WaitingForSandbox)
            ->and(saidToRunners($thread, 'turn'))->toBe([]);

        Thread::query()->where('sandbox_container', 'yak-thread-busy')->update(['sandbox_state' => ThreadSandboxState::Stopped]);
        app(ThreadTurns::class)->resumeWaiting();

        expect($thread->fresh()->only('blocked_reason', 'sandbox_host'))->toBe(['blocked_reason' => null, 'sandbox_host' => 'local'])
            ->and(saidToRunners($thread, 'turn'))->toHaveCount(1);
    });
});

test('a thread on a server that never comes back can be deleted with its sub-threads, also one that is closed or holds private work', function (ThreadStatus $status): void {
    [$thread] = busyThreadOn(attributes: ['status' => $status, 'visibility' => ThreadVisibility::Private, 'unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]);
    $child = ['parent_thread_id' => $thread->id, 'root_thread_id' => $thread->id];
    [$research] = busyThreadOn(attributes: [...$child, 'kind' => ThreadKind::Research, 'sandbox_container' => $thread->sandbox_container]);
    [$implement] = busyThreadOn(attributes: [...$child, 'kind' => ThreadKind::Implement]);
    $containers = [$thread->sandbox_container, $implement->sandbox_container];
    goesSilent();
    test()->commands = [];

    app(ThreadDeleter::class)->delete($thread);

    expect(Thread::query()->withoutGlobalScopes()->whereKey([$thread->id, $research->id, $implement->id])->count())->toBe(0)
        ->and(ranFor('runner-1:'))->toBe([]);

    foreach ($containers as $container) {
        Queue::assertPushed(DeleteUnnamedSandboxJob::class, fn (DeleteUnnamedSandboxJob $job): bool => $job->server === 'runner-1' && $job->container === $container);
    }
})->with([ThreadStatus::Open, ThreadStatus::Closed]);

describe('what the old sandbox leaves behind', function (): void {
    /** @return list<string> the tokens that GitHub was asked to end */
    function endedTokens(): array
    {
        return Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE')
            ->map(fn (array $pair): string => substr($pair[0]->header('Authorization')[0], 7))->values()->all();
    }

    function gitHubGivesTokens(): void
    {
        config()->set('yak.channels.github', ['app_id' => '999', 'private_key' => testRsaKey(), 'installation_id' => 42] + (array) config('yak.channels.github'));
        $minted = 0;
        Http::fake([
            'api.github.com/installation/token' => fn () => Http::response('', test()->revokes ? 204 : 503),
            'api.github.com/app/installations/42/access_tokens' => function (Request $request) use (&$minted) {
                return Http::response(isset($request['repositories'])
                    ? ['token' => 'ghs_' . ++$minted, 'repository_selection' => 'selected', 'repositories' => array_map(fn (string $name): array => ['name' => $name], $request['repositories']), 'permissions' => $request['permissions']]
                    : ['token' => 'ghs_installation', 'expires_at' => now()->addHour()->toIso8601String()], 201);
            },
            'api.github.com/app/installations/42' => Http::response(['account' => ['login' => 'acme'], 'permissions' => ['contents' => 'write', 'metadata' => 'read']]),
            'api.github.com/installation/repositories*' => Http::response(['total_count' => 2, 'repositories' => array_map(fn (string $name): array => ['id' => crc32($name), 'full_name' => "acme/{$name}", 'name' => $name, 'default_branch' => 'main', 'clone_url' => "https://github.com/acme/{$name}.git", 'private' => true], ['widgets', 'gadgets'])]),
        ]);
    }

    test('its GitHub tokens end before the thread lets go of it, those for its extra repositories too', function (): void {
        $this->revokes = true;
        gitHubGivesTokens();
        // Another name makes the visibility unknown.
        $this->repository->forceFill(['github_full_name' => 'acme/widgets'])->saveQuietly();
        Repository::factory()->create(['slug' => 'gadgets', 'github_full_name' => 'acme/gadgets', 'github_visibility' => GitHubVisibility::Private]);
        [$thread] = busyThreadOn();
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'widgets']);
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'gadgets', 'role' => RepositoryRole::Changes, 'branch' => 'yak/work']);
        app(ThreadGitHubCredentials::class)->install($thread);
        goesSilent();
        $this->commands = [];
        $hostAtRevoke = [];
        Http::globalRequestMiddleware(function ($request) use ($thread, &$hostAtRevoke) {
            if ($request->getMethod() === 'DELETE') {
                $hostAtRevoke[] = $thread->fresh()->sandbox_host;
            }

            return $request;
        });

        app(ThreadSandbox::class)->abandon($thread);

        $given = Http::recorded(fn (Request $request): bool => isset($request['repositories']));
        expect($given->first()[0]['repositories'])->toEqualCanonicalizing(['widgets', 'gadgets'])
            ->and(endedTokens())->toEqualCanonicalizing(['ghs_1', 'ghs_2'])
            ->and($hostAtRevoke)->toBe(['runner-1', 'runner-1'])
            ->and($this->commands)->toBe([]);
        Queue::assertNotPushed(EndLostSandboxTokensJob::class);
    });

    test('a token that GitHub does not end now is ended by a job, and never one of the new sandbox', function (): void {
        $this->revokes = false;
        gitHubGivesTokens();
        $this->repository->forceFill(['github_full_name' => 'acme/widgets'])->saveQuietly();
        [$thread] = busyThreadOn();
        app(ThreadGitHubCredentials::class)->install($thread);
        goesSilent();
        app(LostServers::class)->sweep();

        expect(rebuildsElsewhere($thread)->status)->toBe('done')
            ->and($thread->fresh()->sandbox_host)->toBe('local');
        $job = Queue::pushed(EndLostSandboxTokensJob::class)->sole();
        expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class);

        $this->revokes = true;
        $before = count(endedTokens());
        app()->call([$job, 'handle']);

        expect(array_slice(endedTokens(), $before))->toEqualCanonicalizing(['ghs_1', 'ghs_2']);
    });

    test('they stay valid when the sandbox may not go', function (): void {
        $this->revokes = true;
        gitHubGivesTokens();
        $this->repository->forceFill(['github_full_name' => 'acme/widgets'])->saveQuietly();
        [$thread] = busyThreadOn(attributes: ['visibility' => ThreadVisibility::Private, 'unpushed_commits_error' => 'The push failed']);
        app(ThreadGitHubCredentials::class)->install($thread);
        goesSilent();

        expect(fn () => app(ThreadSandbox::class)->abandon($thread))->toThrow(ThreadActionRefused::class, 'The only copy is on runner-1.')
            ->and(endedTokens())->toBe([]);
    });

    test('the failed push of work that is gone does not count for the new sandbox', function (string $error): void {
        $owner = User::factory()->create();
        [$thread] = busyThreadOn(attributes: ['owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id, 'unpushed_commits_error' => $error, 'unpushed_commits_attempts' => 3, 'unpushed_commits_at' => now(), 'visibility' => ThreadVisibility::Private]);
        [$child] = busyThreadOn(attributes: ['sandbox_container' => $thread->sandbox_container, 'parent_thread_id' => $thread->id, 'root_thread_id' => $thread->id, 'kind' => ThreadKind::Research, 'unpushed_commits_error' => $error]);
        Cache::put("wip-preserver:failure:{$thread->id}", ['text' => 'The push failed', 'pushed' => [0 => null]], 3600);
        goesSilent();

        app(ThreadSandbox::class)->abandon($thread, $owner);

        expect($thread->fresh()->only('unpushed_commits_error', 'unpushed_commits_attempts', 'unpushed_commits_at'))->toBe(['unpushed_commits_error' => null, 'unpushed_commits_attempts' => 0, 'unpushed_commits_at' => null])
            ->and($child->fresh()->unpushed_commits_error)->toBeNull()
            ->and(WipPreserver::lastFailure($thread))->toBeNull()
            ->and(ThreadPublishGuard::hasHeldWork($thread->fresh()))->toBeFalse();
    })->with(['The push failed', ThreadPublishGuard::HELD_MESSAGE]);
});

describe('the button', function (): void {
    test('it belongs to people who may write in the thread, and starts nothing in the request', function (): void {
        [$thread] = busyThreadOn(attributes: ['visibility' => ThreadVisibility::Team]);
        goesSilent();
        app(LostServers::class)->sweep();
        $writes = User::factory()->create();
        $reads = User::factory()->create();
        app()->instance(ThreadAccess::class, tap(Mockery::mock(ThreadAccess::class)->makePartial(), fn ($access) => $access->shouldReceive('canDrive')->andReturnUsing(fn (?User $user): bool => $user?->is($writes) === true)));

        $this->actingAs($reads)->post(route('threads.rebuild-elsewhere', $thread))->assertSessionHas('error');
        Queue::assertNotPushed(RebuildElsewhereJob::class);

        $this->commands = [];
        $this->actingAs($writes)->post(route('threads.rebuild-elsewhere', $thread))->assertRedirect()->assertSessionMissing('error');
        $this->actingAs($writes)->post(route('threads.rebuild-elsewhere', $thread))->assertRedirect()->assertSessionMissing('error');

        Queue::assertPushed(RebuildElsewhereJob::class, 1);
        expect($this->commands)->toBe([])
            ->and($thread->fresh()->sandbox_host)->toBe('runner-1');
    });

    test('somebody who cannot see the thread finds nothing', function (): void {
        [$thread] = busyThreadOn(attributes: ['visibility' => ThreadVisibility::Private]);

        $this->actingAs(User::factory()->create())->post(route('threads.rebuild-elsewhere', $thread))->assertNotFound();
    });
});

describe('the only copy of the work of a private thread', function (): void {
    beforeEach(function (): void {
        $this->owner = User::factory()->create(['name' => 'Ada Lovelace']);
        $this->private = ['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->owner->id, 'created_by_user_id' => $this->owner->id];
    });

    test('is what the last saved push and the published branch do not have', function (Closure $attributes, bool $isSaving, bool $isOnlyCopy): void {
        [$thread, $run] = busyThreadOn(attributes: [...$this->private, ...$attributes()]);

        if ($isSaving) {
            $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now(), 'saving_since' => now()])->save();
        }

        expect(app(LostServers::class)->holdsOnlyCopy($thread->refresh()))->toBe($isOnlyCopy);
    })->with([
        'commits held back' => [fn () => ['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE], false, true],
        'a push that failed after the owner agreed' => [fn () => ['unpushed_commits_error' => 'The push failed', 'publish_acknowledged_at' => now()], false, true],
        'a finished turn that waits to be saved' => [fn () => [], true, true],
        'nothing but a turn that runs again' => [fn () => [], false, false],
        'a thread of the team' => [fn () => ['visibility' => ThreadVisibility::Team, 'unpushed_commits_error' => 'The push failed'], false, false],
    ]);

    test('is also what a stopped or failed turn left behind after the last save', function (TurnState $state, int $savedMinutesAgo, bool $isOnlyCopy): void {
        [$thread, $run] = busyThreadOn(attributes: [...$this->private, 'work_saved_at' => now()->subMinutes($savedMinutesAgo)]);
        $run->forceFill(['turn_state' => $state, 'agent_started_at' => now()->subMinutes(20), 'finished_at' => now()->subMinutes(10), 'completion_dispatched_at' => now()])->save();

        expect(app(LostServers::class)->holdsOnlyCopy($thread->refresh()))->toBe($isOnlyCopy);

        // A person gave that sandbox up, so nothing of the turn is in the new one.
        $thread->forceFill(['left_sandbox_servers' => ['runner-1' => now()->getTimestamp()]])->save();
        expect(app(LostServers::class)->holdsOnlyCopy($thread->refresh()))->toBeFalse();
    })->with([
        'stopped by a person' => [TurnState::Interrupted, 30, true],
        'stopped by the guard' => [TurnState::StoppedByGuard, 30, true],
        'failed' => [TurnState::Failed, 30, true],
        'saved since' => [TurnState::Interrupted, 5, false],
        'completed' => [TurnState::Completed, 30, false],
    ]);

    test('the notice says so, and names the owner to everybody else', function (): void {
        [$thread] = busyThreadOn(attributes: [...$this->private, 'unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]);
        goesSilent();
        app(LostServers::class)->sweep();
        $thread->refresh();
        $warning = 'This thread has work that is not published. The only copy is on runner-1. If you rebuild, that work is lost.';

        $mine = ThreadNoticeData::for($thread, $this->owner);
        $others = ThreadNoticeData::for($thread, User::factory()->create());

        expect($mine['body'])->toEndWith("this thread continues by itself. {$warning}")
            ->and($mine['server'])->toMatchArray(['holdsOnlyCopy' => true, 'onlyOwner' => null])
            ->and($others['body'])->toEndWith("{$warning} Only Ada can rebuild it.")
            ->and($others['server'])->toMatchArray(['holdsOnlyCopy' => true, 'onlyOwner' => 'Ada']);
    });

    test('goes only when the owner says that it may', function (): void {
        [$thread] = busyThreadOn(attributes: [...$this->private, 'unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]);
        [$child] = busyThreadOn(attributes: ['sandbox_container' => $thread->sandbox_container, 'parent_thread_id' => $thread->id, 'root_thread_id' => $thread->id, 'kind' => ThreadKind::Research]);
        goesSilent();
        app(LostServers::class)->sweep();
        $driver = User::factory()->create();
        $thread->shares()->create(['user_id' => $driver->id]);

        foreach ([$thread, $child] as $page) {
            $this->actingAs($this->owner)->post(route('threads.rebuild-elsewhere', $page))
                ->assertSessionHas('error', 'This thread has work that is not published. The only copy is on runner-1. If you rebuild, that work is lost.');
            $this->actingAs($driver)->post(route('threads.rebuild-elsewhere', $page), ['loses_unpublished_work' => true])
                ->assertSessionHas('error', 'Only Ada can rebuild it.');
        }

        Queue::assertNotPushed(RebuildElsewhereJob::class);

        $this->actingAs($this->owner)->post(route('threads.rebuild-elsewhere', $thread), ['loses_unpublished_work' => true])->assertSessionMissing('error');
        Queue::assertPushed(RebuildElsewhereJob::class, 1);
    });
});

describe('the last check before the only copy goes', function (): void {
    beforeEach(function (): void {
        $this->owner = User::factory()->create(['name' => 'Ada Lovelace']);
        [$this->thread, $this->run] = busyThreadOn(attributes: ['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->owner->id, 'created_by_user_id' => $this->owner->id, 'publish_acknowledged_at' => now()]);
        goesSilent();
        app(LostServers::class)->sweep();
        $this->finish = function (ActionRun $action): ActionRun {
            app()->call([new RebuildElsewhereJob($action->id), 'handle']);

            return $action->refresh();
        };
    });

    test('work that shows up between the press and the job stays, unless its owner had confirmed', function (bool $isOwner, bool $isConfirmed, bool $goes): void {
        $action = app(LostServers::class)->startRebuild($this->thread, $isOwner ? $this->owner : User::factory()->create(), $isConfirmed);
        $this->thread->update(['unpushed_commits_error' => 'The push failed']);

        $action = ($this->finish)($action);

        expect($action->status)->toBe($goes ? 'done' : 'failed')
            ->and($action->message)->toBe($goes ? null : 'This thread has work that is not published. The only copy is on runner-1. If you rebuild, that work is lost.')
            ->and($this->thread->fresh()->sandbox_host)->toBe($goes ? 'local' : 'runner-1');
    })->with(['the owner confirmed' => [true, true, true], 'the owner did not' => [true, false, false], 'somebody else confirmed' => [false, true, false]]);

    test('work that shows up while the job gives the sandbox up stays too', function (): void {
        $action = app(LostServers::class)->startRebuild($this->thread, $this->owner);
        // The last step before the rows change.
        $this->instance(SandboxPlacement::class, tap(Mockery::mock(app(SandboxPlacement::class))->makePartial(), fn ($placement) => $placement->shouldReceive('avoid')->andReturnUsing(function (): void {
            $this->thread->update(['unpushed_commits_error' => 'The push failed']);
        })));

        expect(($this->finish)($action)->status)->toBe('failed')
            ->and($this->thread->fresh()->only('sandbox_host', 'unpushed_commits_error'))->toBe(['sandbox_host' => 'runner-1', 'unpushed_commits_error' => 'The push failed']);
    });

    test('an automation never goes on with it', function (): void {
        $this->thread->update(['automation_run_id' => AutomationRun::factory()->create()->id]);
        $this->travel(10)->minutes();
        app(LostServers::class)->sweep();
        $this->thread->update(['unpushed_commits_error' => 'The push failed']);

        app()->call([Queue::pushed(RebuildElsewhereJob::class)->sole(), 'handle']);
        app(LostServers::class)->sweep();

        expect($this->thread->fresh()->sandbox_host)->toBe('runner-1');
        Queue::assertPushed(RebuildElsewhereJob::class, 1);
    });

    test('an automation never rebuilds a private thread that waits for its owner, also when nobody saw work in it', function (bool $isAgreed, int $rebuilds): void {
        $this->thread->update(['automation_run_id' => AutomationRun::factory()->create()->id, 'publish_acknowledged_at' => $isAgreed ? now() : null]);
        $this->travel(10)->minutes();

        app(LostServers::class)->sweep();

        expect(app(LostServers::class)->holdsOnlyCopy($this->thread->refresh()))->toBeFalse();
        Queue::assertPushed(RebuildElsewhereJob::class, $rebuilds);
    })->with(['the owner agreed' => [true, 1], 'the owner did not' => [false, 0]]);

    test('the work of a sub-thread in the same sandbox counts too', function (): void {
        [$child] = busyThreadOn(attributes: ['sandbox_container' => $this->thread->sandbox_container, 'parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id, 'kind' => ThreadKind::Research, 'unpushed_commits_error' => 'The push failed']);
        $lost = app(LostServers::class);

        expect($lost->holdsOnlyCopy($this->thread))->toBeTrue()
            ->and($lost->mayGiveUpOnlyCopy($this->thread, $this->owner))->toBeTrue()
            ->and($lost->mayGiveUpOnlyCopy($this->thread, User::factory()->create()))->toBeFalse()
            ->and(ThreadNoticeData::for($child, $this->owner)['server']['holdsOnlyCopy'])->toBeTrue();
        $this->actingAs($this->owner)->post(route('threads.rebuild-elsewhere', $this->thread))->assertSessionHas('error');
    });

    test('a sandbox whose tokens somebody writes right now is waited for', function (): void {
        $writing = Cache::lock("thread-git-token:{$this->thread->id}", 60);
        $writing->get();

        expect(($this->finish)(app(LostServers::class)->startRebuild($this->thread, $this->owner))->status)->toBe('pending')
            ->and($this->thread->fresh()->sandbox_host)->toBe('runner-1');
        Queue::assertPushed(RebuildElsewhereJob::class, 2);
    });
});

describe('what the old server says later', function (): void {
    test('a turn that waited for Claude there starts over without the wait', function (): void {
        [$thread, $run] = busyThreadOn(attributes: ['runner_state' => RunnerState::None]);
        $run->update(['claude_wait' => ['cause' => 'overloaded', 'since' => now()->toIso8601String(), 'waits' => 1, 'retryAt' => now()->addMinutes(5)->toIso8601String()]]);
        goesSilent();
        app(LostServers::class)->sweep();

        app(ThreadSandbox::class)->abandon($thread);

        expect($run->fresh()->only('turn_state', 'claude_wait'))->toBe(['turn_state' => TurnState::Pending, 'claude_wait' => null]);
    });

    test('its lines change nothing, on another server and with a new sandbox there', function (string $newServer): void {
        [$thread, $run] = busyThreadOn();
        goesSilent();
        app(LostServers::class)->sweep();
        app(ThreadSandbox::class)->abandon($thread);
        returns();
        $streams = app(BrokerStreams::class);
        $late = fn () => app(ThreadDriver::class)->handle($streams->pushOut("threads:{$thread->id}@runner-1", 1000, 6, ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'Done']));

        $late();
        expect($run->fresh()->turn_state)->toBe(TurnState::Pending);

        $thread->refresh()->forceFill(['sandbox_host' => $newServer, 'sandbox_container' => "yak-thread-{$thread->id}", 'sandbox_ip' => '10.101.0.8', 'sandbox_state' => ThreadSandboxState::Running])->save();
        $before = $thread->fresh()->getAttributes();
        $late();
        expect($thread->fresh()->getAttributes())->toBe($before);

        app(ThreadCommands::class)->startRunner($thread->refresh(), $run->claudeAccount, null, '');
        $before = $thread->fresh()->getAttributes();
        $late();
        app(ThreadDriver::class)->handle($streams->pushOut("threads:{$thread->id}@runner-1", 1000, 7, ['type' => 'broker', 'event' => 'exited'], fromBroker: true));
        expect($thread->fresh()->getAttributes())->toBe($before)
            ->and($run->fresh()->finished_at)->toBeNull();

        // The new runner is heard.
        $generation = $newServer === 'local' ? 1 : now()->addMinute()->getTimestamp();
        app(ThreadDriver::class)->handle($streams->pushOut(ThreadChannel::for($thread), $generation, 1, ['type' => 'runner', 'event' => 'started']));
        expect($thread->fresh()->runner_generation)->toBe($generation);
    })->with(['local', 'runner-1']);
});

describe('a thread of an automation', function (): void {
    test('it moves by itself after ten minutes', function (int $seconds, int $jobs): void {
        [$thread] = busyThreadOn(attributes: ['automation_run_id' => AutomationRun::factory()->create()->id]);
        goesSilent(seconds: $seconds);

        app(LostServers::class)->sweep();
        app(LostServers::class)->sweep();

        Queue::assertPushed(RebuildElsewhereJob::class, $jobs);
    })->with([[590, 0], [610, 1]]);

    test('a thread of a person never does, nor one with private work that nobody saw', function (Closure $attributes): void {
        busyThreadOn(attributes: $attributes());
        goesSilent(seconds: 7200);

        app(LostServers::class)->sweep();

        Queue::assertNotPushed(RebuildElsewhereJob::class);
    })->with([
        'of a person' => [fn (): array => []],
        'private work whose push failed' => [fn (): array => ['automation_run_id' => AutomationRun::factory()->create()->id, 'visibility' => ThreadVisibility::Private, 'publish_acknowledged_at' => now(), 'unpushed_commits_error' => 'The push failed']],
        'private work held back' => [fn (): array => ['automation_run_id' => AutomationRun::factory()->create()->id, 'visibility' => ThreadVisibility::Private, 'unpushed_commits_error' => 'held']],
    ]);
});

describe('a finished turn whose changes were not pushed yet', function (): void {
    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: Thread, 1: TaskRun}
     */
    function unsavedTurn(array $attributes = []): array
    {
        [$thread, $run] = busyThreadOn(attributes: $attributes);
        $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now(), 'saving_since' => now(), 'completion_dispatched_at' => now()])->save();

        return [$thread, $run];
    }

    /** @return list<string> what the thread says is lost: the server that each line names */
    function lostChangesLines(Thread $thread): array
    {
        return ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->get()
            ->where('payload.kind', 'changes.lost')->pluck('payload.text')->values()->all();
    }

    test('its task ends as failed with the reason, and the thread says so', function (bool $isOfAutomation): void {
        [$thread, $run] = unsavedTurn($isOfAutomation ? ['automation_run_id' => AutomationRun::factory()->create()->id] : []);
        goesSilent(seconds: 610);
        $finisher = (new FinishRunYakTurnJob($run->id))->withFakeQueueInteractions();
        app()->call([$finisher, 'handle']);
        $finisher->assertReleased(60);
        expect(lostChangesLines($thread))->toBe([]);

        if ($isOfAutomation) {
            app(LostServers::class)->sweep();
            app()->call([Queue::pushed(RebuildElsewhereJob::class)->sole(), 'handle']);
        } else {
            rebuildsElsewhere($thread);
        }

        app()->call([Queue::pushed(RetryThreadRestoreJob::class)->sole()->withFakeQueueInteractions(), 'handle']);
        $this->commands = [];
        app()->call([(new FinishRunYakTurnJob($run->id))->withFakeQueueInteractions(), 'handle']);

        expect(lostChangesLines($thread))->toBe(['runner-1'])
            ->and($run->task->fresh()->status)->toBe(TaskStatus::Failed)
            ->and($run->task->fresh()->error_log)->toBe('The changes of the last turn were on runner-1. That server stopped answering, so they are lost.')
            ->and($run->fresh()->only('turn_state', 'saving_since'))->toBe(['turn_state' => TurnState::Completed, 'saving_since' => null])
            ->and($thread->fresh()->unpushed_commits_error)->toBeNull()
            ->and(ranFor('git push'))->toBe([])
            ->and(saidToRunners($thread, 'turn'))->toBe([]);
    })->with(['a person rebuilds' => [false], 'an automation rebuilds' => [true]]);

    test('its task ends as failed too when the container went away without Yak', function (bool $isFoundEarlier): void {
        [$thread, $run] = unsavedTurn(['last_activity_at' => now()]);
        $this->failsWith = ['incus info' => 'Error: Instance not found'];

        if ($isFoundEarlier) {
            app(ThreadSandbox::class)->ensureAwake($thread);
        }

        app()->call([(new FinishRunYakTurnJob($run->id))->withFakeQueueInteractions(), 'handle']);

        expect($run->task->fresh()->only('status', 'error_log'))->toBe(['status' => TaskStatus::Failed, 'error_log' => 'The changes of the last turn were in a sandbox on runner-1. That sandbox is gone, so they are lost.'])
            ->and(lostChangesLines($thread))->toBe(['runner-1'])
            ->and($run->fresh()->saving_since)->toBeNull()
            ->and(ranFor('git push'))->toBe([]);
    })->with(['the finisher finds out' => [false], 'a wake before it found out' => [true]]);

    test('the thread says so too when the push had failed, and says nothing when all was saved', function (?string $error, array $lines): void {
        [$thread, $run] = unsavedTurn(['unpushed_commits_error' => $error]);
        $run->forceFill(['saving_since' => null])->save();
        goesSilent();

        app(ThreadSandbox::class)->abandon($thread);

        expect(lostChangesLines($thread))->toBe($lines);
    })->with([['The push failed', ['runner-1']], [null, []]]);

    test('a turn that ends in the new sandbox finishes as always', function (): void {
        [$thread, $run] = busyThreadOn();
        goesSilent();
        app(LostServers::class)->sweep();
        rebuildsElsewhere($thread);
        $this->travel(1)->minutes();
        $run->refresh()->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now(), 'saving_since' => now()])->save();

        expect(LostServers::lostChangesSentence($run))->toBeNull();
    });
});

describe('a research sub-thread that works in the sandbox of its parent', function (): void {
    /**
     * An idle parent, and a sub-thread in the middle of a turn in the same sandbox.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: Thread, 1: Thread, 2: TaskRun}
     */
    function parentWithBusyResearch(array $attributes = []): array
    {
        $parent = Thread::factory()->create(['repo' => 'widgets', 'branch' => 'yak/work', 'claude_account_id' => ClaudeAccount::factory()->create()->id]);
        $sandbox = ['sandbox_host' => 'runner-1', 'sandbox_container' => "yak-thread-{$parent->id}", 'sandbox_ip' => '10.101.0.7', 'sandbox_state' => ThreadSandboxState::Running];
        $parent->forceFill([...$sandbox, ...$attributes])->save();
        [$child, $run] = busyThreadOn(attributes: [...$sandbox, 'parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Research]);

        return [$parent->refresh(), $child, $run];
    }

    test('an automation whose main thread is idle rebuilds for it', function (): void {
        [$parent, $child, $run] = parentWithBusyResearch(['automation_run_id' => AutomationRun::factory()->create()->id]);
        goesSilent(seconds: 610);

        app(LostServers::class)->sweep();

        expect($parent->fresh()->blocked_reason)->toBe(ThreadBlockReason::ServerUnreachable)
            ->and($child->fresh()->blocked_reason)->toBeNull();
        $job = Queue::pushed(RebuildElsewhereJob::class)->sole();
        app()->call([$job, 'handle']);

        expect(ActionRun::query()->findOrFail($job->actionRunId)->subject_id)->toBe($parent->id)
            ->and($child->fresh()->sandbox_host)->toBeNull()
            ->and($run->fresh()->turn_state)->toBe(TurnState::Pending);
    });

    test('an idle main thread is blocked and rebuilds for a sub-thread that still waits to start from its sandbox', function (array $child, bool $isBlocked): void {
        [$parent] = parentWithBusyResearch(['automation_run_id' => AutomationRun::factory()->create()->id]);
        TaskRun::query()->update(['turn_state' => TurnState::Completed]);
        Thread::factory()->child($parent)->create(['repo' => 'widgets', 'queued_for_slot_at' => now(), ...$child]);
        goesSilent(seconds: 610);

        app(LostServers::class)->sweep();

        expect($parent->fresh()->blocked_reason)->toBe($isBlocked ? ThreadBlockReason::ServerUnreachable : null);
        Queue::assertPushed(RebuildElsewhereJob::class, $isBlocked ? 1 : 0);
    })->with([
        'research' => [['kind' => ThreadKind::Research], true],
        'a copy of the sandbox' => [['kind' => ThreadKind::Implement], true],
        'its own pull request, which starts elsewhere' => [['kind' => ThreadKind::Implement, 'opens_pull_request' => true], false],
        'it does not wait' => [['kind' => ThreadKind::Implement, 'queued_for_slot_at' => null], false],
        'it is closed' => [['kind' => ThreadKind::Implement, 'status' => ThreadStatus::Closed], false],
    ]);

    test('the saved work in its notice is that of the thread the sandbox belongs to', function (): void {
        [$parent, $child] = parentWithBusyResearch(['work_saved_at' => now()->subHour()]);
        $child->update(['work_saved_at' => null]);
        goesSilent();
        app(LostServers::class)->sweep();

        expect(ThreadNoticeData::for($child->fresh())['server']['savedAt'])->toBe($parent->fresh()->work_saved_at->toIso8601String());
    });

    test('the task of a sub-thread is not ended as lost while the server of its parent is silent', function (): void {
        [$parent, , $run] = parentWithBusyResearch();
        goesSilent(seconds: 3600);
        app(LostServers::class)->sweep();

        $this->artisan('yak:reap-orphaned-tasks', ['--minutes' => 30])->assertSuccessful();
        expect($run->task->fresh()->status)->toBe(TaskStatus::Running)
            ->and($run->fresh()->turn_state)->toBe(TurnState::Running);

        // The same silence without a lost server is a dead worker.
        $parent->fresh()->update(['blocked_reason' => null]);
        $this->artisan('yak:reap-orphaned-tasks', ['--minutes' => 30])->assertSuccessful();
        expect($run->task->fresh()->status)->toBe(TaskStatus::Failed);
    });

    test('its first turn runs again in the new sandbox, with its worktree made again', function (): void {
        [$parent, $child, $run] = parentWithBusyResearch();
        goesSilent();
        app(LostServers::class)->sweep();

        expect(rebuildsElsewhere($parent)->status)->toBe('done');
        $this->travel(11)->seconds();
        app(ThreadTurns::class)->resumeWaiting();

        expect($child->fresh()->only('sandbox_host', 'sandbox_container'))->toBe($parent->fresh()->only('sandbox_host', 'sandbox_container'))
            ->and($child->fresh()->sandbox_host)->toBe('local')
            ->and(ranFor('worktree add'))->toHaveCount(1)
            ->and($run->fresh()->turn_state)->toBe(TurnState::Running)
            ->and(array_column(saidToRunners($child, 'turn'), 'uuid'))->toBe([$run->fresh()->prompt_uuid]);
    });

    test('its page says so while its turn runs, and the lost time does not count for that turn', function (): void {
        [$parent, $child, $run] = parentWithBusyResearch();
        goesSilent(seconds: 3600);
        $revision = $child->fresh()->page_revision;
        app(LostServers::class)->sweep();

        expect(ThreadNoticeData::for($child->fresh())['kind'] ?? null)->toBe('server_unreachable')
            ->and($child->fresh()->page_revision)->not->toBe($revision);

        returns();
        $revision = $child->fresh()->page_revision;
        app(LostServers::class)->continueReturned();

        expect($parent->fresh()->blocked_reason)->toBeNull()
            ->and(ThreadNoticeData::for($child->fresh()))->toBeNull()
            ->and($child->fresh()->page_revision)->not->toBe($revision)
            ->and($run->fresh()->agent_started_at->eq(now()))->toBeTrue();
    });
});

test('a rebuild shows on the page of each thread in the sandbox, wherever it was pressed', function (): void {
    $parent = Thread::factory()->create(['repo' => 'widgets', 'branch' => 'yak/work']);
    $sandbox = ['sandbox_host' => 'runner-1', 'sandbox_container' => "yak-thread-{$parent->id}", 'sandbox_state' => ThreadSandboxState::Running];
    $parent->forceFill($sandbox)->save();
    [$child] = busyThreadOn(attributes: [...$sandbox, 'parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Research]);
    goesSilent();
    app(LostServers::class)->sweep();
    $revision = $child->fresh()->page_revision;

    $run = app(LostServers::class)->startRebuild($child, null);

    expect(ThreadActionRunsData::for($child, null)[RebuildElsewhereJob::KIND]['status'] ?? null)->toBe('pending')
        ->and($child->fresh()->page_revision)->toBeGreaterThan($revision);

    $revision = $child->fresh()->page_revision;
    $run->fail('Yak could not leave the lost server.');

    expect(ThreadActionRunsData::for($child, null)[RebuildElsewhereJob::KIND]['status'] ?? null)->toBe('failed')
        ->and(ThreadActionRunsData::for($parent, null)[RebuildElsewhereJob::KIND]['status'] ?? null)->toBe('failed')
        ->and($child->fresh()->page_revision)->toBeGreaterThan($revision);

    // Another action of the main thread stays on its own page.
    ActionRuns::start($parent, 'thread.close', null);
    expect(ThreadActionRunsData::for($child, null))->not->toHaveKey('thread.close');
});

describe('a message to a thread on a silent server', function (): void {
    test('it waits, and runs once when the server is back', function (RunnerState $runnerState): void {
        [$thread, $run] = busyThreadOn(attributes: ['runner_state' => $runnerState]);
        $run->forceFill(['turn_state' => TurnState::Pending, 'agent_started_at' => null])->save();
        goesSilent();

        foreach (range(1, 8) as $ignored) {
            app(ThreadTurns::class)->resumeWaiting();
            $this->travel(40)->seconds();
        }

        expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::ServerUnreachable)
            ->and($run->fresh()->only('turn_state', 'account_slot_held_at'))->toBe(['turn_state' => TurnState::Pending, 'account_slot_held_at' => null])
            ->and($run->task->fresh()->status)->toBe(TaskStatus::Running);

        returns();
        app(ThreadDriver::class)->tick();
        app(ThreadDriver::class)->tick();

        expect($thread->fresh()->blocked_reason)->toBeNull()
            ->and(saidToRunners($thread, 'turn'))->toHaveCount(1);
    })->with([RunnerState::None, RunnerState::Idle]);

    test('a turn whose server goes silent after its sandbox was found awake waits without its account slot', function (): void {
        [$thread, $run] = busyThreadOn(attributes: ['runner_state' => RunnerState::None]);
        $run->forceFill(['turn_state' => TurnState::Pending, 'agent_started_at' => null])->save();
        // A recording starts with a command in the sandbox.
        ThreadTurnMessage::query()->where('task_run_id', $run->id)->update(['intent' => 'record_walkthrough']);
        $held = null;

        app(ThreadTurns::class)->prepare($run, function (string $step) use ($run, &$held): void {
            if ($step === ThreadTurns::STEP_TURN) {
                $held = $run->fresh()->account_slot_held_at;
                app('test.reachable-servers')->offsetUnset('broker:host@runner-1');
            }
        });

        expect($held)->not->toBeNull()
            ->and($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::ServerUnreachable)
            ->and($run->fresh()->only('turn_state', 'account_slot_held_at'))->toBe(['turn_state' => TurnState::Pending, 'account_slot_held_at' => null])
            ->and(saidToRunners($thread, 'turn'))->toBe([]);
    });

    test('a job that starts a turn waits too, and so does one whose command fails in the first half minute', function (bool $isKnownSilent): void {
        $thread = Thread::factory()->create(['repo' => 'widgets', 'branch' => 'yak/work', 'claude_account_id' => ClaudeAccount::factory()->create()->id, 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5', 'sandbox_state' => ThreadSandboxState::Stopped]);
        $task = YakTask::factory()->pending()->create(['thread_id' => $thread->id, 'repo' => 'widgets']);

        if ($isKnownSilent) {
            goesSilent();
        } else {
            $this->failsWith = ['runner-1:' => 'Error: connection refused'];
        }

        $job = (new RunYakJob($task))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        $job->assertReleased(60);
        expect($task->fresh()->status)->toBe(TaskStatus::Pending)
            ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped)
            ->and($thread->fresh()->blocked_reason)->toBe($isKnownSilent ? ThreadBlockReason::ServerUnreachable : null);
    })->with([true, false]);

    test('a failed start is tried once more in each cut, however far apart, and never twice for its own command', function (): void {
        $thread = Thread::factory()->create(['repo' => 'widgets', 'branch' => 'yak/work', 'claude_account_id' => ClaudeAccount::factory()->create()->id, 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5', 'sandbox_state' => ThreadSandboxState::Stopped]);
        $task = YakTask::factory()->pending()->create(['thread_id' => $thread->id, 'repo' => 'widgets']);
        $isReleased = function () use ($task): bool {
            $job = (new RunYakJob($task->fresh()))->withFakeQueueInteractions();
            app()->call([$job, 'handle']);

            return $job->job->isReleased();
        };

        // Two cuts in a few minutes: the second one gets its own try.
        foreach (range(1, 2) as $ignored) {
            $this->failsWith = ['runner-1:' => 'Error: connection refused'];
            expect($isReleased())->toBeTrue();
            goesSilent(seconds: 40);
            expect($isReleased())->toBeTrue();
            returns();
            app(LostServers::class)->continueReturned();
        }

        // Without a silence the second failure counts, also when the job waited a long time in between.
        expect($isReleased())->toBeTrue();
        $this->travel(20)->minutes();
        serverAnswers('runner-1');
        expect($isReleased())->toBeFalse()
            ->and($task->fresh()->status)->toBe(TaskStatus::Failed);
    });

    test('the tries of the first half minute, when each command fails, count as one', function (): void {
        [$thread, $run] = busyThreadOn(attributes: ['runner_state' => RunnerState::None, 'sandbox_state' => ThreadSandboxState::Stopped]);
        $run->forceFill(['turn_state' => TurnState::Pending, 'agent_started_at' => null])->save();
        $this->failsWith = ['runner-1:' => 'Error: connection refused'];

        foreach (range(1, 20) as $ignored) {
            app(ThreadTurns::class)->resumeWaiting();
            $this->travel(1)->seconds();
        }

        expect($run->fresh()->turn_state)->toBeIn(ThreadTurns::WAITING_STATES);
    });
});

test('a turn that keeps failing on a server that answers ends after five tries', function (): void {
    [$thread, $run] = busyThreadOn(attributes: ['runner_state' => RunnerState::None, 'sandbox_state' => ThreadSandboxState::Stopped]);
    $run->forceFill(['turn_state' => TurnState::Pending, 'agent_started_at' => null, 'started_at' => now()->subMinute()])->save();
    $this->failsWith = ['runner-1:' => 'Error: connection refused'];
    $try = function (): void {
        serverAnswers('runner-1');
        app(ThreadTurns::class)->resumeWaiting();
        $this->travel(31)->seconds();
    };

    foreach (range(1, 4) as $ignored) {
        $try();
    }

    expect($run->fresh()->turn_state)->toBeIn(ThreadTurns::WAITING_STATES);

    $try();

    expect($run->fresh()->turn_state)->toBe(TurnState::Failed)
        ->and($thread->fresh()->lock_holder)->toBe(ThreadLockHolder::None);
});

test('a server that just went away does not count as one that lost the sandbox', function (string $error, ThreadSandboxState $state): void {
    [$thread] = busyThreadOn();
    $this->failsWith = ['incus info' => $error];

    expect(app(SandboxManager::class)->reconcile($thread))->toBe($state);
})->with([
    ['Error: Get "https://10.9.0.2:8443": connection refused', ThreadSandboxState::Running],
    ['Error: Instance not found', ThreadSandboxState::Destroyed],
]);

test('a turn that ends on another server leaves its files to one job, so the driver runs no command there', function (TurnState $state, bool $isSilent, string $job): void {
    [$thread, $run] = busyThreadOn();
    $isSilent && goesSilent();
    $this->commands = $events = [];

    app(TurnFinisher::class)->finish($thread, $run, $state, $events);
    app(TurnFinisher::class)->dispatch($events);

    expect($this->commands)->toBe([])
        ->and(app(ThreadSandbox::class)->isHeld($thread))->toBeTrue()
        ->and([...Queue::pushed(CollectTurnArtifactsJob::class), ...Queue::pushed(FinishRunYakTurnJob::class)])->sequence(fn ($pushed) => $pushed->toBeInstanceOf($job)->taskRunId->toBe($run->id));
})->with([
    'a turn that a job finishes' => [TurnState::Completed, false, FinishRunYakTurnJob::class],
    'one on a silent server' => [TurnState::Completed, true, FinishRunYakTurnJob::class],
    'a stopped turn' => [TurnState::Interrupted, false, CollectTurnArtifactsJob::class],
]);

describe('the files of a turn on another server', function (): void {
    /** Ends the turn and notes each copy of its files among the commands. */
    function endedTurnOn(array $attributes = [], TurnState $state = TurnState::Completed, ?string $intent = null, ?Closure $onCopy = null): array
    {
        [$thread, $run] = busyThreadOn(attributes: ['lock_holder' => 'none', 'lock_turn_id' => null, 'runner_state' => RunnerState::Idle, ...$attributes]);
        $run->forceFill(['turn_state' => $state, 'finished_at' => now(), 'last_result_event' => ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'Done']])->save();
        ThreadTurnMessage::query()->where('task_run_id', $run->id)->update(['intent' => $intent, 'source' => $intent === null ? 'thread' : 'system']);
        test()->partialMock(ThreadArtifacts::class)->shouldReceive('collect')->andReturnUsing(function () use ($onCopy, $run): void {
            test()->commands = [...test()->commands, 'the copy'];
            $onCopy === null || $onCopy($run);
        });

        return [$thread, $run];
    }

    function finishesTurn(TaskRun $run): FinishRunYakTurnJob
    {
        $job = (new FinishRunYakTurnJob($run->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }

    function copiesFiles(TaskRun $run): CollectTurnArtifactsJob
    {
        $job = (new CollectTurnArtifactsJob($run->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }

    test('they are copied before the sandbox of a sub-thread goes', function (TurnState $state, bool $isTaskEnded): void {
        $parent = Thread::factory()->create(['repo' => 'widgets']);
        [, $run] = endedTurnOn(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'name' => 'part'], $state);
        $isTaskEnded && $run->task->forceFill(['status' => TaskStatus::Cancelled])->saveQuietly();

        finishesTurn($run);

        $order = array_values(array_filter($this->commands, fn (string $command): bool => $command === 'the copy' || str_starts_with($command, 'incus delete')));
        expect($order)->toHaveCount(2)->and($order[0])->toBe('the copy');
    })->with(['completed' => [TurnState::Completed], 'failed' => [TurnState::Failed]])->with(['its task goes on' => [false], 'its task ended' => [true]]);

    test('the sandbox of a sub-thread stays when the files could not be copied', function (): void {
        $parent = Thread::factory()->create(['repo' => 'widgets']);
        [, $run] = endedTurnOn(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'name' => 'part'], onCopy: fn () => throw SandboxServerUnreachable::named('runner-1'));
        $run->task->forceFill(['status' => TaskStatus::Cancelled])->saveQuietly();

        finishesTurn($run)->assertNotReleased();

        expect(ranFor('incus delete'))->toBe([]);
        Queue::assertPushed(CollectTurnArtifactsJob::class, 1);
    });

    test('a finisher that died copies them before the sandbox of a sub-thread goes', function (bool $isCut, int $deletes): void {
        $parent = Thread::factory()->create(['repo' => 'widgets']);
        [, $run] = endedTurnOn(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'name' => 'part'], onCopy: fn () => $isCut ? throw SandboxServerUnreachable::named('runner-1') : null);

        (new FinishRunYakTurnJob($run->id))->failed(new RuntimeException('The worker died.'));

        $order = array_values(array_filter($this->commands, fn (string $command): bool => $command === 'the copy' || str_starts_with($command, 'incus delete')));
        expect($order[0])->toBe('the copy')->and($order)->toHaveCount(1 + $deletes);
        Queue::assertPushed(CollectTurnArtifactsJob::class, 1 - $deletes);
    })->with(['copied' => [false, 1], 'the copy has to wait' => [true, 0]]);

    test('the job for the files removes the sandbox that a finished sub-thread left for it', function (bool $isFinished, int $deletes): void {
        $parent = Thread::factory()->create(['repo' => 'widgets']);
        [, $run] = endedTurnOn(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'name' => 'part'], onCopy: fn () => count(ranFor('the copy')) === 1 ? throw SandboxServerUnreachable::named('runner-1') : null);
        $run->update(['completion_dispatched_at' => $isFinished ? now() : null]);

        copiesFiles($run)->assertReleased(60);
        expect(ranFor('incus delete'))->toBe([]);

        copiesFiles($run)->assertNotReleased();
        expect(ranFor('incus delete'))->toHaveCount($deletes);
    })->with(['its turn was finished' => [true, 1], 'its turn was stopped' => [false, 0]]);

    test('the job for the files leaves the sandbox to a newer turn that ended and is not finished yet', function (): void {
        $parent = Thread::factory()->create(['repo' => 'widgets']);
        [$thread, $run] = endedTurnOn(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'name' => 'part']);
        $run->update(['completion_dispatched_at' => now()]);
        TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $run->yak_task_id, 'turn_state' => TurnState::Completed, 'agent_started_at' => now(), 'finished_at' => now(), 'completion_dispatched_at' => now()]);

        copiesFiles($run)->assertNotReleased();

        expect(ranFor('incus delete'))->toBe([]);
    });

    test('they are copied too when the task of the turn is not there or in another thread', function (Closure $change, bool $isCut): void {
        [, $run] = endedTurnOn(onCopy: fn () => $isCut ? throw SandboxServerUnreachable::named('runner-1') : null);
        $change($run);

        finishesTurn($run)->assertNotReleased();

        expect(ranFor('the copy'))->toHaveCount(1);
        Queue::assertPushed(CollectTurnArtifactsJob::class, $isCut ? 1 : 0);
    })->with([
        'no task' => [fn (TaskRun $run) => $run->forceFill(['yak_task_id' => null])->save()],
        'in another thread' => [fn (TaskRun $run) => $run->task->forceFill(['thread_id' => Thread::factory()->create()->id])->saveQuietly()],
    ])->with(['at once' => [false], 'by the job for the files' => [true]]);

    test('a finished recording is there before the walkthrough is settled', function (): void {
        $this->mock(PullRequestBodyUpdater::class)->shouldNotReceive('setWalkthroughUnavailable');
        [$thread, $run] = endedTurnOn(['walkthrough_requested_at' => now()], intent: 'record_walkthrough', onCopy: function (TaskRun $run): void {
            foreach (['script', 'manifest'] as $role) {
                Artifact::factory()->create(['yak_task_id' => $run->yak_task_id, 'role' => $role]);
            }
        });
        $thread->repositories()->updateOrCreate(['repo' => 'widgets'], ['sandbox_path' => '/workspace', 'pull_request_number' => 7]);

        finishesTurn($run);

        expect($thread->fresh()->walkthrough_requested_at)->toBeNull();
    });

    test('a copy that keeps failing is tried twice, and the requested pull request opens all the same', function (string $job): void {
        Exceptions::fake();
        [, $run] = endedTurnOn(intent: 'record_walkthrough_and_open_pr', onCopy: fn () => throw new RuntimeException('Could not unpack'));

        $job($run)->assertReleased(60);
        Queue::assertNotPushed(CreatePullRequestJob::class);

        $job($run)->assertNotReleased();
        Queue::assertPushed(CreatePullRequestJob::class, 1);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Could not unpack');
        expect(ranFor('the copy'))->toHaveCount(2);
    })->with(['the job that finishes the turn' => ['finishesTurn'], 'the job for the files' => ['copiesFiles']]);

    test('a pull that is cut does not cost the files of a sub-thread', function (bool $isSilent): void {
        $parent = Thread::factory()->create(['repo' => 'widgets']);
        [, $run] = endedTurnOn(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'name' => 'part']);
        app()->forgetInstance(ThreadArtifacts::class);
        $this->hasTurnFiles = true;
        $this->failsWith = ['tar -cf' => 'Error: websocket: close 1006 (abnormal closure): unexpected EOF'];

        finishesTurn($run)->assertReleased(60);
        expect(ranFor('tar -cf'))->toHaveCount(1)->and(ranFor('incus delete'))->toBe([]);

        if ($isSilent) {
            goesSilent();
            finishesTurn($run)->assertReleased(60);
            returns();
            finishesTurn($run)->assertReleased(60);
            expect(ranFor('tar -cf'))->toHaveCount(2)->and(ranFor('incus delete'))->toBe([]);
        }

        $this->failsWith = [];
        $this->hasTurnFiles = false;
        finishesTurn($run)->assertNotReleased();
        expect(ranFor('incus delete'))->toHaveCount(1);
    })->with(['for a moment' => [false], 'before the server went silent' => [true]]);

    test('they are copied once, with the conversation', function (): void {
        [$thread, $run] = endedTurnOn();

        copiesFiles($run);
        copiesFiles($run);

        expect(ranFor('the copy'))->toHaveCount(1)
            ->and(app(SessionFileSync::class)->synced)->toBe([$thread->id]);
    });

    test('a sandbox that was awake stays awake after a stopped turn', function (): void {
        [$thread, $run] = endedTurnOn(state: TurnState::Interrupted);

        copiesFiles($run);

        expect(ranFor('the copy'))->toHaveCount(1)
            ->and(ranFor('incus pause'))->toBe([])
            ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
    });

    test('the job tries again while the sandbox cannot wake', function (): void {
        [$thread, $run] = endedTurnOn(['sandbox_state' => ThreadSandboxState::Paused]);
        $lock = Cache::lock(SandboxCapacity::sandboxLockName($thread), 60);
        $lock->get();

        copiesFiles($run)->assertReleased(60);
        expect(ranFor('the copy'))->toBe([]);

        $lock->release();
        copiesFiles($run)->assertNotReleased();
        expect(ranFor('the copy'))->toHaveCount(1);
    });

    test('a sandbox that is being replaced has none of them', function (): void {
        [$thread, $run] = endedTurnOn();
        $this->travel(1)->minutes();
        serverAnswers('runner-1');
        $thread->restoreSteps()->create(['position' => 1, 'step' => RestoreStepName::CheckoutBranch, 'status' => RestoreStepStatus::Pending]);

        copiesFiles($run)->assertNotReleased();

        expect($this->commands)->toBe([]);
    });
});

test('the job leaves the files to a turn that started meanwhile, except those of a recording', function (?string $intent, bool $isCollected): void {
    [$thread, $run] = busyThreadOn();
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    ThreadTurnMessage::query()->where('task_run_id', $run->id)->update(['intent' => $intent]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'agent_started_at' => now()]);

    app()->call([(new CollectTurnArtifactsJob($run->id))->withFakeQueueInteractions(), 'handle']);

    expect(ranFor('.yak-artifacts') !== [])->toBe($isCollected);
})->with(['work' => [null, false], 'a recording' => ['record_walkthrough_and_open_pr', true]]);

test('a restart after a memory stop waits for the server', function (): void {
    [$thread, $run] = busyThreadOn(attributes: ['runner_state' => RunnerState::None, 'oom_restart' => ['memory_limit' => null, 'note' => 'Go on.', 'occurrence' => 1]]);
    goesSilent();

    app(RunnerRecovery::class)->finishOutOfMemoryRestart($thread->id);

    expect($thread->fresh()->oom_restart)->not->toBeNull()
        ->and($run->fresh()->turn_state)->toBe(TurnState::Running);

    returns();
    app(RunnerRecovery::class)->finishOutOfMemoryRestart($thread->id);

    expect($thread->fresh()->oom_restart)->toBeNull()
        ->and($run->fresh()->turn_state)->toBe(TurnState::Running)
        ->and(saidToRunners($thread, 'start_runner'))->toHaveCount(1);
});

test('files of a turn that ended before the silence are collected when the server is back', function (): void {
    [$thread, $run] = busyThreadOn();
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    goesSilent();
    $job = (new CollectTurnArtifactsJob($run->id))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);
    $job->assertReleased(60);
    expect($this->commands)->toBe([]);

    returns();
    $job = (new CollectTurnArtifactsJob($run->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertNotReleased();
    expect(ranFor('.yak-artifacts'))->not->toBe([]);
});

test('the job wakes a sandbox that slept since the turn ended, and lets it sleep again', function (ThreadSandboxState $state, string $wake): void {
    [$thread, $run] = busyThreadOn(attributes: ['sandbox_state' => $state, 'lock_holder' => 'none', 'lock_turn_id' => null]);
    $run->forceFill(['turn_state' => TurnState::Completed, 'finished_at' => now()])->save();
    ThreadTurnMessage::query()->where('task_run_id', $run->id)->update(['intent' => 'record_walkthrough_and_open_pr']);

    app()->call([(new CollectTurnArtifactsJob($run->id))->withFakeQueueInteractions(), 'handle']);

    $commands = implode("\n", $this->commands);
    expect($commands)->toContain($wake)
        ->and(strpos($commands, $wake))->toBeLessThan((int) strpos($commands, '.yak-artifacts'))
        ->and($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused)
        ->and(app(ThreadSandbox::class)->isHeld($thread))->toBeFalse();
    Queue::assertPushed(CreatePullRequestJob::class, 1);
})->with(['paused' => [ThreadSandboxState::Paused, 'incus resume runner-1:'], 'stopped' => [ThreadSandboxState::Stopped, 'incus start runner-1:']]);

test('a turn that ended on a silent server opens its requested pull request when the server is back', function (TurnState $state, int $pullRequests): void {
    [, $run] = busyThreadOn();
    $run->forceFill(['turn_state' => $state, 'finished_at' => now()])->save();
    ThreadTurnMessage::query()->where('task_run_id', $run->id)->update(['intent' => 'record_walkthrough_and_open_pr']);
    goesSilent();
    app()->call([(new CollectTurnArtifactsJob($run->id))->withFakeQueueInteractions(), 'handle']);
    Queue::assertNotPushed(CreatePullRequestJob::class);

    returns();
    app()->call([(new CollectTurnArtifactsJob($run->id))->withFakeQueueInteractions(), 'handle']);

    Queue::assertPushed(CreatePullRequestJob::class, $pullRequests);
})->with([[TurnState::Completed, 1], [TurnState::Failed, 0]]);

describe('a restore whose server goes away', function (): void {
    /** A thread on the runner whose restore made the sandbox and has the other steps to do. */
    function halfRestoredThread(): Thread
    {
        $thread = Thread::factory()->create(['repo' => 'widgets', 'branch' => 'yak/work', 'claude_account_id' => ClaudeAccount::factory()->create()->id]);
        $thread->forceFill(['sandbox_host' => 'runner-1', 'sandbox_container' => "yak-thread-{$thread->id}", 'sandbox_ip' => '10.101.0.7', 'sandbox_state' => ThreadSandboxState::Running])->save();

        foreach (RestoreStepName::cases() as $name) {
            $thread->restoreSteps()->create(['position' => $name->position(), 'step' => $name, 'status' => $name === RestoreStepName::CreateSandbox ? RestoreStepStatus::Succeeded : RestoreStepStatus::Pending]);
        }

        return $thread->refresh();
    }

    test('it waits and goes on by itself when the server is back', function (string $error, bool $isKnownSilent): void {
        $thread = halfRestoredThread();
        $this->failsWith = ['git fetch' => $error];
        // The last reading still counts when the command fails.
        $this->onFetch = fn () => $isKnownSilent ? goesSilent(seconds: 0) : null;

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->restoring)->toBeTrue()
            ->and($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::ServerUnreachable)
            ->and($thread->restoreSteps()->where('status', RestoreStepStatus::Failed)->exists())->toBeFalse();

        $this->failsWith = [];
        $this->onFetch = null;
        $this->travel(40)->seconds();
        returns();
        app(LostServers::class)->continueReturned();

        expect($thread->fresh()->blocked_reason)->toBeNull();
        app()->call([Queue::pushed(RetryThreadRestoreJob::class)->sole()->withFakeQueueInteractions(), 'handle']);
        expect($thread->fresh()->hasUnfinishedRestore())->toBeFalse()
            ->and(ranFor('git fetch'))->toHaveCount(2);
    })->with([
        'a command that was cut' => ['Error: websocket: close 1006 (abnormal closure): unexpected EOF'],
        'a refused connection' => ['Error: Get "https://10.9.0.2:8443": dial tcp 10.9.0.2:8443: connect: connection refused'],
        'no way there' => ['Error: Get "https://10.9.0.2:8443": dial tcp 10.9.0.2:8443: i/o timeout'],
        'a command that ran out of time' => ['timeout'],
    ])->with(['silent at once' => [true], 'silent when the last reading is old' => [false]]);

    test('a waiting turn starts after it', function (): void {
        $thread = halfRestoredThread();
        waitingMessage($thread);
        $this->failsWith = ['git fetch' => 'Error: connection refused'];
        app(ThreadSandbox::class)->ensureAwake($thread);
        $this->failsWith = [];
        returns();

        app(ThreadDriver::class)->tick();
        $this->travel(11)->seconds();
        serverAnswers('runner-1');
        app(ThreadDriver::class)->tick();

        expect($thread->fresh()->blocked_reason)->toBeNull()
            ->and(saidToRunners($thread, 'turn'))->toHaveCount(1);
        Queue::assertNotPushed(RetryThreadRestoreJob::class);
    });

    test('after a cut that is over at once the step runs once more', function (int $failures, ?ThreadBlockReason $reason): void {
        $thread = halfRestoredThread();
        $this->failsWith = ['git fetch' => 'Error: websocket: close 1006 (abnormal closure): unexpected EOF'];
        $this->onFetch = function () use ($failures): void {
            if (count(ranFor('git fetch')) > $failures) {
                $this->failsWith = [];
            }
        };
        Sleep::whenFakingSleep(fn () => serverAnswers('runner-1'));

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBe($reason === null)
            ->and($thread->fresh()->blocked_reason)->toBe($reason)
            ->and(ranFor('git fetch'))->toHaveCount(2);
    })->with(['once' => [1, null], 'again' => [2, ThreadBlockReason::RestoreFailed]]);

    test('a step that failed by its own command stops the restore as before', function (): void {
        $thread = halfRestoredThread();
        $this->failsWith = ['git fetch' => 'fatal: could not read from remote repository'];

        app(ThreadSandbox::class)->ensureAwake($thread);

        expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed)
            ->and(ranFor('git fetch'))->toHaveCount(1);
        Sleep::assertNeverSlept();
    });

    test('a setup script that is too slow on a server that answers does not run again', function (): void {
        $thread = halfRestoredThread();
        $this->failsWith = ['bash .yak/setup.sh' => 'timeout'];
        Sleep::whenFakingSleep(fn () => serverAnswers('runner-1'));

        app(ThreadSandbox::class)->ensureAwake($thread);

        expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed)
            ->and(ranFor('bash .yak/setup.sh'))->toHaveCount(1)
            ->and($thread->restoreSteps()->where('step', RestoreStepName::RunSetupScript)->sole()->error)->toBe('A command of this step did not finish in time.');
    });

    test('a setup script that fails with an error like one of Incus runs once and keeps its output', function (string $error): void {
        $thread = halfRestoredThread();
        // Runs the script around the command for real, with a setup script that fails like this.
        $this->answers = ['bash .yak/setup.sh' => fn (array $command): FakeProcessResult => runsHere([
            ...array_slice($command, array_search('sh', $command, true), 4), 'bash', '-c', 'echo installing; printf "%s\\n" "$1" >&2; exit 1', 'bash', $error,
        ])];

        app(ThreadSandbox::class)->ensureAwake($thread);

        $step = $thread->restoreSteps()->where('step', RestoreStepName::RunSetupScript)->sole();
        expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed)
            ->and(ranFor('bash .yak/setup.sh'))->toHaveCount(1)
            ->and($step->error)->toBe('bash failed (exit 1)')
            ->and($step->output)->toEndWith("installing\n{$error}\n\n");
        Sleep::assertNeverSlept();
    })->with([
        'psql' => ['psql: error: connection to server at "localhost", port 5432 failed: Connection refused'],
        'Node' => ['Error: Connection terminated unexpectedly'],
        'a Go program' => ['Error: Get "https://10.9.0.2:8443": dial tcp 10.9.0.2:8443: connect: connection refused'],
    ]);

    test('a setup script that was cut by a lost connection runs again', function (): void {
        $thread = halfRestoredThread();
        $this->failsWith = ['bash .yak/setup.sh' => "Error: Connection terminated unexpectedly\nError: websocket: close 1006 (abnormal closure): unexpected EOF"];
        Sleep::whenFakingSleep(function (): void {
            $this->failsWith = [];
            serverAnswers('runner-1');
        });

        expect(app(ThreadSandbox::class)->ensureAwake($thread)->ready)->toBeTrue()
            ->and(ranFor('bash .yak/setup.sh'))->toHaveCount(2);
    });

    test('a failure on the main server stops the restore at once', function (): void {
        $thread = halfRestoredThread();
        $thread->forceFill(['sandbox_host' => 'local'])->save();
        $this->failsWith = ['git fetch' => 'Error: websocket: connection closed'];

        app(ThreadSandbox::class)->ensureAwake($thread);

        expect($thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::RestoreFailed)
            ->and(ranFor('git fetch'))->toHaveCount(1);
        Sleep::assertNeverSlept();
    });
});

describe('sandboxes that no thread names', function (): void {
    test('the minute command deletes one an hour after it saw it first, by the server and the name', function (): void {
        [$named] = busyThreadOn();
        Thread::factory()->create(['sandbox_host' => 'local', 'sandbox_container' => 'yak-thread-900', 'sandbox_state' => ThreadSandboxState::Running]);
        SandboxWarmup::factory()->create(['repository_id' => $this->repository->id, 'sandbox_host' => 'runner-1', 'container' => 'yak-warm-named']);
        $this->listed = implode("\n", [$named->sandbox_container, 'yak-thread-900', 'yak-warm-named', 'yak-warm-left', 'yak-thread-1;reboot', '--all', 'workspace-9', 'yak-threads', TemplateCopies::containerName('yak-tpl-widgets', '3', $this->repository->id)]);
        $listEachHour = function (int $hours): void {
            foreach (range(1, $hours) as $ignored) {
                serverAnswers('runner-1');
                $this->artisan('yak:sandbox-servers')->assertSuccessful();
                $this->travel(61)->minutes();
            }
        };

        $listEachHour(1);
        Queue::assertNotPushed(DeleteUnnamedSandboxJob::class);
        $listEachHour(1);

        expect(Queue::pushed(DeleteUnnamedSandboxJob::class)->map(fn (DeleteUnnamedSandboxJob $job): string => "{$job->server}:{$job->container}")->sort()->values()->all())->toBe(['runner-1:yak-thread-900', 'runner-1:yak-warm-left'])
            ->and(array_filter(ranFor('incus list'), fn (string $command): bool => preg_match('/^incus list runner-1: /', $command) !== 1 && str_contains($command, 'runner')))->toBe([]);

        // The jobs try for a day, so nothing is queued twice meanwhile.
        $listEachHour(20);
        Queue::assertPushed(DeleteUnnamedSandboxJob::class, 2);
        $listEachHour(6);
        Queue::assertPushed(DeleteUnnamedSandboxJob::class, 4);
    });

    test('a first sandbox that could be neither started nor deleted is deleted once its server answers', function (string $server, ThreadSandboxState $state, bool $becomesPublic): void {
        if ($server === 'local') {
            SandboxServer::query()->delete();
        }

        $thread = Thread::factory()->create(['repo' => 'widgets', 'branch' => 'yak/work', 'sandbox_state' => $state])->refresh();
        $name = "yak-thread-{$thread->id}";
        $target = $server === 'local' ? $name : "{$server}:{$name}";
        $this->failsWith = ["incus start {$target}" => 'Error: boom', "incus delete {$target}" => 'Error: boom'];

        if ($becomesPublic) {
            $this->onCopy = fn () => Repository::query()->update(['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => true]);
        }

        app(ThreadSandbox::class)->ensureAwake($thread);

        expect($thread->fresh()->sandboxServer() === $server && $thread->fresh()->sandbox_container !== null)->toBeFalse();
        $job = Queue::pushed(DeleteUnnamedSandboxJob::class)->sole();
        expect([$job->server, $job->container])->toBe([$server, $name]);

        if ($server !== 'local') {
            goesSilent();
            $this->commands = [];
            app()->call([$job->withFakeQueueInteractions(), 'handle']);
            $job->assertReleased(300);
            expect($this->commands)->toBe([]);
            $this->travel(6)->minutes();
            returns();
        }

        $this->failsWith = [];
        $this->commands = [];
        app()->call([(new DeleteUnnamedSandboxJob($job->server, $job->container))->withFakeQueueInteractions(), 'handle']);

        expect($this->commands)->toBe(["incus delete {$target} --force"]);
    })->with(['runner-1', 'local'])->with([ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed])->with([false, true]);

    test('a thread that is closed on a server that refuses the delete leaves it to the job', function (string $server): void {
        $thread = Thread::factory()->create(['repo' => 'widgets', 'sandbox_host' => $server, 'sandbox_container' => 'yak-thread-1', 'sandbox_state' => ThreadSandboxState::None]);
        $this->failsWith = ['incus delete' => 'Error: boom'];

        app(ThreadSandbox::class)->destroy($thread);

        expect($thread->fresh()->only('sandbox_state', 'sandbox_container'))->toBe(['sandbox_state' => ThreadSandboxState::Destroyed, 'sandbox_container' => null]);
        Queue::assertPushed(DeleteUnnamedSandboxJob::class, fn (DeleteUnnamedSandboxJob $job): bool => $job->server === $server);
    })->with(['runner-1', 'local']);

    test('a name on the main server without a server in its row counts as named', function (): void {
        Thread::factory()->create(['sandbox_host' => null, 'sandbox_container' => 'yak-thread-7', 'sandbox_state' => ThreadSandboxState::Running]);

        app()->call([(new DeleteUnnamedSandboxJob('local', 'yak-thread-7'))->withFakeQueueInteractions(), 'handle']);

        expect(ranFor('incus delete'))->toBe([]);
    });
});
