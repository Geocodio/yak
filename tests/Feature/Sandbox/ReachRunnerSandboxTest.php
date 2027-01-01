<?php

use App\Agents\BrokerAgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\Enums\FileScope;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Exceptions\DeploymentStartTimeoutException;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\StartQueuedRequestsAfterWakeJob;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DeploymentContainerManager;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Ssh\SandboxSshAddress;
use App\Services\TaskAttachmentStager;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\Files\FileSaver;
use App\Services\Threads\Files\SandboxFiles;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use App\Services\Threads\Repos\CommitAuthor;
use App\Services\Threads\RunnerDelivery;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadShell;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\FakeSandboxManager as FakeTaskSandboxManager;

beforeEach(function () {
    config([
        'yak.sandbox.networks' => 'runner-1=10.101.0.0/24,runner-2=10.102.0.0/24',
        'yak.deployments.internal.ingress_ip_cidr' => '0.0.0.0/0',
        'yak.ssh.internal_token' => 'secret-token',
    ]);
});

/** @param  array<string, mixed>  $attributes */
function runnerThread(array $attributes = []): Thread
{
    return Thread::factory()->create(['sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5', 'sandbox_state' => ThreadSandboxState::Running, ...$attributes]);
}

/** The real manager, so that a command that is started for a silent server shows up. */
function useRealSandboxManager(): void
{
    app()->bind(SandboxManager::class, IncusThreadSandboxManager::class);
    Process::fake();
}

function wakeForProxy(Thread $thread): TestResponse
{
    return test()->withToken('secret-token')->postJson('/internal/ssh/wake', ['address' => SandboxSshAddress::for($thread)])->assertOk();
}

