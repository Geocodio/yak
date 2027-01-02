<?php

use App\DataTransferObjects\TerminalSessionResult;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Exceptions\PushRightNotTaken;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\InstallThreadGhTokenJob;
use App\Jobs\PrepareShellUserJob;
use App\Jobs\RefreshGitHubKeysJob;
use App\Jobs\RenewRunningSandboxTokensJob;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\GithubKeySync;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\GitHubKeyDirectory;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SshWake;
use App\Services\Ssh\TerminalSessions;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

it('prepares a running sandbox for shells and heals its workspace', function () {
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);
    $sandboxes->state = ThreadSandboxState::Running;

    (new PrepareShellUserJob($thread->id))->handle($sandboxes);

    $commands = array_map(fn (array $call): array => $call['arguments']['command'], $sandboxes->calls);
    expect($commands)->toHaveCount(2)
        ->and($commands[0])->toBe(['test', '-e', SandboxShellUser::MARKER])
        ->and($commands[1][2])->toContain(base64_encode(SandboxShellUser::healScript()));
});

it('locks the sandbox while it prepares or heals it', function () {
    expect(SandboxShellUser::healScript())->toContain('flock 9')
        ->and(SandboxShellUser::prepareScript())->toContain('flock 9');
});

it('runs nothing in a sandbox that is not running', function () {
    $sandboxes = new FakeSandboxManager;
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Paused]);

    (new PrepareShellUserJob($thread->id))->handle($sandboxes);

    expect($sandboxes->calls)->toBe([]);
});

it('ends quietly when the sandbox was deleted before its thread says so', function () {
    Process::fake(['*' => Process::result('', 'Error: Failed to fetch instance "box" in project "default": Instance not found', 1)]);
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);

    (new PrepareShellUserJob($thread->id))->handle(app(IncusThreadSandboxManager::class));

    Process::assertRanTimes(fn ($process): bool => in_array('exec', $process->command, true), 1);
    expect(Cache::has(SandboxShellUser::readyCacheKey($thread)))->toBeFalse();
});

it('still fails when Incus cannot reach a sandbox that exists', function () {
    Process::fake(['*' => Process::result('', 'Error: websocket: close 1006 (abnormal closure)', 1)]);
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);

    expect(fn () => (new PrepareShellUserJob($thread->id))->handle(app(IncusThreadSandboxManager::class)))->toThrow(SandboxCommandFailed::class);
});

it('queues a token renewal only for open threads whose sandbox runs', function () {
    Queue::fake();
    $running = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    Thread::factory()->closed()->create(['sandbox_state' => ThreadSandboxState::Running]);
    Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Paused]);

    RenewRunningSandboxTokensJob::dispatchForRunningSandboxes();

    Queue::assertPushed(RenewRunningSandboxTokensJob::class, 1);
    Queue::assertPushed(RenewRunningSandboxTokensJob::class, fn ($job): bool => $job->threadId === $running->id && $job->queue === 'yak-deployments');
});

it('mints new tokens for a running sandbox before its marker lapses, and leaves a stopped one alone', function () {
    $running = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $paused = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Paused]);
    $isRunningThread = Mockery::on(fn (Thread $thread): bool => $thread->id === $running->id);
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('expire')->once()->with($isRunningThread)->ordered();
    $credentials->shouldReceive('ensureFresh')->once()->with($isRunningThread)->ordered();

    (new RenewRunningSandboxTokensJob($running->id))->handle($credentials);
    (new RenewRunningSandboxTokensJob($paused->id))->handle($credentials);
});

it('ends quietly when the server of the sandbox does not answer, and fails for any other reason', function (string $job, string $method) {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('expire');
    $credentials->shouldReceive($method)->twice()->andThrowExceptions([SandboxServerUnreachable::named('runner-1'), new RuntimeException('GitHub is down')]);

    (new $job($thread->id))->handle($credentials);

    expect(fn () => (new $job($thread->id))->handle($credentials))->toThrow(RuntimeException::class, 'GitHub is down');
})->with([[RenewRunningSandboxTokensJob::class, 'ensureFresh'], [InstallThreadGhTokenJob::class, 'install']]);

it('wakes a paused sandbox', function () {
    $thread = Thread::factory()->paused()->create();
    expect(WakeThreadSandboxJob::isAwake($thread))->toBeFalse();

    (new WakeThreadSandboxJob($thread->id))->handle(app(ThreadSandbox::class));

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(WakeThreadSandboxJob::isAwake($thread->fresh()))->toBeTrue();
});

it('does not count a running sandbox as awake while it needs a restart or a restore failed', function () {
    $running = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $unrestored = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'blocked_reason' => ThreadBlockReason::RestoreFailed]);

    expect(WakeThreadSandboxJob::isAwake($running))->toBeTrue()
        ->and(WakeThreadSandboxJob::isAwake($unrestored))->toBeFalse()
        ->and(WakeThreadSandboxJob::isAwake($running->forceFill(['needs_sandbox_restart' => true])))->toBeFalse();
});

it('keeps a refused push right for the next request, once', function () {
    $thread = Thread::factory()->paused()->create();
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('ensureAwake')->andThrow(new PushRightNotTaken);

    (new WakeThreadSandboxJob($thread->id))->handle($sandbox);

    expect(WakeThreadSandboxJob::takeRefusal($thread))->toBe(PushRightNotTaken::CODE)
        ->and(WakeThreadSandboxJob::takeRefusal($thread))->toBeNull();
});

it('reads the GitHub keys of a person once per freshness window', function () {
    config()->set('yak.ssh.github_ttl_seconds', 3600);
    $user = User::factory()->create(['github_id' => 4242]);
    Http::fake([
        'api.github.com/user/4242' => Http::response(['login' => 'octo']),
        'github.com/octo.keys' => Http::response(''),
    ]);

    (new RefreshGitHubKeysJob($user->id))->handle(app(GitHubKeyDirectory::class));
    (new RefreshGitHubKeysJob($user->id))->handle(app(GitHubKeyDirectory::class));

    expect(GithubKeySync::query()->find($user->id)->github_login)->toBe('octo');
    Http::assertSentCount(2);
});

it('lets nobody into a running sandbox until its GitHub tokens match the current access of the thread', function () {
    Queue::fake();
    config()->set('app.url', 'https://yak.example.test');
    $current = false;
    $this->mock(ThreadGitHubCredentials::class)->shouldReceive('isCurrent')->andReturnUsing(function () use (&$current) {
        return $current;
    });
    $this->mock(SandboxAuthorizedKeys::class)->shouldNotReceive('sync');
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $user = User::factory()->create();
    $open = fn (Thread $thread) => app(TerminalSessions::class)->open($user, $thread, 'https://yak.example.test');

    $terminal = $open($thread);

    expect($terminal->outcome)->toBe(TerminalSessionResult::WAITING)->and($terminal->token)->toBeNull()
        ->and(app(SshWake::class)->handle($thread)->state)->toBe('waiting');
    Queue::assertPushed(WakeThreadSandboxJob::class);
    expect($open($thread->fresh())->outcome)->toBe(TerminalSessionResult::WAITING);

    $current = true;
    Cache::put(SandboxShellUser::readyCacheKey($thread), true, 3600);
    $this->mock(SandboxAuthorizedKeys::class)->shouldReceive('sync')->once();
    $thread = $thread->fresh();

    expect($open($thread)->outcome)->toBe(TerminalSessionResult::READY)
        ->and(app(SshWake::class)->handle($thread)->state)->toBe('ready');
});
