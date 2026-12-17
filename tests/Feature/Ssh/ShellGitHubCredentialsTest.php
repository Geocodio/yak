<?php

use App\Enums\ThreadSandboxState;
use App\Exceptions\ShellUserMissing;
use App\Jobs\PlaceShellGitHubTokenJob;
use App\Jobs\SpreadPersonGhTokenJob;
use App\Jobs\SweepShellGitHubTokensJob;
use App\Models\SshKey;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\ShellGitHubCredentials;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->person = User::factory()->withGitHub(4242)->create([
        'name' => 'Dana Whitfield',
        'github_login' => 'dana',
        'github_access_token' => 'ghu_dana',
        'github_refresh_token' => 'ghr_dana',
        'github_access_token_expires_at' => now()->addHours(8),
        'github_refresh_token_expires_at' => now()->addMonths(5),
    ]);
    $this->thread = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
});

/**
 * @return list<array{command: list<string>, stdin: ?string}>
 */
function shellExecs(): array
{
    return array_values(array_map(
        fn (array $call): array => ['command' => $call['arguments']['command'], 'stdin' => $call['arguments']['stdin']],
        array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === 'exec'),
    ));
}

function fakeGitHubRotation(string $next = 'ghu_next'): void
{
    Http::fake(['github.com/login/oauth/access_token' => Http::response([
        'access_token' => $next,
        'refresh_token' => 'ghr_next',
        'expires_in' => 28800,
        'refresh_token_expires_in' => 15897600,
    ])]);
}

it('writes the person\'s token on stdin as their own shell user, with their GitHub noreply identity', function () {
    app(ShellGitHubCredentials::class)->place($this->person, $this->thread);

    [$write] = shellExecs();
    $script = ShellGitHubCredentials::writeScript($this->person);
    expect($write['stdin'])->toBe('ghu_dana')
        ->and($write['command'][2])->toContain(base64_encode($script))
        ->and(implode(' ', $write['command']))->not->toContain('ghu_dana')
        ->and($script)->toContain("exec setpriv --reuid=dev{$this->person->id} --regid=dev{$this->person->id} --init-groups env HOME=/home/dev{$this->person->id}")
        ->toContain("'Dana Whitfield' '4242+dana@users.noreply.github.com'")
        ->toContain('umask 077')
        ->toContain('chmod 700 "$HOME/.config" "$HOME/.config/yak"')
        ->not->toContain('ghu_dana')
        ->and(app(ShellGitHubCredentials::class)->threadsHoldingTokenOf($this->person->id))->toBe([$this->thread->id]);
});

it('gives no token to a person without a linked GitHub account, only their identity', function () {
    $person = User::factory()->create(['github_id' => null, 'github_login' => null, 'email' => 'sam@example.com']);

    app(ShellGitHubCredentials::class)->place($person, $this->thread);

    expect(shellExecs()[0]['stdin'])->toBe('')
        ->and(ShellGitHubCredentials::gitIdentity($person))->toBe([$person->name, 'sam@example.com'])
        ->and(app(ShellGitHubCredentials::class)->threadsHoldingTokenOf($person->id))->toBe([]);
});

it('gives no token in a thread under public repo limits, where outside text drives the agent', function () {
    Thread::query()->withoutGlobalScopes()->whereKey($this->thread->id)->update(['has_public_repo_limits' => true]);

    app(ShellGitHubCredentials::class)->place($this->person, $this->thread->fresh());

    expect(shellExecs()[0]['stdin'])->toBe('');
});

it('gives no token that cannot be rotated', function () {
    $this->person->forceFill(['github_refresh_token' => null])->save();

    app(ShellGitHubCredentials::class)->place($this->person, $this->thread);

    expect(shellExecs()[0]['stdin'])->toBe('');
});

it('says when the person\'s shell user is not in the sandbox yet', function () {
    app(SandboxManager::class)->queueExecResult(Process::result('', '', ShellGitHubCredentials::NO_USER));

    expect(fn () => app(ShellGitHubCredentials::class)->place($this->person, $this->thread))->toThrow(ShellUserMissing::class)
        ->and(app(ShellGitHubCredentials::class)->threadsHoldingTokenOf($this->person->id))->toBe([]);
});

it('leaves a shell that is still connecting alone', function () {
    app(ShellGitHubCredentials::class)->place($this->person, $this->thread);
    app(SandboxManager::class)->calls = [];

    $this->travel(60)->seconds();
    app(ShellGitHubCredentials::class)->sweep();

    expect(shellExecs())->toBe([]);
});

it('keeps the token while the person has a shell open', function () {
    Queue::fake();
    app(ShellGitHubCredentials::class)->place($this->person, $this->thread);
    app(SandboxManager::class)->calls = [];

    $this->travel(5)->minutes();
    app(ShellGitHubCredentials::class)->sweep();

    expect(shellExecs()[0]['command'][2])->toContain(base64_encode(ShellGitHubCredentials::checkScript($this->person)))
        ->and(ShellGitHubCredentials::checkScript($this->person))->toContain("pgrep -u dev{$this->person->id} -f '^sshd(-session)?: dev{$this->person->id}@'")
        ->and(app(ShellGitHubCredentials::class)->threadsHoldingTokenOf($this->person->id))->toBe([$this->thread->id]);
    Queue::assertNotPushed(PlaceShellGitHubTokenJob::class);
});