describe('the address a server gives', function () {
    it('takes an address of the runner itself', function (string $address) {
        expect(app(SandboxServers::class)->ownAddress('runner-1', $address))->toBe($address);
    })->with(['10.101.0.2', '10.101.0.254']);

    it('refuses an address that no sandbox of this runner can have', function (string $address) {
        expect(fn () => app(SandboxServers::class)->ownAddress('runner-1', $address))->toThrow(SandboxCommandFailed::class, 'outside of its own network');
    })->with([
        'another runner' => '10.102.0.7',
        'the main server' => '10.100.0.7',
        'the network' => '10.101.0.0',
        'the gateway' => '10.101.0.1',
        'the broadcast address' => '10.101.0.255',
        'one past the network' => '10.101.1.0',
        'one before the network' => '10.100.255.255',
        'no address' => 'nonsense',
    ]);

    it('refuses every address of a runner without a usable network and logs it once', function (string $networks) {
        config(['yak.sandbox.networks' => $networks]);
        Log::shouldReceive('channel')->with('yak')->once()->andReturnSelf();
        Log::shouldReceive('warning')->once();
        $servers = app(SandboxServers::class);

        foreach ([1, 2] as $_) {
            expect(fn () => $servers->ownAddress('runner-1', '10.101.0.7'))->toThrow(SandboxCommandFailed::class, 'not known');
        }
    })->with(['', 'runner-2=10.101.0.0/24', 'runner-1', 'runner-1=10.101.0.0', 'runner-1=10.101.0.0/33', 'runner-1=10.101.0/24', "runner-1=10.101.0.0/24\nx"]);

    it('leaves the addresses of the main server alone', function () {
        config(['yak.sandbox.networks' => '']);

        expect(app(SandboxServers::class)->ownAddress('local', '172.30.0.9'))->toBe('172.30.0.9');
    });

    it('gives a preview no address outside the network of its server', function (string $address) {
        reachableServer('runner-1');
        Process::fake(['*' => Process::result("yak-thread-5,\"{$address} (eth0)\"")]);

        expect(fn () => app(DeploymentContainerManager::class)->resolveContainerIp('runner-1:yak-thread-5'))->toThrow(DeploymentStartTimeoutException::class);
    })->with(['10.102.0.7', '10.101.0.1']);

    it('reads the address of exactly this container, not of one whose name starts the same', function () {
        reachableServer('runner-1');
        Process::fake(['*' => Process::sequence()
            ->push("yak-thread-55,10.101.0.55 (eth0)\nyak-thread-5,\"172.17.0.1 (docker0)\n10.101.0.5 (eth0)\"\n")
            ->push("yak-thread-55,10.101.0.55 (eth0)\nyak-thread-5,\n")]);

        expect(app(DeploymentContainerManager::class)->resolveContainerIp('runner-1:yak-thread-5'))->toBe('10.101.0.5')
            ->and(fn () => app(DeploymentContainerManager::class)->resolveContainerIp('runner-1:yak-thread-5'))->toThrow(DeploymentStartTimeoutException::class);
    });

    it('binds no Claude placeholder of a thread to an address of another server', function () {
        reachableServer('runner-1');
        app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.102.0.7/24 scope global eth0\n"));
        $this->mock(RunnerDelivery::class)->shouldReceive('ensure')->andReturnTrue();
        $this->mock(IncusSandboxManager::class)->shouldIgnoreMissing();
        $placeholders = $this->mock(AuthProxyPlaceholders::class);
        $placeholders->shouldNotReceive('issue');
        $placeholders->shouldReceive('revoke')->once();
        $thread = runnerThread();

        expect(fn () => app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'Be brief.'))->toThrow(SandboxCommandFailed::class, 'outside of its own network');
    });

    it('binds no Claude placeholder of a review to an address of another server', function () {
        reachableServer('runner-1');
        $task = YakTask::factory()->create();
        TaskRun::factory()->create(['yak_task_id' => $task->id]);
        $account = ClaudeAccount::factory()->create();
        ClaudeAccountRoute::factory()->create(['claude_account_id' => $account->id]);
        app()->instance(BrokerStreams::class, new FakeBrokerStreams);
        $sandbox = new FakeTaskSandboxManager;
        $sandbox->runResults['*'] = Process::result("2: eth0    inet 10.102.0.7/24 scope global eth0\n");
        app()->instance(IncusSandboxManager::class, $sandbox);
        $this->mock(AuthProxyPlaceholders::class)->shouldNotReceive('issue');

        expect(fn () => app(BrokerAgentRunner::class)->run(new AgentRunRequest(
            prompt: 'Review', systemPrompt: 'You are Yak', containerName: 'runner-1:task-5', timeoutSeconds: 60,
            maxBudgetUsd: 5.0, maxTurns: 50, model: 'sonnet', task: $task, account: $account,
        )))->toThrow(SandboxCommandFailed::class, 'outside of its own network');
    });
});

