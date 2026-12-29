<?php

use App\Enums\GitHubVisibility;
use App\Enums\RunnerState;
use App\Enums\SteeringMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\AfterTurn\CollectTurnArtifactsJob;
use App\Jobs\RunYakJob;
use App\Jobs\Sandboxes\DeleteUnnamedSandboxJob;
use App\Jobs\Threads\RebuildElsewhereJob;
use App\Models\ActionRun;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\SandboxWarmup;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\LostServers;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\SandboxAddress;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadChannel;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadDriver;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnFinisher;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\FakeSessionFileSync;

const LOST_GB = 1024 ** 3;

beforeEach(function (): void {
    Queue::fake();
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
    $this->failsWith = [];
    $this->onCopy = null;
    Process::fake(function (PendingProcess $process) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        test()->commands = [...test()->commands, $command];

        if (str_starts_with($command, 'incus copy') && test()->onCopy !== null) {
            (test()->onCopy)();
        }

        foreach (test()->failsWith as $part => $error) {
            if (str_contains($command, $part)) {
                return Process::result(errorOutput: $error, exitCode: 1);
            }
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
    test()->travel($seconds)->seconds();
}

function returns(string $name = 'runner-1'): void
{
    serverAnswers($name);
    SandboxServer::query()->where('name', $name)->update(['unreachable_since' => null]);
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

        expect(saidToRunners($thread, 'turn'))->toHaveCount(1)
            ->and($thread->fresh()->sandbox_host)->toBe('local');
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

describe('what the old server says later', function (): void {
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

test('a server that just went away does not count as one that lost the sandbox', function (string $error, ThreadSandboxState $state): void {
    [$thread] = busyThreadOn();
    $this->failsWith = ['incus info' => $error];

    expect(app(SandboxManager::class)->reconcile($thread))->toBe($state);
})->with([
    ['Error: Get "https://10.9.0.2:8443": connection refused', ThreadSandboxState::Running],
    ['Error: Instance not found', ThreadSandboxState::Destroyed],
]);

test('a turn that ends while its server is silent leaves its files to a later job', function (): void {
    [$thread, $run] = busyThreadOn();
    goesSilent();
    $events = [];

    app(TurnFinisher::class)->finish($thread, $run, TurnState::Completed, $events);
    app(TurnFinisher::class)->dispatch($events);

    Queue::assertPushed(CollectTurnArtifactsJob::class, fn (CollectTurnArtifactsJob $job): bool => $job->taskRunId === $run->id);
});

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
