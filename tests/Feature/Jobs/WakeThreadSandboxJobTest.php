<?php

use App\DataTransferObjects\TerminalSessionResult;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Exceptions\PushRightNotTaken;
use App\Jobs\RefreshGitHubKeysJob;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\GithubKeySync;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\GitHubKeyDirectory;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\SshWake;
use App\Services\Ssh\TerminalSessions;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('wakes a paused sandbox in the job', function () {
    $thread = Thread::factory()->paused()->create();

    expect(WakeThreadSandboxJob::isAwake($thread))->toBeFalse();

    (new WakeThreadSandboxJob($thread->id))->handle(app(ThreadSandbox::class));

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(WakeThreadSandboxJob::isAwake($thread->fresh()))->toBeTrue();
});

it('counts a running sandbox as awake unless it needs a restart or a failed restore', function () {
    $running = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);

    expect(WakeThreadSandboxJob::isAwake($running))->toBeTrue()
        ->and(WakeThreadSandboxJob::isAwake(tap($running)->forceFill(['needs_sandbox_restart' => true])))->toBeFalse()
        ->and(WakeThreadSandboxJob::isAwake(Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'blocked_reason' => ThreadBlockReason::RestoreFailed])))->toBeFalse();
});

it('keeps a push right refusal for the next request instead of failing', function () {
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

it('lets nobody into a running sandbox until its GitHub tokens match the thread\'s current access', function () {
    Queue::fake();
    $current = false;
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('isCurrent')->andReturnUsing(function () use (&$current) {
        return $current;
    });
    app()->instance(ThreadGitHubCredentials::class, $credentials);
    $keys = Mockery::mock(SandboxAuthorizedKeys::class);
    $keys->shouldNotReceive('sync');
    app()->instance(SandboxAuthorizedKeys::class, $keys);
    config()->set('app.url', 'https://yak.example.test');
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);

    $terminal = app(TerminalSessions::class)->open(User::factory()->create(), $thread, 'https://yak.example.test');
    $ssh = app(SshWake::class)->handle($thread);

    expect($terminal->outcome)->toBe(TerminalSessionResult::WAITING)->and($terminal->token)->toBeNull()
        ->and($ssh->state)->toBe('waiting');
    Queue::assertPushed(WakeThreadSandboxJob::class);

    // The job ran but could not prepare the tokens: still refused.
    $current = false;
    expect(app(TerminalSessions::class)->open(User::factory()->create(), $thread, 'https://yak.example.test')->outcome)->toBe(TerminalSessionResult::WAITING);

    $current = true;
    Cache::put(SandboxShellUser::readyCacheKey($thread), true, 3600);
    $keys = Mockery::mock(SandboxAuthorizedKeys::class);
    $keys->shouldReceive('sync')->once();
    app()->instance(SandboxAuthorizedKeys::class, $keys);
    $thread = $thread->fresh();

    expect(app(TerminalSessions::class)->open(User::factory()->create(), $thread, 'https://yak.example.test')->outcome)->toBe(TerminalSessionResult::READY)
        ->and(app(SshWake::class)->handle($thread)->state)->toBe('ready');
});