describe('the wake answer', function () {
    it('carries the address and the plain name of a sandbox on a runner', function () {
        reachableServer('runner-1');

        wakeForProxy(runnerThread(['sandbox_ip' => '10.101.0.5']))->assertExactJson(['state' => 'ready', 'container' => 'yak-thread-5', 'message' => null, 'address' => '10.101.0.5']);
    });

    it('looks the address up when a sandbox on a runner has none', function () {
        reachableServer('runner-1');
        Process::fake(['*' => Process::result('yak-thread-5,10.101.0.5 (eth0)')]);

        $thread = runnerThread(['sandbox_ip' => null]);

        wakeForProxy($thread)->assertJson(['state' => 'ready', 'address' => '10.101.0.5']);
        wakeForProxy($thread)->assertJson(['state' => 'ready', 'address' => '10.101.0.5']);
        Process::assertRanTimes(fn ($process): bool => $process->command === 'incus list runner-1: yak-thread-5 -c n,4 -f csv', 1);
    });

    it('lets the proxy wait when the address cannot be found', function () {
        Queue::fake();
        reachableServer('runner-1');
        Process::fake(['*' => Process::result('yak-thread-5,10.102.0.5 (eth0)')]);

        wakeForProxy(runnerThread(['sandbox_ip' => null]))->assertJson(['state' => 'waiting', 'address' => null]);
        Queue::assertNotPushed(StartQueuedRequestsAfterWakeJob::class);
    });

    it('lets the proxy wait when Incus of the runner hangs', function () {
        reachableServer('runner-1');
        $process = new SymfonyProcess(['incus', 'list']);
        $this->mock(DeploymentContainerManager::class)->shouldReceive('resolveContainerIp')->once()
            ->andThrow(new ProcessTimedOutException(new SymfonyTimeout($process, SymfonyTimeout::TYPE_GENERAL), new ProcessResult($process)));

        wakeForProxy(runnerThread(['sandbox_ip' => null]))->assertJsonPath('state', 'waiting');
    });

    it('gives the address of the parent whose sandbox a sub-thread shares', function () {
        reachableServer('runner-1');
        $parent = runnerThread(['sandbox_ip' => '10.101.0.9']);
        $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_host' => 'runner-1', 'sandbox_container' => 'yak-thread-5', 'sandbox_ip' => '10.101.0.3', 'sandbox_state' => ThreadSandboxState::Running]);

        wakeForProxy($child)->assertJson(['state' => 'ready', 'address' => '10.101.0.9']);
    });

    it('stays without an address on the main server, where the proxy asks itself', function () {
        Process::fake();

        wakeForProxy(runnerThread(['sandbox_host' => null, 'sandbox_ip' => null]))->assertJson(['state' => 'ready', 'address' => null]);
        Process::assertNothingRan();
    });

    it('says that the server does not answer and runs nothing', function () {
        useRealSandboxManager();

        wakeForProxy(runnerThread(['sandbox_ip' => '10.101.0.5']))->assertJson(['state' => 'server_unreachable', 'message' => SandboxServerUnreachable::SENTENCE, 'address' => null]);
        Process::assertNothingRan();
    });
});