it('renews the token of an open shell before it ends', function () {
    Queue::fake();
    app(ShellGitHubCredentials::class)->place($this->person, $this->thread);

    $this->travel(8)->hours();
    app(ShellGitHubCredentials::class)->sweep();

    Queue::assertPushed(PlaceShellGitHubTokenJob::class, fn (PlaceShellGitHubTokenJob $job): bool => $job->threadId === $this->thread->id && $job->userId === $this->person->id);
});

it('removes the token and ends it at GitHub once the person\'s last shell has closed', function () {
    Queue::fake();
    fakeGitHubRotation();
    app(ShellGitHubCredentials::class)->place($this->person, $this->thread);
    app(SandboxManager::class)->queueExecResult(Process::result('', '', ShellGitHubCredentials::NO_SHELL));

    $this->travel(5)->minutes();
    app(ShellGitHubCredentials::class)->sweep();

    expect(ShellGitHubCredentials::checkScript($this->person))->toContain("setpriv --reuid=dev{$this->person->id} --regid=dev{$this->person->id} --init-groups rm -f /home/dev{$this->person->id}/.config/yak/gh-token")
        ->and($this->person->fresh()->github_access_token)->toBe('ghu_next')
        ->and(app(ShellGitHubCredentials::class)->threadsHoldingTokenOf($this->person->id))->toBe([]);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://github.com/login/oauth/access_token');
});

it('ends the token of a sandbox that stopped running without asking it', function () {
    Queue::fake();
    fakeGitHubRotation();
    app(ShellGitHubCredentials::class)->place($this->person, $this->thread);
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Paused])->save();
    app(SandboxManager::class)->calls = [];

    $this->travel(5)->minutes();
    app(ShellGitHubCredentials::class)->sweep();

    expect(shellExecs())->toBe([])
        ->and($this->person->fresh()->github_access_token)->toBe('ghu_next')
        ->and(app(ShellGitHubCredentials::class)->threadsHoldingTokenOf($this->person->id))->toBe([]);
});

it('leaves the token alive while another shell of the person still holds it', function () {
    $other = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    app(ShellGitHubCredentials::class)->place($this->person, $this->thread);
    $this->travel(5)->minutes();
    app(ShellGitHubCredentials::class)->place($this->person, $other);
    app(SandboxManager::class)->queueExecResult(Process::result('', '', ShellGitHubCredentials::NO_SHELL));

    app(ShellGitHubCredentials::class)->sweep();

    expect($this->person->fresh()->github_access_token)->toBe('ghu_dana')
        ->and(app(ShellGitHubCredentials::class)->threadsHoldingTokenOf($this->person->id))->toBe([$other->id]);
    Http::assertNothingSent();
});

it('keeps the entry for the next sweep when GitHub does not confirm the token ended', function () {
    Http::fake(['github.com/login/oauth/access_token' => Http::response('', 500)]);
    app(ShellGitHubCredentials::class)->place($this->person, $this->thread);
    app(SandboxManager::class)->queueExecResult(Process::result('', '', ShellGitHubCredentials::NO_SHELL));

    $this->travel(5)->minutes();
    app(ShellGitHubCredentials::class)->sweep();

    expect(app(ShellGitHubCredentials::class)->threadsHoldingTokenOf($this->person->id))->toBe([$this->thread->id]);
});

it('spreads a refreshed token to the shells that hold the old one', function () {
    app(ShellGitHubCredentials::class)->place($this->person, $this->thread);
    Queue::fake();

    app()->call([new SpreadPersonGhTokenJob($this->person->id), 'handle']);

    Queue::assertPushed(PlaceShellGitHubTokenJob::class, fn (PlaceShellGitHubTokenJob $job): bool => $job->threadId === $this->thread->id && $job->userId === $this->person->id);
});

it('makes the person\'s shell user with a key sync and places the token when it was missing', function () {
    SshKey::factory()->forUser($this->person)->create();
    app(SandboxManager::class)->queueExecResult(Process::result('', '', ShellGitHubCredentials::NO_USER));

    app()->call([new PlaceShellGitHubTokenJob($this->thread->id, $this->person->id), 'handle']);

    $execs = shellExecs();
    expect($execs)->toHaveCount(3)
        ->and($execs[1]['command'])->toBe(SandboxShellUser::keysCommand())
        ->and($execs[1]['stdin'])->toContain("dev{$this->person->id} restrict,pty,agent-forwarding")
        ->and($execs[2]['stdin'])->toBe('ghu_dana');
});

it('places nothing for someone who cannot drive the thread', function () {
    $private = Thread::factory()->paused()->private()->create(['sandbox_state' => ThreadSandboxState::Running]);

    app()->call([new PlaceShellGitHubTokenJob($private->id, $this->person->id), 'handle']);

    expect(shellExecs())->toBe([]);
});

it('sweeps every minute', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => $event->description === 'ssh:sweep-shell-github-tokens');

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *');

    Queue::fake();
    SweepShellGitHubTokensJob::dispatch();
    Queue::assertPushed(SweepShellGitHubTokensJob::class);
});