describe('a server that does not answer', function () {
    beforeEach(function () {
        useRealSandboxManager();
        $this->thread = runnerThread(['sandbox_ip' => '10.101.0.5']);
    });

    afterEach(fn () => Process::assertNothingRan());

    it('opens no terminal', function (ThreadSandboxState $state) {
        Queue::fake();
        $this->thread->forceFill(['sandbox_state' => $state])->save();
        shellsReadyForNewThreads();
        config(['app.url' => 'https://yak.example.test', 'yak.ssh.terminal_ws_url' => 'wss://yak.example.test/terminal/ws']);

        $this->actingAs(User::factory()->create())->withHeader('Origin', 'https://yak.example.test')
            ->postJson("/threads/{$this->thread->public_id}/terminal-sessions")
            ->assertStatus(503)->assertJson(['error' => 'server_unreachable']);
    })->with([ThreadSandboxState::Running, ThreadSandboxState::Stopped]);

    it('fails a preview at once and queues no wake that would only fail', function () {
        Queue::fake();

        $outcome = app(ThreadPreviewWaker::class)->requestWake($this->thread);

        expect($outcome->state)->toBe('failing')->and($outcome->error)->toBe(SandboxServerUnreachable::SENTENCE);
        Queue::assertNothingPushed();
    });

    it('answers the file browser with a sentence', function (string $method, string $path, array $data) {
        $this->actingAs(User::factory()->create())->json($method, "/threads/{$this->thread->public_id}/{$path}", $data)
            ->assertStatus(503)->assertExactJson(['error' => 'server_unreachable', 'message' => SandboxServerUnreachable::SENTENCE]);
    })->with([
        'list' => ['GET', 'files?scope=repo', []],
        'read' => ['GET', 'files/content?scope=repo&path=a.txt', []],
        'image' => ['GET', 'files/image?scope=repo&path=a.png', []],
        'save' => ['PUT', 'files/content', ['scope' => 'repo', 'path' => 'a.txt', 'content' => 'x', 'base_sha256' => str_repeat('a', 64)]],
    ]);

    it('wakes no sleeping sandbox for the file browser, on the web and in the app', function (ThreadSandboxState $state) {
        Queue::fake();
        $user = User::factory()->create();
        $this->thread->forceFill(['sandbox_state' => $state])->save();

        $this->actingAs($user)->getJson("/threads/{$this->thread->public_id}/files?scope=repo")
            ->assertStatus(503)->assertExactJson(['error' => 'server_unreachable', 'message' => SandboxServerUnreachable::SENTENCE]);
        $this->getJson(appThreadPath($this->thread, '/files?scope=repo'), phoneHeadersFor($user))
            ->assertStatus(503)->assertJson(['error' => 'unavailable']);
        Queue::assertNotPushed(WakeThreadSandboxJob::class);
    })->with([ThreadSandboxState::Stopped, ThreadSandboxState::Paused]);

    it('still says that a removed sandbox was removed', function () {
        $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Destroyed])->save();

        $this->actingAs(User::factory()->create())->getJson("/threads/{$this->thread->public_id}/files?scope=repo")
            ->assertStatus(409)->assertJson(['state' => 'destroyed']);
    });

    it('fails a read and a save of a file', function () {
        expect(fn () => app(SandboxFiles::class)->read($this->thread, FileScope::Repository, 'a.txt'))->toThrow(SandboxServerUnreachable::class)
            ->and(fn () => app(FileSaver::class)->save($this->thread, User::factory()->create(), FileScope::Repository, 'a.txt', 'x', str_repeat('a', 64), false))->toThrow(SandboxServerUnreachable::class);
    });

    it('fails the upload of an attachment instead of leaving the file out', function () {
        Storage::fake('artifacts');
        $attachment = TaskAttachment::factory()->create();
        Storage::disk('artifacts')->put($attachment->disk_path, 'x');

        expect(fn () => (new TaskAttachmentStager(ThreadShell::for($this->thread)))->stage('ignored', [$attachment]))
            ->toThrow(SandboxServerUnreachable::class, SandboxServerUnreachable::SENTENCE);
    });

    it('fails the pull of shared files instead of leaving them out', function () {
        YakTask::factory()->create(['thread_id' => $this->thread->id]);

        expect(fn () => app(ThreadArtifacts::class)->collectShared($this->thread, ['flow.png']))->toThrow(SandboxServerUnreachable::class);
    });

    it('sets no commit author', function () {
        app(CommitAuthor::class)->install($this->thread);
    });
});

it('shows a person nothing that a runner wrote', function () {
    $process = new SymfonyProcess(['incus', 'exec', 'secret=1']);
    $timeout = new ProcessTimedOutException(new SymfonyTimeout($process->setTimeout(1), SymfonyTimeout::TYPE_GENERAL), new ProcessResult($process));
    $failure = new SandboxCommandFailed('Sandbox exec failed (exit 1): text of the runner');

    expect(SandboxCommandFailed::sentenceFor($failure, 'runner-1'))->toBe(SandboxCommandFailed::SENTENCE)
        ->and(SandboxCommandFailed::sentenceFor($timeout, 'runner-1'))->toBe(SandboxCommandFailed::SENTENCE)
        ->and(SandboxCommandFailed::sentenceFor(SandboxServerUnreachable::named('runner-1'), 'runner-1'))->toBe(SandboxServerUnreachable::SENTENCE)
        ->and(SandboxCommandFailed::sentenceFor(new RuntimeException('Of Yak itself'), 'runner-1'))->toBe('Of Yak itself')
        ->and(SandboxCommandFailed::sentenceFor($failure, 'local'))->toBe($failure->getMessage());
});

it('runs the commands of a thread on a runner with the joined name', function () {
    reachableServer('runner-1');
    useRealSandboxManager();

    ThreadShell::for(runnerThread())->run('ignored', 'true');

    Process::assertRan(fn ($process): bool => str_contains(implode(' ', (array) $process->command), 'runner-1:yak-thread-5'));
});
